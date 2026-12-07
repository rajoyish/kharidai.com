<?php

namespace App\Services\CatalogImport;

use App\Models\ProductVariant;
use Illuminate\Support\Collection;

/**
 * Suggests which existing variants a newly seen supplier item might be, by
 * comparing normalised names. Only a suggestion: nothing is linked until the
 * admin confirms.
 */
class SimilarVariantSuggester
{
    /** Least similarity, in percent, worth suggesting. */
    private const MIN_SIMILARITY = 45.0;

    /** @var Collection<int, array{id: int, name: string}>|null */
    private ?Collection $catalog = null;

    /**
     * @return list<int> Variant IDs, best match first.
     */
    public function suggest(string $name, int $limit = 3): array
    {
        $needle = $this->normalize($name);

        if ($needle === '') {
            return [];
        }

        return array_values($this->catalog()
            ->map(function (array $variant) use ($needle): array {
                similar_text($needle, $variant['name'], $percent);

                return ['id' => $variant['id'], 'score' => $percent];
            })
            ->filter(fn (array $match): bool => $match['score'] >= self::MIN_SIMILARITY)
            ->sortByDesc('score')
            ->take($limit)
            ->map(fn (array $match): int => $match['id'])
            ->all());
    }

    /**
     * Every variant's normalised "product variant" name, loaded once.
     *
     * @return Collection<int, array{id: int, name: string}>
     */
    private function catalog(): Collection
    {
        return $this->catalog ??= ProductVariant::query()
            ->with('product:id,title')
            ->get(['id', 'product_id', 'name'])
            ->map(fn (ProductVariant $variant): array => [
                'id' => $variant->id,
                'name' => $this->normalize($variant->product->title.' '.$variant->name),
            ]);
    }

    private function normalize(string $name): string
    {
        $name = mb_strtolower($name);
        $name = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $name) ?? $name;

        return trim(preg_replace('/\s+/u', ' ', $name) ?? $name);
    }
}
