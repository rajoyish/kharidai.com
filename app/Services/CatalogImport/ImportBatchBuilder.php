<?php

namespace App\Services\CatalogImport;

use App\Casts\WalletCredits;
use App\Enums\ImportBatchSource;
use App\Enums\ImportBatchStatus;
use App\Enums\ImportItemDecision;
use App\Enums\ImportItemKind;
use App\Enums\ImportItemStatus;
use App\Events\ImportBatchCreated;
use App\Models\ImportBatch;
use App\Models\ImportBatchItem;
use App\Models\Supplier;
use App\Models\SupplierOffer;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Compares a supplier's catalog with what the store already knows and saves
 * the differences as an import batch for review.
 *
 * - An item never linked to the catalog is **new**, unless it is sold out at
 *   the supplier (left out until it is back in stock), an admin skipped it
 *   before (raised again only when ignored items are included) or it already
 *   waits in another pending batch. A new item already waiting takes this
 *   import's supplier fields, and its proposed listing when this import
 *   carries one, so a later enriched file is not lost behind a raw scan.
 * - A linked item whose name, price or stock differs is **changed**.
 * - With a full catalog, a linked item that is in stock but absent is
 *   **missing**.
 *
 * Afterwards every waiting batch is consolidated (CatalogConsolidator): the
 * new items' recommendations are filled in so each product is proposed once
 * and each variant once, the cheapest offer of a supplier kept.
 *
 * All text is cleaned of coin names first, then cut to what the catalog's
 * columns hold. Nothing in the catalog changes until the batch is approved.
 */
class ImportBatchBuilder
{
    /**
     * Payload paths stored in string columns on approval, with their lengths.
     *
     * @var array<string, int>
     */
    private const COLUMN_LIMITS = [
        'name' => 255,
        'product.title' => 255,
        'product.seo_title' => 255,
        'product.seo_description' => 500,
        'variant.name' => 255,
        'guide.title' => 255,
    ];

    public function __construct(
        private readonly CreditTextSanitizer $sanitizer,
        private readonly SimilarVariantSuggester $suggester,
        private readonly CatalogConsolidator $consolidator,
    ) {}

    /**
     * @param  list<array<string, mixed>>  $items  Items shaped like ImportBatchSchema's output; product, variant and guide may be absent.
     * @param  bool  $includeIgnored  Raise items an admin skipped before as new again.
     */
    public function build(Supplier $supplier, ImportBatchSource $source, array $items, ?User $creator, bool $isFullCatalog, bool $includeIgnored = false): ImportBuildResult
    {
        $items = array_map(function (array $item): array {
            $cleaned = $this->sanitizer->cleanAll($item);
            $cleaned['key'] = $item['key'];

            // Identifiers, and category names already cleaned by the schema.
            foreach (['category_slugs', 'new_categories'] as $field) {
                if (isset($item['product'][$field])) {
                    $cleaned['product'][$field] = $item['product'][$field];
                }
            }

            return $cleaned;
        }, $items);

        $offers = SupplierOffer::query()->where('supplier_id', $supplier->id)->get()->keyBy('supplier_item_key');
        $pendingItems = $this->pendingItems($supplier);

        $rows = [];
        $seenKeys = [];
        $refreshes = [];
        $heldKeys = [];
        $ignoredKeys = [];
        $soldOutKeys = [];

        foreach ($items as $item) {
            $key = mb_substr(trim((string) $item['key']), 0, 191);
            $seenKeys[$key] = true;
            $offer = $offers->get($key);
            $pending = $pendingItems->get($key);

            if ($pending !== null) {
                if ($pending->kind === ImportItemKind::New) {
                    $refreshes[] = [$pending, $item];
                } else {
                    $heldKeys[] = $key;
                }

                continue;
            }

            if ($offer?->ignored_at !== null && ! $includeIgnored) {
                $ignoredKeys[] = $key;

                continue;
            }

            if ($offer === null || $offer->product_variant_id === null) {
                if (! (bool) $item['in_stock']) {
                    $soldOutKeys[] = $key;

                    continue;
                }

                $rows[] = $this->newRow($key, $item);

                continue;
            }

            if ($this->differs($offer, $item)) {
                $rows[] = $this->changedRow($key, $item, $offer);
            }
        }

        if ($isFullCatalog) {
            $offers
                ->filter(fn (SupplierOffer $offer): bool => $offer->product_variant_id !== null
                    && $offer->in_stock
                    && ! isset($seenKeys[$offer->supplier_item_key])
                    && ! $pendingItems->has($offer->supplier_item_key))
                ->each(function (SupplierOffer $offer) use (&$rows): void {
                    $rows[] = $this->missingRow($offer);
                });
        }

        $result = DB::transaction(function () use ($supplier, $source, $creator, $rows, $refreshes, $heldKeys, $ignoredKeys, $soldOutKeys): ImportBuildResult {
            $refreshedCount = collect($refreshes)
                ->filter(fn (array $refresh): bool => $this->refreshPending(...$refresh))
                ->count();

            if ($rows === []) {
                return new ImportBuildResult(null, $refreshedCount, $heldKeys, $ignoredKeys, $soldOutKeys);
            }

            $batch = ImportBatch::create([
                'supplier_id' => $supplier->id,
                'source' => $source,
                'status' => ImportBatchStatus::Pending,
                'created_by' => $creator?->id,
            ]);

            $batch->items()->createMany($rows);
            ImportBatchCreated::dispatch($batch);

            return new ImportBuildResult($batch, $refreshedCount, $heldKeys, $ignoredKeys, $soldOutKeys);
        });

        // One product per product and one variant per variant, across every
        // waiting batch, whichever way this one arrived.
        $this->consolidator->consolidate();

        return $result;
    }

    /**
     * Bring a new item that already waits for review up to date with this
     * import. The proposed listing changes only when this import has one,
     * so a raw scan never blanks out an enriched proposal; a listing still
     * made from the supplier's name alone follows a rename.
     *
     * @param  array<string, mixed>  $item
     * @return bool Whether the waiting item changed.
     */
    private function refreshPending(ImportBatchItem $pending, array $item): bool
    {
        $fresh = $this->newPayload($item);
        $oldName = $pending->payload['name'] ?? null;
        $isNameOnly = ! isset($pending->payload['ai'])
            && ($pending->payload['product']['title'] ?? null) === $oldName
            && ($pending->payload['variant']['name'] ?? null) === $oldName;
        $payload = [
            ...$pending->payload,
            'name' => $fresh['name'],
            'cost_credits' => $fresh['cost_credits'],
            'in_stock' => $fresh['in_stock'],
        ];

        foreach (['product', 'variant', 'guide'] as $part) {
            if (array_key_exists($part, $item)) {
                $payload[$part] = $fresh[$part];
            }
        }

        if ($isNameOnly && ! array_key_exists('product', $item)) {
            $payload['product']['title'] = $fresh['name'];
            $payload['variant']['name'] = $fresh['name'];
        }

        if ($payload == $pending->payload) {
            return false;
        }

        $pending->update([
            'payload' => $payload,
            'suggested_variant_ids' => $this->suggester->suggest($fresh['name']),
            'error' => null,
        ]);

        return true;
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private function newRow(string $key, array $item): array
    {
        $payload = $this->newPayload($item);

        return [
            'kind' => ImportItemKind::New,
            'supplier_item_key' => $key,
            'payload' => $payload,
            'suggested_variant_ids' => $this->suggester->suggest($payload['name']),
            'status' => ImportItemStatus::Pending,
        ];
    }

    /**
     * The proposal a new item carries, with blanks filled from the supplier's name.
     *
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private function newPayload(array $item): array
    {
        $name = (string) $item['name'];

        return $this->clip([
            'name' => $name,
            'cost_credits' => WalletCredits::toDecimal(WalletCredits::toUnits((string) $item['cost_credits'])),
            'in_stock' => (bool) $item['in_stock'],
            'product' => [
                'title' => $item['product']['title'] ?? $name,
                'type' => $item['product']['type'] ?? 'digital',
                'description' => $item['product']['description'] ?? null,
                'seo_title' => $item['product']['seo_title'] ?? null,
                'seo_description' => $item['product']['seo_description'] ?? null,
                'category_slugs' => $item['product']['category_slugs'] ?? [],
                'new_categories' => $item['product']['new_categories'] ?? [],
            ],
            'variant' => [
                'name' => $item['variant']['name'] ?? $name,
                'validity_months' => $item['variant']['validity_months'] ?? null,
                'details' => $item['variant']['details'] ?? null,
                'hidden_description' => $item['variant']['hidden_description'] ?? null,
            ],
            'guide' => $item['guide'] ?? null,
        ]);
    }

    /**
     * Cut text to the columns it lands in, after coin names grew it.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function clip(array $payload): array
    {
        foreach (self::COLUMN_LIMITS as $path => $limit) {
            $value = data_get($payload, $path);

            if (is_string($value) && mb_strlen($value) > $limit) {
                data_set($payload, $path, rtrim(mb_substr($value, 0, $limit)));
            }
        }

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private function changedRow(string $key, array $item, SupplierOffer $offer): array
    {
        return [
            'kind' => ImportItemKind::Changed,
            'supplier_item_key' => $key,
            'payload' => [
                'name' => mb_substr((string) $item['name'], 0, self::COLUMN_LIMITS['name']),
                'cost_credits' => WalletCredits::toDecimal(WalletCredits::toUnits((string) $item['cost_credits'])),
                'in_stock' => (bool) $item['in_stock'],
                'previous' => [
                    'name' => $offer->supplier_item_name,
                    'cost_credits' => $offer->cost_credits,
                    'in_stock' => $offer->in_stock,
                ],
            ],
            'decision' => ImportItemDecision::Apply,
            'target_variant_id' => $offer->product_variant_id,
            'status' => ImportItemStatus::Pending,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function missingRow(SupplierOffer $offer): array
    {
        return [
            'kind' => ImportItemKind::Missing,
            'supplier_item_key' => $offer->supplier_item_key,
            'payload' => [
                'name' => $offer->supplier_item_name,
                'cost_credits' => $offer->cost_credits,
                'in_stock' => false,
                'previous' => ['in_stock' => true],
            ],
            'decision' => ImportItemDecision::Apply,
            'target_variant_id' => $offer->product_variant_id,
            'status' => ImportItemStatus::Pending,
        ];
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function differs(SupplierOffer $offer, array $item): bool
    {
        return $offer->supplier_item_name !== mb_substr((string) $item['name'], 0, self::COLUMN_LIMITS['name'])
            || (int) $offer->getRawOriginal('cost_credits') !== WalletCredits::toUnits((string) $item['cost_credits'])
            || $offer->in_stock !== (bool) $item['in_stock'];
    }

    /**
     * Items already waiting in one of the supplier's pending batches, by key.
     *
     * @return Collection<string, ImportBatchItem>
     */
    private function pendingItems(Supplier $supplier): Collection
    {
        return ImportBatchItem::query()
            ->where('status', ImportItemStatus::Pending)
            ->whereHas('batch', fn ($query) => $query->where('supplier_id', $supplier->id)->where('status', ImportBatchStatus::Pending))
            ->get()
            ->keyBy('supplier_item_key');
    }
}
