<?php

namespace App\Services\CatalogImport;

use App\Http\Controllers\Admin\WalletTopUpController;
use Closure;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The JSON file local agents write and the admin uploads (schema version 1):
 *
 *     {
 *       "schema_version": 1,
 *       "full_catalog": true,
 *       "categories": [{"name": "CAD & 3D Design", "type": "digital"}],
 *       "items": [{
 *         "key": "supplier's own item ID, or its name",
 *         "name": "the supplier's item name",
 *         "cost_credits": "2.5",
 *         "in_stock": true,
 *         "product": {
 *           "title": "...", "type": "digital", "description": "One paragraph.",
 *           "seo_title": "...", "seo_description": "...", "category_slugs": ["existing-slug"]
 *         },
 *         "variant": {"name": "... - 1M", "validity_months": 1, "details": "...", "hidden_description": "Before you buy..."},
 *         "guide": {"title": "How to activate", "content": "After purchase..."}
 *       }]
 *     }
 *
 * The description and SEO fields are public: one paragraph about what the
 * product is and does, with nothing about delivery, activation, sourcing,
 * warranty or discounts (GuestCopyGuard). Those go in the members-only
 * `hidden_description` or the guide.
 *
 * `full_catalog` true means anything linked but absent from the file has
 * disappeared from the supplier. `guide` is optional and only for
 * instructions that make sense after purchase. The SEO fields, category
 * slugs and `validity_months` are optional; `validity_months` is a whole
 * number of months and only applies to digital products.
 *
 * `categories` is optional: categories the items may name that this site
 * might not have yet. Category slugs are matched to existing categories
 * forgivingly and missing declared ones are created on approval (see
 * ImportCategoryResolver), so one file fits every site.
 */
class ImportBatchSchema
{
    public const VERSION = 1;

    public const MAX_UPLOAD_KB = 2048;

    public const DESCRIPTION_MAX_LENGTH = 600;

    /**
     * What an export writes into `product.description` for the agent to
     * replace. A file still holding it was not enriched, so it is refused.
     */
    public const DESCRIPTION_PLACEHOLDER = 'TODO: one paragraph for the product page: the product\'s value and core capabilities, as an official listing; how it is delivered and used goes in the members-only terms. No coin names: say "credits".';

    public function __construct(
        private readonly CreditTextSanitizer $sanitizer,
        private readonly ImportCategoryResolver $categories,
        private readonly GuestCopyGuard $guestCopy,
    ) {}

    /**
     * A rule holding a public field to the guest-facing standard (see
     * GuestCopyGuard): an item that only belongs in the members-only terms
     * never reaches the storefront.
     */
    private function guestFacing(string $field): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($field): void {
            $message = is_string($value) ? $this->guestCopy->message($value, $field) : null;

            if ($message !== null) {
                $fail('Item :position: '.$message);
            }
        };
    }

    /**
     * Validate a decoded upload and return its items with blanks filled in.
     *
     * @param  array<string, mixed>  $data
     * @return array{full_catalog: bool, items: list<array<string, mixed>>, categories: array{created: list<array{slug: string, name: string, type: string|null}>, matched: array<string, string>}}
     *
     * @throws ValidationException
     */
    public function validate(array $data): array
    {
        $data = $this->cleanText($this->trimKeys($data));

        $validated = Validator::make($data, [
            'schema_version' => ['required', Rule::in([self::VERSION])],
            'full_catalog' => 'sometimes|boolean',
            'categories' => 'nullable|array|list|max:100',
            'categories.*.name' => 'required|string|max:255',
            'categories.*.slug' => 'nullable|string|max:255|alpha_dash:ascii',
            'categories.*.type' => 'nullable|in:digital,physical,service',
            'items' => 'required|array|min:1|max:1000',
            'items.*.key' => 'required|string|max:191|distinct',
            'items.*.name' => 'required|string|max:255',
            'items.*.cost_credits' => ['required', WalletTopUpController::CREDITS_RULE, 'not_regex:/^0+(\.0+)?$/'],
            'items.*.in_stock' => 'required|boolean',
            'items.*.product' => 'required|array',
            'items.*.product.title' => 'required|string|max:255',
            'items.*.product.type' => 'nullable|in:digital,physical,service',
            'items.*.product.description' => ['required', 'string', 'max:'.self::DESCRIPTION_MAX_LENGTH, 'not_regex:/\R/u', function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && preg_match('/^\s*TODO\s*:/i', $value) === 1) {
                    $fail('Item :position: product.description still holds the export\'s TODO. Write the paragraph for the product page.');
                }
            }, $this->guestFacing('product.description')],
            'items.*.product.seo_title' => ['nullable', 'string', 'max:255', $this->guestFacing('product.seo_title')],
            'items.*.product.seo_description' => ['nullable', 'string', 'max:500', $this->guestFacing('product.seo_description')],
            'items.*.product.category_slugs' => 'nullable|array|list|max:20',
            'items.*.product.category_slugs.*' => 'required|string|max:255|alpha_dash:ascii',
            'items.*.variant' => 'required|array',
            'items.*.variant.name' => 'required|string|max:255',
            'items.*.variant.validity_months' => 'nullable|integer|min:1|max:120',
            'items.*.variant.details' => 'nullable|string|max:2000',
            'items.*.variant.hidden_description' => 'nullable|string|max:20000',
            'items.*.guide' => 'nullable|array',
            'items.*.guide.title' => 'required_with:items.*.guide|string|max:255',
            'items.*.guide.content' => 'required_with:items.*.guide|string|max:50000',
        ], [
            'schema_version.in' => 'This file is not schema version '.self::VERSION.'.',
            'items.*.key.distinct' => 'Item :position repeats a key another item uses.',
            'items.*.cost_credits.regex' => 'Item :position: cost_credits must be a number like 2.04 (max 8 decimals).',
            'items.*.cost_credits.not_regex' => 'Item :position: cost_credits must be more than 0.',
            'items.*.product.description.not_regex' => 'Item :position: keep the description to one paragraph with no line breaks. Put the rest in variant.hidden_description or the guide.',
            'items.*.product.description.max' => 'Item :position: keep the description under '.self::DESCRIPTION_MAX_LENGTH.' characters.',
            'items.*.variant.validity_months.integer' => 'Item :position: validity_months must be a whole number of months. Leave day-based durations null.',
            'items.*.variant.validity_months.min' => 'Item :position: validity_months must be between 1 and 120.',
            'items.*.variant.validity_months.max' => 'Item :position: validity_months must be between 1 and 120.',
        ])->validate();

        $this->validateValidityMonths(array_values($validated['items']));
        $categories = $this->resolveCategories(array_values($validated['categories'] ?? []), array_values($validated['items']));

        return [
            'full_catalog' => (bool) ($validated['full_catalog'] ?? true),
            'categories' => ['created' => $categories['created'], 'matched' => $categories['matched']],
            'items' => array_values(array_map(fn (array $item, array $itemCategories): array => [
                'key' => trim((string) $item['key']),
                'name' => (string) $item['name'],
                'cost_credits' => (string) $item['cost_credits'],
                'in_stock' => (bool) $item['in_stock'],
                'product' => [
                    'title' => (string) $item['product']['title'],
                    'type' => $item['product']['type'] ?? 'digital',
                    'description' => (string) $item['product']['description'],
                    'seo_title' => $item['product']['seo_title'] ?? null,
                    'seo_description' => $item['product']['seo_description'] ?? null,
                    'category_slugs' => $itemCategories['category_slugs'],
                    'new_categories' => $itemCategories['new_categories'],
                ],
                'variant' => [
                    'name' => (string) $item['variant']['name'],
                    'validity_months' => isset($item['variant']['validity_months']) ? (int) $item['variant']['validity_months'] : null,
                    'details' => $item['variant']['details'] ?? null,
                    'hidden_description' => $item['variant']['hidden_description'] ?? null,
                ],
                'guide' => isset($item['guide']) ? [
                    'title' => (string) $item['guide']['title'],
                    'content' => (string) $item['guide']['content'],
                ] : null,
            ], array_values($validated['items']), $categories['items'])),
        ];
    }

    /**
     * Replace coin names before validating, as the builder will, so the
     * length limits hold for the text that is actually stored. Keys and
     * category slugs are identifiers and stay as written.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function cleanText(array $data): array
    {
        if (! is_array($data['items'] ?? null)) {
            return $data;
        }

        $data['items'] = array_map(function (mixed $item): mixed {
            if (! is_array($item)) {
                return $item;
            }

            $cleaned = $this->sanitizer->cleanAll($item);

            foreach (['key', 'product.category_slugs'] as $identifier) {
                if (data_get($item, $identifier) !== null) {
                    data_set($cleaned, $identifier, data_get($item, $identifier));
                }
            }

            return $cleaned;
        }, $data['items']);

        return $data;
    }

    /**
     * Trim keys before validating, so two keys that differ only in
     * surrounding whitespace count as the same key.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function trimKeys(array $data): array
    {
        if (! is_array($data['items'] ?? null)) {
            return $data;
        }

        $data['items'] = array_map(function (mixed $item): mixed {
            if (is_array($item) && is_string($item['key'] ?? null)) {
                $item['key'] = trim($item['key']);
            }

            return $item;
        }, $data['items']);

        return $data;
    }

    /**
     * A validity in months starts a subscription when the order completes,
     * and only digital products carry one (as in the admin variant form).
     *
     * @param  list<array<string, mixed>>  $items
     */
    private function validateValidityMonths(array $items): void
    {
        $errors = [];

        foreach ($items as $index => $item) {
            $type = $item['product']['type'] ?? 'digital';

            if (isset($item['variant']['validity_months']) && $type !== 'digital') {
                $errors["items.{$index}.variant.validity_months"][] = 'Item '.($index + 1).": validity_months only applies to digital products, not {$type}.";
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $declared
     * @param  list<array<string, mixed>>  $items
     * @return array{items: list<array{category_slugs: list<string>, new_categories: list<array{slug: string, name: string, type: string|null}>}>, errors: array<string, list<string>>, created: list<array{slug: string, name: string, type: string|null}>, matched: array<string, string>}
     *
     * @throws ValidationException
     */
    private function resolveCategories(array $declared, array $items): array
    {
        $duplicates = collect($declared)
            ->map(fn (array $category): string => ImportCategoryResolver::matchKey((string) $category['name']))
            ->duplicates();

        if ($duplicates->isNotEmpty()) {
            throw ValidationException::withMessages(['categories' => 'The categories list declares the same category twice: '.collect($declared)->pluck('name')->only($duplicates->keys())->implode(', ').'.']);
        }

        $resolved = $this->categories->resolve($declared, array_map(fn (array $item): array => [
            'type' => $item['product']['type'] ?? 'digital',
            'category_slugs' => $item['product']['category_slugs'] ?? [],
        ], $items));

        if ($resolved['errors'] !== []) {
            throw ValidationException::withMessages($resolved['errors']);
        }

        return $resolved;
    }
}
