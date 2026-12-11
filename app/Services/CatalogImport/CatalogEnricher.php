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
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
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

    /** Set when the provider reports the account out of credit; see pausedReason(). */
    public const OUT_OF_CREDIT_CACHE_KEY = 'enrichment:out-of-credit';

    /**
     * Bytes of prompt per token, low on purpose so the estimate errs high:
     * the catalog JSON (ids, slugs, keys) packs about two bytes into a token.
     */
    private const BYTES_PER_TOKEN = 2;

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
        private readonly CatalogConsolidator $consolidator,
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
            $trigger !== CatalogEnrichmentTrigger::Manual && ($paused = $this->pausedReason()) !== null => $paused,
            $export === null || ! $export->hasFile() => 'Export this supplier\'s catalog first (step 1).',
            $itemsCount > (int) config('enrichment.max_items') => "This export has {$itemsCount} items, more than AI enrichment takes at once. Enrich it locally.",
            $trigger !== CatalogEnrichmentTrigger::Manual && $itemsCount > (int) config('enrichment.auto_max_items') => $this->tooManyToStartAlone($itemsCount),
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

        if ($trigger !== CatalogEnrichmentTrigger::Manual && ($reason = $this->pausedReason()) !== null) {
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
        $waiting = $this->itemsWaitingForProposal($supplier)
            ->reject(fn (array $item): bool => $skip->has($item['key']))
            ->values();

        if ($waiting->isEmpty()) {
            return 'No new items of this supplier wait for an AI proposal.';
        }

        if ($trigger !== CatalogEnrichmentTrigger::Manual && $waiting->count() > (int) config('enrichment.auto_max_items')) {
            return $this->tooManyToStartAlone($waiting->count());
        }

        $items = $waiting->take((int) config('enrichment.max_items'))->all();

        $this->queue($supplier, $admin, $trigger, $items, count($items));

        return null;
    }

    /**
     * Why runs no longer start on their own, or null when they do: the
     * provider said the account is out of credit, and every automatic run
     * until someone tops it up would fail the same way. A run the admin
     * starts is let through; its first answered request lifts the pause.
     */
    public function pausedReason(): ?string
    {
        return Cache::has(self::OUT_OF_CREDIT_CACHE_KEY)
            ? 'AI enrichment is paused: the AI provider account ran out of credit. After topping it up, start a run from Admin → Imports; runs then start on their own again.'
            : null;
    }

    private function tooManyToStartAlone(int $itemsCount): string
    {
        return "{$itemsCount} items wait for an AI proposal, more than a run starts for on its own (".(int) config('enrichment.auto_max_items').'). Check the scan found what you expect, then start it from Admin → Imports, or enrich the batch locally.';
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

        $context = $this->context->build($run->supplier);
        $agent = new SupplierCatalogEnricher(json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $promptTokens = (int) ceil(strlen($agent->instructions()) / self::BYTES_PER_TOKEN);

        if ($promptTokens > (int) config('enrichment.max_prompt_tokens')) {
            throw new EnrichmentFailed('The instructions and live catalog sent with every request come to about '.number_format($promptTokens).' tokens, above the limit of '.number_format((int) config('enrichment.max_prompt_tokens')).' (AI_ENRICHMENT_MAX_PROMPT_TOKENS). Nothing was sent. Enrich the file locally.');
        }

        ['answers' => $answers, 'categories' => $declared] = $this->resumableAnswers($run, $items);
        $pending = array_values(array_filter($items, fn (array $item): bool => ! isset($answers[$item['key']])));

        $run->update(['model' => $model, 'items_total' => count($items), 'items_done' => count($answers)]);
        $this->alerts->started($run, $this->requestsFor(count($pending)));

        foreach (array_chunk($pending, max(1, (int) config('enrichment.items_per_request'))) as $chunk) {
            $this->ensureWithinBudget($run, count($answers));

            $reply = $this->ask($agent, $run, $chunk, $this->writtenProducts($answers), []);
            $answers = [...$answers, ...$reply['items']];
            array_push($declared, ...$reply['categories']);
            $run->update(['items_done' => count($answers), 'answers' => $this->savedAnswers($items, $answers, $declared)]);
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
     * Answers already paid for: the run's own, from an earlier attempt, and
     * those of the supplier's recently stopped runs, for items that still
     * read the same. Newest first, so a later answer wins.
     *
     * @param  list<array<string, mixed>>  $items
     * @return array{answers: array<string, array<string, mixed>>, categories: list<array{name: string, type: string|null}>}
     */
    private function resumableAnswers(CatalogEnrichment $run, array $items): array
    {
        $names = array_column($items, 'name', 'key');
        $sources = CatalogEnrichment::query()
            ->where('supplier_id', $run->supplier_id)
            ->whereKeyNot($run->id)
            ->where('status', CatalogEnrichmentStatus::Failed)
            ->whereNotNull('answers')
            ->where('finished_at', '>', now()->subHours((int) config('enrichment.resume_within_hours')))
            ->latest('finished_at')
            ->get()
            ->prepend($run);

        $answers = [];
        $categories = [];

        foreach ($sources as $source) {
            $reused = false;

            foreach ((array) ($source->answers['items'] ?? []) as $key => $saved) {
                $key = (string) $key;

                if (! isset($answers[$key]) && isset($names[$key]) && is_array($saved['answer'] ?? null) && ($saved['name'] ?? null) === $names[$key]) {
                    $answers[$key] = $saved['answer'];
                    $reused = true;
                }
            }

            if ($reused) {
                array_push($categories, ...array_values(array_filter((array) ($source->answers['categories'] ?? []), is_array(...))));
            }
        }

        return ['answers' => $answers, 'categories' => $categories];
    }

    /**
     * The answers as saved on the run: each with the item's name as it was
     * sent, so a renamed item is asked again instead of reusing its answer.
     *
     * @param  list<array<string, mixed>>  $items
     * @param  array<string, array<string, mixed>>  $answers
     * @param  list<array{name: string, type: string|null}>  $declared
     * @return array{items: array<string, array{name: string, answer: array<string, mixed>}>, categories: list<array{name: string, type: string|null}>}
     */
    private function savedAnswers(array $items, array $answers, array $declared): array
    {
        $saved = [];

        foreach ($items as $item) {
            if (isset($answers[$item['key']])) {
                $saved[$item['key']] = ['name' => $item['name'], 'answer' => $answers[$item['key']]];
            }
        }

        return ['items' => $saved, 'categories' => $declared];
    }

    /**
     * Stop the run once it has used its token budget. Answers so far are
     * already saved on the run, so a later run carries on from them.
     *
     * @throws EnrichmentFailed
     */
    private function ensureWithinBudget(CatalogEnrichment $run, int $answered): void
    {
        $used = $run->input_tokens + $run->output_tokens;
        $budget = (int) config('enrichment.max_run_tokens');

        if ($used < $budget) {
            return;
        }

        throw new EnrichmentFailed('Stopped after using '.number_format($used).' tokens, the limit for one run (AI_ENRICHMENT_MAX_RUN_TOKENS). The '.$answered.' '.Str::plural('item', $answered).' answered so far are kept: start the run again to carry on, or enrich the file locally.');
    }

    /**
     * Whether the provider refused the request for want of credit. The SDK
     * recognises Anthropic's own wording; an Anthropic-compatible proxy has
     * its own, such as a 403 with {"code":"INSUFFICIENT_BALANCE"}.
     */
    private function isOutOfCredit(Throwable $exception): bool
    {
        for ($current = $exception; $current !== null; $current = $current->getPrevious()) {
            if ($current instanceof InsufficientCreditsException) {
                return true;
            }

            $text = mb_strtolower($current->getMessage().' '.($current instanceof RequestException ? $current->response->body() : ''));

            if (preg_match('/insufficient[_ ](account[_ ])?(balance|credits?|funds|quota)|credit balance is too low|out of credits?/', $text) === 1) {
                return true;
            }
        }

        return false;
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
     * Mark every waiting new item of the run with the AI's proposal, then
     * consolidate (CatalogConsolidator), the same step an uploaded file gets.
     *
     * The AI's own decision is kept where it matched an item to the catalog
     * by meaning, which names alone cannot: a link to an existing variant,
     * or a new variant of an existing product. Grouping new products and
     * removing duplicate variants is left to the consolidator, so both ways
     * of enriching propose the same thing. An admin's decision is never
     * changed.
     *
     * @return int How many items have a decision afterwards.
     */
    private function prefillDecisions(CatalogEnrichment $run): int
    {
        $plan = collect($run->review_plan ?? [])->keyBy('key');

        $waiting = ImportBatchItem::query()
            ->where('kind', ImportItemKind::New)
            ->where('status', ImportItemStatus::Pending)
            ->whereIn('supplier_item_key', $plan->keys()->all())
            ->whereHas('batch', fn ($query) => $query->where('supplier_id', $run->supplier_id)->where('status', ImportBatchStatus::Pending))
            ->get();

        foreach ($waiting as $item) {
            $proposal = $plan[$item->supplier_item_key];
            $payload = [...$item->payload, 'ai' => [
                'decision' => $proposal['decision'],
                'target' => $proposal['target'],
                'note' => $proposal['note'],
                'model' => $run->model,
                'enrichment_id' => $run->id,
            ]];
            $update = ['payload' => $payload];
            $decision = $this->consolidator->isOpen($item) ? $this->decisionFor($proposal['decision'], $proposal['target_id'] ?? null) : null;

            if ($decision !== null && in_array($decision['decision'], $item->allowedDecisions(), true)) {
                unset($payload['consolidation']);
                $payload['auto'] = ['decision' => $decision['decision']->value, 'target_product_id' => $decision['target_product_id'], 'target_variant_id' => $decision['target_variant_id']];
                $update = ['payload' => $payload, ...$decision];
            }

            $item->update($update);
        }

        $this->consolidator->consolidate();

        return ImportBatchItem::query()->whereIn('id', $waiting->modelKeys())->whereNotNull('decision')->count();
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
            $this->ensureWithinBudget($run, count($answers));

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
            } catch (Throwable $exception) {
                if ($this->isOutOfCredit($exception)) {
                    Cache::forever(self::OUT_OF_CREDIT_CACHE_KEY, now()->toIso8601String());

                    throw new EnrichmentFailed('The AI provider account has no credit left, so runs no longer start on their own. Top it up, then start a run from Admin → Imports, or enrich the file locally.');
                }

                $lastProblem = null;

                if ($attempt === $attempts) {
                    throw $exception;
                }

                $this->backOff($attempt);

                continue;
            }

            Cache::forget(self::OUT_OF_CREDIT_CACHE_KEY);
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
            $sections[] = "Products already written for earlier items of this file. Reuse their exact title, type and category_slugs for further plans of the same offering, and never repeat one of their variant names. Their description and SEO fields are copied from the first plan, so write those as one short sentence each:\n"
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
     * further plans under the same product. Only what a later plan must
     * match: assemble() copies the first plan's description and SEO onto
     * every plan, and this list is re-sent, growing, with every request.
     *
     * @param  array<string, array<string, mixed>>  $answers
     * @return list<array{title: mixed, type: mixed, category_slugs: mixed, variant_names: list<mixed>}>
     */
    private function writtenProducts(array $answers): array
    {
        $products = [];

        foreach ($answers as $answer) {
            $titleKey = $this->titleKey((string) ($answer['product']['title'] ?? ''));

            $products[$titleKey] ??= [
                'title' => $answer['product']['title'] ?? null,
                'type' => $answer['product']['type'] ?? null,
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
