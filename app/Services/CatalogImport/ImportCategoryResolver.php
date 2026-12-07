<?php

namespace App\Services\CatalogImport;

use App\Models\Category;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Turns the categories an import file names into ones this site has, so the
 * same enriched file works on every site and for every supplier.
 *
 * An item's `category_slugs` may name:
 *
 * - an existing category, by its exact slug;
 * - an existing category spelled differently: the slug or name matched
 *   ignoring case, punctuation and singular/plural, so `ai-subscription`,
 *   `AI Subscriptions` and `ai-subscriptions` are one category;
 * - a category declared in the file's top-level `categories` list
 *   (`{"name": "…", "type": "digital"}`), which is matched the same way and
 *   only created when nothing matches.
 *
 * Validation resolves without writing. A category is created only when a new
 * product using it is approved (see create()), so nothing reaches the store
 * before the admin decides; a category every item ends up skipping is never
 * made. Categories are only ever created, never renamed or retyped.
 */
class ImportCategoryResolver
{
    public function __construct(private readonly CreditTextSanitizer $sanitizer) {}

    /**
     * The key two spellings of one category share.
     */
    public static function matchKey(string $text): string
    {
        return Str::singular(Str::slug($text));
    }

    /**
     * Resolve every item's slugs against this site's categories and the
     * file's declarations.
     *
     * @param  list<array{name: string, type?: string|null, slug?: string|null}>  $declared
     * @param  list<array{type: string, category_slugs: list<string>}>  $items
     * @return array{
     *     items: list<array{category_slugs: list<string>, new_categories: list<array{slug: string, name: string, type: string|null}>}>,
     *     errors: array<string, list<string>>,
     *     created: list<array{slug: string, name: string, type: string|null}>,
     *     matched: array<string, string>
     * }
     */
    public function resolve(array $declared, array $items): array
    {
        $existing = Category::query()->get(['id', 'name', 'slug', 'type']);
        $declarations = $this->declarations($declared);
        $resolved = [];
        $errors = [];
        $created = [];
        $matched = [];

        foreach ($items as $index => $item) {
            $slugs = [];
            $newCategories = [];

            foreach (array_values(array_unique($item['category_slugs'])) as $slug) {
                $declaration = $declarations->get(self::matchKey($slug));
                $category = $this->findExisting($existing, $slug, $declaration['name'] ?? null);

                if ($category !== null) {
                    if ($category->type !== null && $category->type->value !== $item['type']) {
                        $errors["items.{$index}.product.category_slugs"][] = 'Item '.($index + 1).": category {$slug} matches the existing {$category->type->value} category {$category->slug}, which a {$item['type']} product cannot use. Use another category, or a name that does not match it.";

                        continue;
                    }

                    if ($category->slug !== $slug) {
                        $matched[$slug] = $category->slug;
                    }

                    $slugs[] = $category->slug;

                    continue;
                }

                if ($declaration === null) {
                    $errors["items.{$index}.product.category_slugs"][] = 'Item '.($index + 1).": category {$slug} does not exist. Use a slug from categories.json, or declare it in the file's categories list with a name and type.";

                    continue;
                }

                if ($declaration['type'] !== null && $declaration['type'] !== $item['type']) {
                    $errors["items.{$index}.product.category_slugs"][] = 'Item '.($index + 1).": the declared category {$declaration['name']} is {$declaration['type']}, which a {$item['type']} product cannot use.";

                    continue;
                }

                $slugs[] = $declaration['slug'];
                $newCategories[$declaration['slug']] = $declaration;
                $created[$declaration['slug']] = $declaration;
            }

            $resolved[] = ['category_slugs' => array_values(array_unique($slugs)), 'new_categories' => array_values($newCategories)];
        }

        return ['items' => $resolved, 'errors' => $errors, 'created' => array_values($created), 'matched' => $matched];
    }

    /**
     * The category to attach for one of an approved product's slugs, created
     * from its declaration when no category matches yet. Matches again first,
     * because an admin or an earlier item may have made it since the upload.
     *
     * @param  list<array{slug: string, name: string, type: string|null}>  $declared  The item's `new_categories`.
     *
     * @throws RuntimeException When the slug matches nothing and was not declared.
     */
    public function findOrCreate(string $slug, array $declared): Category
    {
        $declaration = collect($declared)->first(fn (array $category): bool => $category['slug'] === $slug);
        $category = $this->findExisting(Category::query()->get(['id', 'name', 'slug', 'type']), $slug, $declaration['name'] ?? null);

        if ($category !== null) {
            return $category;
        }

        if ($declaration === null) {
            throw new RuntimeException("Category {$slug} no longer exists.");
        }

        return Category::query()->create(['name' => $declaration['name'], 'type' => $declaration['type']]);
    }

    /**
     * @param  Collection<int, Category>  $existing
     */
    private function findExisting(Collection $existing, string $slug, ?string $name): ?Category
    {
        $exact = $existing->first(fn (Category $category): bool => $category->slug === $slug);

        if ($exact !== null) {
            return $exact;
        }

        $keys = array_filter([self::matchKey($slug), $name === null ? null : self::matchKey($name)]);

        return $existing->first(fn (Category $category): bool => in_array(self::matchKey($category->slug), $keys, true)
            || in_array(self::matchKey($category->name), $keys, true));
    }

    /**
     * Declarations keyed by every spelling an item may use for them: their
     * name, and the slug they were given or would get.
     *
     * @param  list<array{name: string, type?: string|null, slug?: string|null}>  $declared
     * @return Collection<string, array{slug: string, name: string, type: string|null}>
     */
    private function declarations(array $declared): Collection
    {
        $byKey = collect();

        foreach ($declared as $category) {
            $name = trim($this->sanitizer->clean($category['name']));
            $declaration = ['slug' => Str::slug($name), 'name' => $name, 'type' => $category['type'] ?? null];

            foreach (array_filter([$name, $category['slug'] ?? null]) as $spelling) {
                $byKey->put(self::matchKey($spelling), $declaration);
            }
        }

        return $byKey;
    }
}
