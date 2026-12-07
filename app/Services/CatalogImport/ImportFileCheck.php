<?php

namespace App\Services\CatalogImport;

use App\Enums\ImportBatchStatus;
use App\Enums\ImportItemStatus;
use App\Models\ImportBatchItem;
use App\Models\Supplier;
use App\Models\SupplierCatalogExport;
use App\Models\SupplierOffer;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Checks an enriched import file the way an upload would, without creating a
 * batch. `suppliers:validate-batch` and the check in Admin → Imports both
 * report from here, and the upload decodes through it, so the three never
 * disagree about a file.
 */
class ImportFileCheck
{
    /**
     * How many unknown keys a warning names before it only counts the rest.
     */
    private const NAMED_KEYS = 5;

    public function __construct(private readonly ImportBatchSchema $schema) {}

    /**
     * @return array<string, mixed>
     *
     * @throws ValidationException When the contents are not a JSON object or list.
     */
    public function decode(string $contents): array
    {
        $decoded = json_decode($contents, true);

        if (! is_array($decoded)) {
            throw ValidationException::withMessages(['file' => 'The file is not valid JSON.']);
        }

        return $decoded;
    }

    /**
     * Every rule an upload enforces, with errors grouped by the item they are
     * about. With a supplier, also warn about keys that supplier is not known
     * to list: a key changed while enriching turns into a new item.
     *
     * @param  array<string, mixed>  $data
     * @return array{passed: bool, items_count: int, errors: list<array{item: int|null, key: string|null, name: string|null, messages: list<string>}>, warnings: list<string>}
     */
    public function check(array $data, ?Supplier $supplier = null): array
    {
        $rawItems = is_array($data['items'] ?? null) ? array_values($data['items']) : [];

        try {
            $validated = $this->schema->validate($data);
        } catch (ValidationException $exception) {
            return [
                'passed' => false,
                'items_count' => count($rawItems),
                'errors' => $this->groupByItem($exception->validator->errors()->messages(), $rawItems),
                'warnings' => [],
            ];
        }

        return [
            'passed' => true,
            'items_count' => count($validated['items']),
            'errors' => [],
            'warnings' => array_values(array_filter([
                $this->createdCategoriesNotice($validated['categories']['created']),
                $this->matchedCategoriesNotice($validated['categories']['matched']),
                $this->soldOutWarning($validated['items']),
                $supplier === null ? null : $this->unknownKeysWarning($supplier, $validated['items']),
            ])),
        ];
    }

    /**
     * @param  array<string, list<string>>  $messages
     * @param  list<mixed>  $rawItems
     * @return list<array{item: int|null, key: string|null, name: string|null, messages: list<string>}>
     */
    private function groupByItem(array $messages, array $rawItems): array
    {
        $groups = [];

        foreach ($messages as $path => $pathMessages) {
            $index = preg_match('/^items\.(\d+)(\.|$)/', $path, $match) === 1 ? (int) $match[1] : null;
            $group = $index === null ? 'file' : $index;
            $item = $index === null ? null : ($rawItems[$index] ?? null);

            $groups[$group] ??= [
                'item' => $index === null ? null : $index + 1,
                'key' => is_array($item) && is_scalar($item['key'] ?? null) ? (string) $item['key'] : null,
                'name' => is_array($item) && is_scalar($item['name'] ?? null) ? (string) $item['name'] : null,
                'messages' => [],
            ];

            array_push($groups[$group]['messages'], ...$pathMessages);
        }

        uksort($groups, fn (int|string $a, int|string $b): int => match (true) {
            $a === 'file' => -1,
            $b === 'file' => 1,
            default => $a <=> $b,
        });

        return array_values($groups);
    }

    /**
     * Categories declared in the file that this site does not have yet.
     *
     * @param  list<array{slug: string, name: string, type: string|null}>  $created
     */
    private function createdCategoriesNotice(array $created): ?string
    {
        if ($created === []) {
            return null;
        }

        $names = collect($created)->map(fn (array $category): string => $category['name'].' ('.($category['type'] ?? 'any type').')')->implode(', ');

        return count($created).' new '.Str::plural('category', count($created)).", created when a new product using {$this->pronoun(count($created))} is approved: {$names}.";
    }

    /**
     * Slugs written differently from the existing category they mean.
     *
     * @param  array<string, string>  $matched
     */
    private function matchedCategoriesNotice(array $matched): ?string
    {
        if ($matched === []) {
            return null;
        }

        $pairs = collect($matched)->map(fn (string $existing, string $written): string => "{$written} → {$existing}")->implode(', ');

        return "Matched to existing categories instead of creating duplicates: {$pairs}.";
    }

    private function pronoun(int $count): string
    {
        return $count === 1 ? 'it' : 'them';
    }

    /**
     * @param  list<array<string, mixed>>  $items
     */
    private function soldOutWarning(array $items): ?string
    {
        $soldOut = count(array_filter($items, fn (array $item): bool => ! $item['in_stock']));

        if ($soldOut === 0) {
            return null;
        }

        return $soldOut.' '.Str::plural('item', $soldOut).' '.($soldOut === 1 ? 'is' : 'are').' sold out: '.($soldOut === 1 ? 'it only updates an offer' : 'they only update offers').' already linked to the catalog and never '.($soldOut === 1 ? 'becomes a new product or variant' : 'become new products or variants').'.';
    }

    /**
     * Keys the supplier's latest export, its offers and its waiting batch
     * items do not hold. Says nothing when the supplier has none of those
     * yet, as there is nothing to compare with.
     *
     * @param  list<array<string, mixed>>  $items
     */
    private function unknownKeysWarning(Supplier $supplier, array $items): ?string
    {
        $known = collect(SupplierCatalogExport::query()->where('supplier_id', $supplier->id)->first()?->items ?? [])
            ->pluck('key')
            ->merge(SupplierOffer::query()->where('supplier_id', $supplier->id)->pluck('supplier_item_key'))
            ->merge(ImportBatchItem::query()
                ->where('status', ImportItemStatus::Pending)
                ->whereHas('batch', fn ($query) => $query->where('supplier_id', $supplier->id)->where('status', ImportBatchStatus::Pending))
                ->pluck('supplier_item_key'))
            ->flip();

        if ($known->isEmpty()) {
            return null;
        }

        $unknown = collect($items)
            ->map(fn (array $item, int $index): array => ['position' => $index + 1, 'key' => $item['key']])
            ->reject(fn (array $item): bool => $known->has($item['key']))
            ->values();

        if ($unknown->isEmpty()) {
            return null;
        }

        $named = $unknown->take(self::NAMED_KEYS)->map(fn (array $item): string => "item {$item['position']} ({$item['key']})")->implode(', ');
        $rest = $unknown->count() > self::NAMED_KEYS ? ' and '.($unknown->count() - self::NAMED_KEYS).' more' : '';

        return $unknown->count().' '.Str::plural('key', $unknown->count())." {$supplier->name} is not known to list: {$named}{$rest}. Keys must stay exactly as exported, or the item arrives as new instead of matching what is already there.";
    }
}
