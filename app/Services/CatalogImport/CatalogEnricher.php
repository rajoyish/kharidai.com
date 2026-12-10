<?php

namespace App\Services\CatalogImport;

use App\Ai\Agents\SupplierCatalogEnricher;
use App\Enums\CatalogEnrichmentStatus;
use App\Enums\CatalogEnrichmentTrigger;
use App\Enums\ImportBatchSource;
use App\Enums\ImportBatchStatus;
use App\Enums\ImportItemDecision;
use App\Enums\ImportItemKind;
use App\Enums\ImportItemStatus;
use App\Enums\SupplierCatalogExportStatus;
use App\Exceptions\EnrichmentFailed;
use App\Models\CatalogEnrichment;
use App\Models\ImportBatch;
use App\Models\ImportBatchItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Supplier;
use App\Models\SupplierCatalogExport;
use App\Models\User;
use App\Services\Telegram\AdminBot\EnrichmentAlerts;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Exceptions\InsufficientCreditsException;
use Laravel\Ai\Exceptions\InvalidApiKeyException;
use Throwable;

/**
 * Enriches supplier items with AI on the server, the panel's alternative to
 * handing an export to a local coding agent. The result is the same
 * upload-ready file (schema version 1), checked by ImportFileCheck.
 *
 * It runs on its own: after every catalog export, and whenever a scan leaves
 * new items waiting for review without a proposal (also on demand, for the
 * batches already waiting). A file that passes the check goes straight into
 * a review batch, and each waiting new item gets the AI's decision (link,
 * new variant or new product) filled in, unless an admin already chose one.
 * Nothing reaches the store until the admin approves the batch, and new
 * products stay hidden until the admin publishes them.
 *
 * Shared hosting shapes the whole flow, as for backups and exports: the panel
 * only records a request, and `suppliers:enrich-batch`, started in the
 * background by the scheduler while a run waits, does the work in a CLI
 * process with no web request time limit. Items go to the model a few at a
 * time, so each HTTP request stays short and a failure costs one retry of one
 * chunk. One run at a time, so the host never holds two.
 *
 * The model is never trusted with the supplier's own fields: answers are
 * merged by key onto the exported items, plans of one product are made
 * consistent, and the upload check decides whether the file passes. One
 * repair round sends the items the check refused back with its messages.
 */
class CatalogEnricher
{
    /**
     * A running enrichment older than this died with its process and is
     * failed. Every request has a timeout (config/enrichment.php), so a live
     * run never comes near it; a dead process on this host is seen sooner.
     */
    public const STALE_AFTER_MINUTES = 90;

    /**
     * How often the scheduler starts `suppliers:enrich-batch` (routes/console.php).
     */
    public const PROCESS_EVERY_MINUTES = 1;

    /** posix_kill()'s "no such process" error (ESRCH). */
    private const NO_SUCH_PROCESS = 3;

    /** Seconds to wait before retrying a failed request, times the attempt. */
    private const RETRY_BACKOFF_SECONDS = 5;

    /** Check messages sent back per item in the repair round. */
    private const REPAIR_MESSAGES_PER_ITEM = 5;

    /** Finished runs older than this are deleted when a new one is queued. */
    private const KEEP_FINISHED_DAYS = 30;

    /**
     * Run totals Telegram reports at the end, kept between requests.
     *
     * @var array{cache_read_tokens: int, repaired: int, batch_id: int|null, prefilled: int, batch_error: string|null}
     */
    private array $runStats = ['cache_read_tokens' => 0, 'repaired' => 0, 'batch_id' => null, 'prefilled' => 0, 'batch_error' => null];

    public function __construct(
        private readonly SupplierBatchExporter $exporter,
        private readonly EnrichmentContext $context,
        private readonly ImportFileCheck $checker,
        private readonly CreditTextSanitizer $sanitizer,
        private readonly EnrichmentAlerts $alerts,
        private readonly ImportBatchSchema $schema,
        private readonly ImportBatchBuilder $builder,
    ) {}

    /**
     * Why AI enrichment cannot run at all, or null when it can. The manual
     * steps on the page never depend on this.
     */
    public function blockedReason(): ?string
    {
        if (! config('enrichment.enabled')) {
            return 'AI enrichment is switched off. Enrich the file locally instead.';
        }

        $provider = (string) config('enrichment.provider');

        if (blank(config("ai.providers.{$provider}.key"))) {
            return 'AI enrichment is not set up: add the AI provider key to the server .env (see .env.example). Until then, enrich the file locally.';
        }

        return null;
    }

    /**
     * Ask for an enrichment of the supplier's latest export at the next
     * scheduler run.
     *
     * @return string|null Why it cannot be queued, or null when it is.
     */
    public function request(Supplier $supplier, ?User $admin, CatalogEnrichmentTrigger $trigger = CatalogEnrichmentTrigger::Manual): ?string
    {
        $this->failAbandonedRuns();

        $export = SupplierCatalogExport::query()->where('supplier_id', $supplier->id)->first();
        $itemsCount = count($export->items ?? []);

        $reason = match (true) {
            $this->blockedReason() !== null => $this->blockedReason(),
            $export === null || ! $export->hasFile() => 'Export this supplier\'s catalog first (step 1).',
            $itemsCount > (int) config('enrichment.max_items') => "This export has {$itemsCount} items, more than AI enrichment takes at once. Enrich it locally.",
            $this->inFlight($supplier)->contains(fn (CatalogEnrichment $run): bool => $run->isOfExport()) => 'This supplier is already queued or being enriched. Wait for it to finish.',
            default => null,
        };

        if ($reason !== null) {
            return $reason;
        }

        $this->queue($supplier, $admin, $trigger, null, $itemsCount);

        return null;
    }

    /**
     * Ask for AI proposals for the supplier's new items that wait for review
     * without one: what a scan found, and the batches already waiting. A
     * scan starts this on its own; the admin can start it for every supplier
     * at once from Admin → Imports.
     *
     * Items a run already covers are left out, and so are, for runs started
     * on their own, items whose run failed recently: a broken provider then
     * costs one failure per retry window, not one per scan.
     *
     * @return string|null Why nothing was queued, or null when a run is.
     */
    public function requestNewItems(Supplier $supplier, CatalogEnrichmentTrigger $trigger = CatalogEnrichmentTrigger::NewItems, ?User $admin = null): ?string
    {
        $this->failAbandonedRuns();

        if (($reason = $this->blockedReason()) !== null) {
            return $reason;
        }

        $inFlight = $this->inFlight($supplier);
        $exportIsComing = SupplierCatalogExport::query()
            ->where('supplier_id', $supplier->id)
            ->whereIn('status', [SupplierCatalogExportStatus::Pending, SupplierCatalogExportStatus::Running])
            ->exists();

        // A whole-catalog run already covers every item of the supplier.
        if ($exportIsComing || $inFlight->contains(fn (CatalogEnrichment $run): bool => $run->isOfExport())) {
            return 'This supplier\'s export is being enriched; its review batch covers these items.';
        }

        $skipKeys = $inFlight->flatMap(fn (CatalogEnrichment $run): array => array_column($run->items ?? [], 'key'));

        if ($trigger !== CatalogEnrichmentTrigger::Manual) {
            $skipKeys = $skipKeys->merge(CatalogEnrichment::query()
                ->where('supplier_id', $supplier->id)
                ->where('status', CatalogEnrichmentStatus::Failed)
                ->where('finished_at', '>', now()->subHours((int) config('enrichment.retry_failed_after_hours')))
                ->get()
                ->flatMap(fn (CatalogEnrichment $run): array => array_column($run->items ?? [], 'key')));
        }

        $skip = $skipKeys->flip();
        $items = $this->itemsWaitingForProposal($supplier)
            ->reject(fn (array $item): bool => $skip->has($item['key']))
            ->take((int) config('enrichment.max_items'))
            ->values()
            ->all();

        if ($items === []) {
            return 'No new items of this supplier wait for an AI proposal.';
        }

        $this->queue($supplier, $admin, $trigger, $items, count($items));

        return null;
    }

    /**
     * Queue proposals for every supplier with new items waiting.
     *
     * @return int The number of suppliers queued.
     */
    public function requestNewItemsForAll(?User $admin): int
    {
        return Supplier::query()
            ->whereIn('id', ImportBatch::query()->where('status', ImportBatchStatus::Pending)->select('supplier_id'))
            ->get()
            ->filter(fn (Supplier $supplier): bool => $this->requestNewItems($supplier, CatalogEnrichmentTrigger::Manual, $admin) === null)
            ->count();
    }

    /**
     * New items in the supplier's pending batches that are in stock and carry
     * no AI proposal yet, shaped like export items. The supplier's product
     * page comes from the latest export when it read one: scans do not.
     *
     * @return Collection<int, array{key: string, name: string, cost_credits: string, in_stock: bool, supplier_title?: string, supplier_description?: string}>
     */
    private function itemsWaitingForProposal(Supplier $supplier): Collection
    {
        $exported = collect(SupplierCatalogExport::query()->where('supplier_id', $supplier->id)->first()->items ?? [])->keyBy('key');

        return ImportBatchItem::query()
            ->where('kind', ImportItemKind::New)
            ->where('status', ImportItemStatus::Pending)
            ->whereHas('batch', fn ($query) => $query->where('supplier_id', $supplier->id)->where('status', ImportBatchStatus::Pending))
            ->orderBy('id')
            ->get()
            ->filter(fn (ImportBatchItem $item): bool => ! isset($item->payload['ai']) && ! $item->isSoldOut())
            ->unique('supplier_item_key')
            ->map(fn (ImportBatchItem $item): array => array_filter([
                'key' => $item->supplier_item_key,
                'name' => (string) $item->payload['name'],
                'cost_credits' => (string) $item->payload['cost_credits'],
                'in_stock' => true,
                'supplier_title' => $exported[$item->supplier_item_key]['supplier_title'] ?? null,
                'supplier_description' => $exported[$item->supplier_item_key]['supplier_description'] ?? null,
            ], fn (mixed $value): bool => $value !== null))
            ->values();
    }

    /**
     * @return Collection<int, CatalogEnrichment>
     */
    private function inFlight(Supplier $supplier): Collection
    {
        return CatalogEnrichment::query()
            ->where('supplier_id', $supplier->id)
            ->whereIn('status', [CatalogEnrichmentStatus::Pending, CatalogEnrichmentStatus::Running])
            ->get();
    }

    /**
     * @param  array<int, array<string, mixed>>|null  $items  Null for a run of the export.
     */
    private function queue(Supplier $supplier, ?User $admin, CatalogEnrichmentTrigger $trigger, ?array $items, int $itemsCount): void
    {
        CatalogEnrichment::query()
            ->where('supplier_id', $supplier->id)
            ->whereIn('status', [CatalogEnrichmentStatus::Ready, CatalogEnrichmentStatus::Failed])
            ->where('finished_at', '<', now()->subDays(self::KEEP_FINISHED_DAYS))
            ->delete();

        $enrichment = CatalogEnrichment::query()->create([
            'supplier_id' => $supplier->id,
            'trigger' => $trigger,
            'items' => $items,
            'requested_by' => $admin?->id,
            'status' => CatalogEnrichmentStatus::Pending,
            'model' => (string) config('enrichment.model'),
            'requested_at' => now(),
            'items_total' => $itemsCount,
        ]);

        if ($trigger === CatalogEnrichmentTrigger::Manual) {
            // After the response, so the admin never waits on Telegram.
            defer(fn () => $this->alerts->queued($enrichment->fresh(['supplier', 'requester']) ?? $enrichment));
        }
    }

    /**
     * The scheduler tick that picks up a run queued at this moment.
     */
    public static function startsAt(CarbonInterface $requestedAt): CarbonInterface
    {
        return $requestedAt->copy()->addSecond()->ceilMinutes(self::PROCESS_EVERY_MINUTES);
    }

    public function hasPendingRun(): bool
    {
        return CatalogEnrichment::query()->where('status', CatalogEnrichmentStatus::Pending)->exists();
    }

    /**
     * Take the run waiting longest, unless one is already running. The claim
     * is a conditional update, so two processes never run the same one.
     */
    public function claimNext(): ?CatalogEnrichment
    {
        $this->failAbandonedRuns();

        if (CatalogEnrichment::query()->where('status', CatalogEnrichmentStatus::Running)->exists()) {
            return null;
        }

        $candidates = CatalogEnrichment::query()
            ->where('status', CatalogEnrichmentStatus::Pending)
            ->oldest('requested_at')
            ->pluck('id');

        foreach ($candidates as $id) {
            $claimed = CatalogEnrichment::query()
                ->whereKey($id)
                ->where('status', CatalogEnrichmentStatus::Pending)
                ->update([
                    'status' => CatalogEnrichmentStatus::Running,
                    'process_id' => getmypid() ?: null,
                    'process_host' => gethostname() ?: null,
                    'started_at' => now(),
                ]);

            if ($claimed === 1) {
                return CatalogEnrichment::query()->with(['supplier', 'requester'])->whereKey($id)->firstOrFail();
            }
        }

        return null;
    }

    /**
     * Enrich a claimed run's export and store the checked file. A failure is
     * kept on the run and reported to the admin bot; it is never thrown, and
     * the run's previous file stays.
     */
    public function run(CatalogEnrichment $run): void
    {
        $this->runStats = ['cache_read_tokens' => 0, 'repaired' => 0, 'batch_id' => null, 'prefilled' => 0, 'batch_error' => null];

        try {
            $this->enrich($run);
        } catch (Throwable $exception) {
            if (! $exception instanceof EnrichmentFailed) {
                report($exception);
            }

            $this->fail($run, $this->describe($exception));
        }
    }

    /**
     * @throws Throwable
     */
    private function enrich(CatalogEnrichment $run): void
    {
        $export = SupplierCatalogExport::query()->where('supplier_id', $run->supplier_id)->first();

        if ($run->isOfExport() && ($export === null || ! $export->hasFile())) {
            throw new EnrichmentFailed('The supplier\'s export has no file any more. Export the catalog again.');
        }

        $file = $run->isOfExport()
            ? $this->exporter->file($export->items ?? [], (bool) $export?->items_full_catalog)
            : $this->exporter->file($run->items ?? [], false);
        $items = $file['items'];
        $model = (string) config('enrichment.model');

        $run->update(['model' => $model, 'items_total' => count($items), 'items_done' => 0]);
        $this->alerts->started($run, $this->requestsFor(count($items)));

        $context = $this->context->build($run->supplier);
        $agent = new SupplierCatalogEnricher(json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        /** @var array<string, array<string, mixed>> $answers */
        $answers = [];
        /** @var list<array{name: string, type: string|null}> $declared */
        $declared = [];

        foreach (array_chunk($items, max(1, (int) config('enrichment.items_per_request'))) as $chunk) {
            $reply = $this->ask($agent, $run, $chunk, $this->writtenProducts($answers), []);
            $answers = [...$answers, ...$reply['items']];
            array_push($declared, ...$reply['categories']);
            $run->update(['items_done' => count($answers)]);
        }

        $guidedTitles = collect($context['catalog'])->filter(fn (array $product): bool => $product['guides'] > 0)->map(fn (array $product): string => $this->titleKey($product['title']))->flip()->all();
        $enriched = $this->assemble($file, $answers, $declared, $guidedTitles);
        $check = $this->checker->check($enriched, $run->supplier);

        if (! $check['passed']) {
            [$enriched, $check, $answers] = $this->repair($agent, $run, $file, $enriched, $check, $answers, $declared, $guidedTitles);
        }

        $run->update([
            'status' => CatalogEnrichmentStatus::Ready,
            'error' => null,
            'finished_at' => now(),
            'last_run_seconds' => $run->started_at === null ? null : (int) $run->started_at->diffInSeconds(now(), true),
            'result' => $enriched,
            'check' => $check,
            'review_plan' => $this->reviewPlan($file['items'], $answers),
            'source_read_at' => $run->isOfExport() ? $export?->read_at : null,
        ]);

        if ($check['passed']) {
            try {
                $built = $this->createBatch($run->refresh(), $run->requester);
                $this->runStats['batch_id'] = $built['batch_id'];
                $this->runStats['prefilled'] = $built['prefilled'];
            } catch (ValidationException $exception) {
                $this->runStats['batch_error'] = implode(' ', array_slice($exception->validator->errors()->all(), 0, 3));
            } catch (Throwable $exception) {
                report($exception);
                $this->runStats['batch_error'] = $exception->getMessage();
            }
        }

        $this->alerts->finished($run->refresh(), $this->runStats);
    }

    /**
     * Put a run's checked file into review, as uploading it in step 3 would,
     * and fill in the AI's decision on every new item that waits for one.
     *
     * The builder adds items not seen before to a new batch and refreshes
     * new items already waiting in another pending batch with the file's
     * listing, so both get the proposal.
     *
     * @return array{batch_id: int|null, prefilled: int, message: string}
     *
     * @throws ValidationException When the file breaks an upload rule.
     */
    public function createBatch(CatalogEnrichment $run, ?User $admin, bool $includeIgnored = false): array
    {
        $upload = $this->schema->validate($run->result ?? []);

        $result = $this->builder->build(
            $run->supplier,
            ImportBatchSource::AiEnrichment,
            $upload['items'],
            $admin,
            $run->isOfExport() && $upload['full_catalog'],
            $includeIgnored,
        );

        if ($result->batch !== null) {
            $run->update(['import_batch_id' => $result->batch->id]);
        }

        return [
            'batch_id' => $result->batch?->id,
            'prefilled' => $this->prefillDecisions($run),
            'message' => $result->message(),
        ];
    }

    /**
     * Mark every waiting new item of the run with the AI's proposal, and set
     * its decision when no admin has chosen one and the proposal still holds:
     * a link needs its variant, a new variant its product.
     *
     * @return int How many items got a decision.
     */
    private function prefillDecisions(CatalogEnrichment $run): int
    {
        $plan = collect($run->review_plan ?? [])->keyBy('key');
        $prefilled = 0;

        $waiting = ImportBatchItem::query()
            ->where('kind', ImportItemKind::New)
            ->where('status', ImportItemStatus::Pending)
            ->whereIn('supplier_item_key', $plan->keys()->all())
            ->whereHas('batch', fn ($query) => $query->where('supplier_id', $run->supplier_id)->where('status', ImportBatchStatus::Pending))
            ->get();

        /** @var array<string, string> $claimed variant => the supplier item that already takes it */
        $claimed = [];

        foreach ($waiting->sortBy('id') as $item) {
            $proposal = $plan[$item->supplier_item_key];
            $note = $proposal['note'];
            $decision = $item->decision === null ? $this->decisionFor($proposal['decision'], $proposal['target_id'] ?? null) : null;
            $variant = $this->proposedVariant($item, $proposal['decision'], $proposal['target_id'] ?? null);

            // One supplier can sell a variant only once, so a second item of
            // the same offering would fail on approval: the admin picks.
            if ($decision !== null && $variant !== null && isset($claimed[$variant])) {
                $note = trim(($note ?? '').' Same variant as "'.$claimed[$variant].'" from this supplier, so no decision was filled in: keep the better offer and skip the other.');
                $decision = null;
            }

            if ($variant !== null) {
                $claimed[$variant] ??= (string) $item->payload['name'];
            }

            $update = ['payload' => [...$item->payload, 'ai' => [
                'decision' => $proposal['decision'],
                'target' => $proposal['target'],
                'note' => $note,
                'model' => $run->model,
                'enrichment_id' => $run->id,
            ]]];

            if ($decision !== null && in_array($decision['decision'], $item->allowedDecisions(), true)) {
                $update = [...$update, ...$decision];
                $prefilled++;
            }

            $item->update($update);
        }

        return $prefilled;
    }

    /**
     * Which catalog variant an item would end up on once approved: the linked
     * variant, or the product and variant name it proposes. Null when the
     * decision names no variant.
     */
    private function proposedVariant(ImportBatchItem $item, string $decision, ?int $targetId): ?string
    {
        $variantName = mb_strtolower(trim((string) ($item->payload['variant']['name'] ?? '')));

        return match (true) {
            $decision === 'link' && $targetId !== null => "variant:{$targetId}",
            $decision === 'new_variant' && $targetId !== null && $variantName !== '' => "product:{$targetId}|{$variantName}",
            $decision === 'new_product' && $variantName !== '' => 'title:'.mb_strtolower(trim((string) ($item->payload['product']['title'] ?? ''))).'|'.$variantName,
            default => null,
        };
    }

    /**
     * The batch decision an AI decision stands for, with its target, or null
     * when it names none or its target no longer exists.
     *
     * @return array{decision: ImportItemDecision, target_variant_id: int|null, target_product_id: int|null}|null
     */
    private function decisionFor(string $decision, ?int $targetId): ?array
    {
        return match (true) {
            $decision === 'link' && $targetId !== null && ProductVariant::query()->whereKey($targetId)->exists() => ['decision' => ImportItemDecision::Link, 'target_variant_id' => $targetId, 'target_product_id' => null],
            $decision === 'new_variant' && $targetId !== null && Product::query()->whereKey($targetId)->exists() => ['decision' => ImportItemDecision::NewVariant, 'target_variant_id' => null, 'target_product_id' => $targetId],
            $decision === 'new_product' => ['decision' => ImportItemDecision::NewProduct, 'target_variant_id' => null, 'target_product_id' => null],
            default => null,
        };
    }

    /**
     * Send the items the upload check refused back once, with its messages,
     * and keep the repaired answers. Errors about the whole file cannot be
     * pinned to items, so they are left for the admin to see.
     *
     * @param  array<string, mixed>  $file
     * @param  array<string, mixed>  $enriched
     * @param  array{passed: bool, items_count: int, errors: list<array{item: int|null, key: string|null, name: string|null, messages: list<string>}>, warnings: list<string>}  $check
     * @param  array<string, array<string, mixed>>  $answers
     * @param  list<array{name: string, type: string|null}>  $declared
     * @param  array<string, int>  $guidedTitles
     * @return array{0: array<string, mixed>, 1: array<string, mixed>, 2: array<string, array<string, mixed>>}
     */
    private function repair(SupplierCatalogEnricher $agent, CatalogEnrichment $run, array $file, array $enriched, array $check, array $answers, array $declared, array $guidedTitles): array
    {
        $fixes = [];

        foreach ($check['errors'] as $group) {
            $item = $group['item'] === null ? null : ($file['items'][$group['item'] - 1] ?? null);

            if ($item !== null) {
                $fixes[$item['key']] = array_slice($group['messages'], 0, self::REPAIR_MESSAGES_PER_ITEM);
            }
        }

        if ($fixes === []) {
            return [$enriched, $check, $answers];
        }

        $failing = array_values(array_filter($file['items'], fn (array $item): bool => isset($fixes[$item['key']])));

        foreach (array_chunk($failing, max(1, (int) config('enrichment.items_per_request'))) as $chunk) {
            $reply = $this->ask($agent, $run, $chunk, $this->writtenProducts($answers), $fixes);
            $answers = [...$answers, ...$reply['items']];
            array_push($declared, ...$reply['categories']);
        }

        $this->runStats['repaired'] = count($failing);
        $enriched = $this->assemble($file, $answers, $declared, $guidedTitles);

        return [$enriched, $this->checker->check($enriched, $run->supplier), $answers];
    }

    /**
     * One request to the model for a few items, retried when the provider
     * fails or the answer leaves an item out. Usage is recorded on the run
     * after every request, so a crash still shows what was spent.
     *
     * @param  list<array<string, mixed>>  $chunk
     * @param  list<array<string, mixed>>  $writtenProducts
     * @param  array<string, list<string>>  $fixes  Check messages per key, for the repair round.
     * @return array{items: array<string, array<string, mixed>>, categories: list<array{name: string, type: string|null}>}
     *
     * @throws Throwable
     */
    private function ask(SupplierCatalogEnricher $agent, CatalogEnrichment $run, array $chunk, array $writtenProducts, array $fixes): array
    {
        $attempts = max(1, (int) config('enrichment.attempts'));
        $keys = array_column($chunk, 'key');
        $lastProblem = null;
        $missing = [];

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            try {
                $response = $agent->prompt(
                    $this->promptFor($chunk, $writtenProducts, $fixes, $lastProblem),
                    provider: (string) config('enrichment.provider'),
                    model: (string) config('enrichment.model'),
                    timeout: (int) config('enrichment.timeout_seconds'),
                );
            } catch (InvalidApiKeyException) {
                throw new EnrichmentFailed('The AI provider refused the API key. Check the key in the server .env.');
            } catch (InsufficientCreditsException) {
                throw new EnrichmentFailed('The AI provider account has no credit left. Top it up, or enrich the file locally.');
            } catch (Throwable $exception) {
                $lastProblem = null;

                if ($attempt === $attempts) {
                    throw $exception;
                }

                $this->backOff($attempt);

                continue;
            }

            $run->increment('requests_count');
            $run->increment('input_tokens', $response->usage->inputTokens);
            $run->increment('output_tokens', $response->usage->outputTokens);
            $this->runStats['cache_read_tokens'] += (int) $response->usage->cacheReadInputTokens;

            $reply = $this->parse($response->toArray(), $keys);

            if ($reply['missing'] === []) {
                return ['items' => $reply['items'], 'categories' => $reply['categories']];
            }

            $missing = $reply['missing'];
            $lastProblem = 'Your last answer left out these keys: '.implode(', ', $missing).'. Return one entry for every item, with its key exactly as given.';

            if ($attempt < $attempts) {
                $this->backOff($attempt);
            }
        }

        throw new EnrichmentFailed('The model left out '.count($missing).' '.Str::plural('item', count($missing)).' after '.$attempts.' tries. Try again, or enrich the file locally.');
    }

    /**
     * The model's answer for one chunk, keyed by the keys it was sent. Keys
     * it was not sent are dropped, so a made-up item can never enter the file.
     *
     * @param  array<string, mixed>  $structured
     * @param  list<string>  $keys
     * @return array{items: array<string, array<string, mixed>>, categories: list<array{name: string, type: string|null}>, missing: list<string>}
     */
    private function parse(array $structured, array $keys): array
    {
        $wanted = array_flip($keys);
        $items = [];

        foreach (is_array($structured['items'] ?? null) ? $structured['items'] : [] as $item) {
            $key = is_array($item) && is_string($item['key'] ?? null) ? $item['key'] : null;

            if ($key !== null && isset($wanted[$key]) && is_array($item['product'] ?? null) && is_array($item['variant'] ?? null)) {
                $items[$key] = $item;
            }
        }

        $categories = [];

        foreach (is_array($structured['categories'] ?? null) ? $structured['categories'] : [] as $category) {
            if (is_array($category) && is_string($category['name'] ?? null) && trim($category['name']) !== '') {
                $categories[] = [
                    'name' => trim($category['name']),
                    'type' => in_array($category['type'] ?? null, ['digital', 'physical', 'service'], true) ? $category['type'] : null,
                ];
            }
        }

        return [
            'items' => $items,
            'categories' => $categories,
            'missing' => array_values(array_filter($keys, fn (string $key): bool => ! isset($items[$key]))),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $chunk
     * @param  list<array<string, mixed>>  $writtenProducts
     * @param  array<string, list<string>>  $fixes
     */
    private function promptFor(array $chunk, array $writtenProducts, array $fixes, ?string $lastProblem): string
    {
        $items = array_map(fn (array $item): array => array_filter([
            'key' => $item['key'],
            'name' => $item['name'],
            'cost_credits' => $item['cost_credits'],
            'in_stock' => $item['in_stock'],
            // The full name from the product page when the recipe reads one.
            'supplier_title' => $item['product']['title'] !== $item['name'] ? $item['product']['title'] : null,
            'supplier_description' => $item['supplier_description'],
            'upload_check_refused' => $fixes[$item['key']] ?? null,
        ], fn (mixed $value): bool => $value !== null), $chunk);

        $sections = [
            'Enrich these '.count($chunk).' items of the export. Return one entry per item, keys exactly as given.',
            "Items:\n".json_encode($items, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        ];

        if ($writtenProducts !== []) {
            $sections[] = "Products already written for earlier items of this file. Reuse their exact title, type, description, seo fields and category_slugs for further plans of the same offering, and never repeat one of their variant names:\n"
                .json_encode($writtenProducts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        }

        if ($fixes !== []) {
            $sections[] = 'The upload check refused your earlier answer for these items; upload_check_refused lists why. Fix exactly those problems and keep everything else.';
        }

        if ($lastProblem !== null) {
            $sections[] = $lastProblem;
        }

        return implode("\n\n", $sections);
    }

    /**
     * Products written so far in this run, once each, so later chunks put
     * further plans under the same product.
     *
     * @param  array<string, array<string, mixed>>  $answers
     * @return list<array<string, mixed>>
     */
    private function writtenProducts(array $answers): array
    {
        $products = [];

        foreach ($answers as $answer) {
            $titleKey = $this->titleKey((string) ($answer['product']['title'] ?? ''));

            $products[$titleKey] ??= [
                'title' => $answer['product']['title'] ?? null,
                'type' => $answer['product']['type'] ?? null,
                'description' => $answer['product']['description'] ?? null,
                'seo_title' => $answer['product']['seo_title'] ?? null,
                'seo_description' => $answer['product']['seo_description'] ?? null,
                'category_slugs' => $answer['product']['category_slugs'] ?? [],
                'variant_names' => [],
            ];
            $products[$titleKey]['variant_names'][] = $answer['variant']['name'] ?? null;
        }

        return array_values($products);
    }

    /**
     * Put the model's answers onto the exported items and make the file
     * consistent where approval depends on it:
     *
     * - `key`, `name`, `cost_credits`, `in_stock` and `supplier_description`
     *   always come from the export, whatever the model wrote.
     * - Every plan of one product carries the first plan's type, description,
     *   SEO and categories: approval groups variants by title and type.
     * - A guide goes on one item per product, and never on a product that
     *   already has guides: approval adds it once per new variant.
     * - Declared categories are kept once each, and only when an item uses them.
     *
     * @param  array<string, mixed>  $file
     * @param  array<string, array<string, mixed>>  $answers
     * @param  list<array{name: string, type: string|null}>  $declared
     * @param  array<string, int>  $guidedTitles  Lowercased titles of catalog products that have guides.
     * @return array<string, mixed>
     */
    private function assemble(array $file, array $answers, array $declared, array $guidedTitles): array
    {
        $firstPlans = [];
        $guided = $guidedTitles;
        $items = [];

        foreach ($file['items'] as $exported) {
            $answer = $this->sanitizer->cleanAll($answers[$exported['key']] ?? []);
            $type = in_array($answer['product']['type'] ?? null, ['digital', 'physical', 'service'], true) ? $answer['product']['type'] : 'digital';
            $title = $this->text($answer['product']['title'] ?? null) ?? $exported['product']['title'];
            $titleKey = $this->titleKey($title);

            $firstPlans[$titleKey] ??= [
                'type' => $type,
                'description' => $this->oneParagraph($this->text($answer['product']['description'] ?? null) ?? ''),
                'seo_title' => $this->text($answer['product']['seo_title'] ?? null),
                'seo_description' => $this->text($answer['product']['seo_description'] ?? null),
                'category_slugs' => array_values(array_unique(array_filter(
                    array_map(fn (mixed $slug): string => Str::slug((string) $slug), is_array($answer['product']['category_slugs'] ?? null) ? $answer['product']['category_slugs'] : []),
                ))),
            ];
            $product = $firstPlans[$titleKey];

            $guide = is_array($answer['guide'] ?? null) && $this->text($answer['guide']['title'] ?? null) !== null && $this->text($answer['guide']['content'] ?? null) !== null && ! isset($guided[$titleKey])
                ? ['title' => $this->text($answer['guide']['title']), 'content' => $this->text($answer['guide']['content'])]
                : null;

            if ($guide !== null) {
                $guided[$titleKey] = 1;
            }

            $validity = $answer['variant']['validity_months'] ?? null;

            $items[] = [
                'key' => $exported['key'],
                'name' => $exported['name'],
                'cost_credits' => $exported['cost_credits'],
                'in_stock' => $exported['in_stock'],
                'supplier_description' => $exported['supplier_description'],
                'product' => ['title' => $title, ...$product],
                'variant' => [
                    'name' => $this->text($answer['variant']['name'] ?? null) ?? $exported['variant']['name'],
                    'validity_months' => $product['type'] === 'digital' && is_int($validity) && $validity >= 1 && $validity <= 120 ? $validity : null,
                    'details' => $this->text($answer['variant']['details'] ?? null),
                    'hidden_description' => $this->text($answer['variant']['hidden_description'] ?? null),
                ],
                'guide' => $guide,
            ];
        }

        $usedSlugs = collect($items)->pluck('product.category_slugs')->flatten()->flip();

        $categories = collect($declared)
            ->unique(fn (array $category): string => ImportCategoryResolver::matchKey($category['name']))
            ->filter(fn (array $category): bool => $usedSlugs->has(Str::slug($category['name'])))
            ->values()
            ->all();

        return [
            'schema_version' => ImportBatchSchema::VERSION,
            'full_catalog' => $file['full_catalog'],
            'categories' => $categories,
            'items' => $items,
        ];
    }

    /**
     * The decision the model suggests for each item, for the admin to follow
     * in review: the skill's "review plan".
     *
     * @param  list<array<string, mixed>>  $items
     * @param  array<string, array<string, mixed>>  $answers
     * @return list<array{key: string, name: string, decision: string, target: string|null, target_id: int|null, note: string|null}>
     */
    private function reviewPlan(array $items, array $answers): array
    {
        return array_map(fn (array $item): array => [
            'key' => $item['key'],
            'name' => $item['name'],
            'decision' => in_array($answers[$item['key']]['decision'] ?? null, SupplierCatalogEnricher::DECISIONS, true) ? $answers[$item['key']]['decision'] : 'new_product',
            'target' => $this->sanitizer->clean((string) ($this->text($answers[$item['key']]['target'] ?? null) ?? '')) ?: null,
            'target_id' => is_int($answers[$item['key']]['target_id'] ?? null) && $answers[$item['key']]['target_id'] > 0 ? $answers[$item['key']]['target_id'] : null,
            'note' => $this->sanitizer->clean((string) ($this->text($answers[$item['key']]['note'] ?? null) ?? '')) ?: null,
        ], $items);
    }

    private function fail(CatalogEnrichment $run, string $error): void
    {
        $run->update([
            'status' => CatalogEnrichmentStatus::Failed,
            'error' => mb_substr($error, 0, 500),
            'finished_at' => now(),
        ]);

        $this->alerts->failed($run->refresh(), $error);
    }

    /**
     * What the admin is told about a failure: plain words for the failures we
     * expect, the exception's own message otherwise, never a credential.
     */
    private function describe(Throwable $exception): string
    {
        $message = $exception instanceof EnrichmentFailed
            ? $exception->getMessage()
            : 'The AI request failed: '.Str::limit(trim($exception->getMessage()), 300).' Try again, or enrich the file locally.';

        return $this->alerts->redact($message);
    }

    /**
     * Fail runs whose process is gone: past the age limit, or seen dead on
     * this host (the same check as backups).
     */
    public function failAbandonedRuns(): void
    {
        $abandoned = [
            'status' => CatalogEnrichmentStatus::Failed,
            'error' => 'The enrichment stopped before it finished, most likely killed by the host. Try again.',
            'finished_at' => now(),
        ];

        CatalogEnrichment::query()
            ->where('status', CatalogEnrichmentStatus::Running)
            ->where('started_at', '<', now()->subMinutes(self::STALE_AFTER_MINUTES))
            ->update($abandoned);

        $host = gethostname();

        if ($host === false || ! function_exists('posix_kill')) {
            return;
        }

        $deadIds = CatalogEnrichment::query()
            ->where('status', CatalogEnrichmentStatus::Running)
            ->where('process_host', $host)
            ->whereNotNull('process_id')
            ->get(['id', 'process_id'])
            ->reject(fn (CatalogEnrichment $run): bool => $this->isProcessAlive((int) $run->process_id))
            ->modelKeys();

        if ($deadIds !== []) {
            CatalogEnrichment::query()->whereKey($deadIds)->where('status', CatalogEnrichmentStatus::Running)->update($abandoned);
        }
    }

    private function isProcessAlive(int $processId): bool
    {
        if ($processId === getmypid() || posix_kill($processId, 0)) {
            return true;
        }

        return posix_get_last_error() !== self::NO_SUCH_PROCESS;
    }

    private function requestsFor(int $itemsCount): int
    {
        return (int) ceil($itemsCount / max(1, (int) config('enrichment.items_per_request')));
    }

    private function backOff(int $attempt): void
    {
        if (! app()->runningUnitTests()) {
            sleep(self::RETRY_BACKOFF_SECONDS * $attempt);
        }
    }

    private function titleKey(string $title): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $title)));
    }

    private function text(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }

    /**
     * The product description is one paragraph on the page; a model that
     * breaks it into lines is joined back rather than refused.
     */
    private function oneParagraph(string $text): string
    {
        return trim((string) preg_replace('/\s*\R\s*/u', ' ', $text));
    }
}
