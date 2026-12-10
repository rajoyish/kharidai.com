<?php

namespace App\Services\CatalogImport;

use App\Enums\ProductType;
use Illuminate\Support\Str;

/**
 * Comparison keys for product titles and variant names, so the same offering
 * written two ways ("ChatGPT Plus - 1 Month", "chatgpt plus 1m") is found to
 * be one product or one variant.
 *
 * A key folds case, accents, punctuation and spacing, writes durations the
 * store's way (1 year => 12m, 30 days => 1m), and maps brand aliases from
 * `enrichment.product_aliases` to one canonical title. Keys are only for
 * matching: what is stored and shown is the canonical text itself.
 */
class CatalogNames
{
    /**
     * Day counts the store sells as whole months (see the enrichment rules).
     *
     * @var array<int, int>
     */
    private const DAYS_AS_MONTHS = [30 => 1, 60 => 2, 90 => 3, 180 => 6, 365 => 12];

    /**
     * The canonical title for a proposed product title: the alias target
     * when the title is a known alias, otherwise the title as written.
     */
    public function canonicalTitle(string $title): string
    {
        $aliases = $this->aliases();

        return $aliases[$this->fold($title)] ?? trim($title);
    }

    /**
     * Products with the same key are one product.
     */
    public function productKey(string $title, ProductType|string|null $type): string
    {
        $type = $type instanceof ProductType ? $type : (ProductType::tryFrom((string) $type) ?? ProductType::Digital);

        return $type->value.'|'.$this->fold($this->canonicalTitle($title));
    }

    /**
     * Variants of one product with the same key are one variant. A leading
     * product title is not part of the key: the canonical title first, so
     * "CapCut Pro - 1M" keys as "pro 1m" under "CapCut" and "CapCut Pro"
     * alike, then the alias as written, so "Gemini Pro - 3M" and
     * "Google AI Pro - 3M" match.
     */
    public function variantKey(string $productTitle, string $variantName): string
    {
        $name = $this->fold($variantName);

        foreach (array_unique([$this->fold($this->canonicalTitle($productTitle)), $this->fold($productTitle)]) as $prefix) {
            if ($prefix !== '' && str_starts_with($name.' ', $prefix.' ')) {
                $name = trim(substr($name, strlen($prefix)));

                break;
            }
        }

        return $this->durations($name);
    }

    /**
     * The variant name without its trailing qualifiers in parentheses:
     * "Adobe Express - 12M (Link)" => "Adobe Express - 12M".
     */
    public function withoutLabel(string $variantName): string
    {
        return trim((string) preg_replace('/(?:\s*\([^()]*\))+\s*$/', '', $variantName));
    }

    /**
     * Lower case, ASCII, words separated by single spaces.
     */
    public function fold(string $text): string
    {
        $text = Str::lower(Str::ascii($text));

        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', $text));
    }

    /**
     * Durations written one way: months as "<n>m", days as "<n>d", and the
     * day counts the store sells as months turned into months.
     */
    private function durations(string $folded): string
    {
        $folded = (string) preg_replace_callback('/\b(\d+)\s*(?:years?|yrs?|y)\b/', fn (array $m): string => ((int) $m[1] * 12).'m', $folded);
        $folded = (string) preg_replace('/\b(\d+)\s*(?:months?|mos?|mth|m)\b/', '$1m', $folded);
        $folded = (string) preg_replace_callback('/\b(\d+)\s*(?:days?|d)\b/', fn (array $m): string => isset(self::DAYS_AS_MONTHS[(int) $m[1]]) ? self::DAYS_AS_MONTHS[(int) $m[1]].'m' : $m[1].'d', $folded);

        return trim((string) preg_replace('/\s+/', ' ', $folded));
    }

    /**
     * Folded alias => canonical title.
     *
     * @return array<string, string>
     */
    private function aliases(): array
    {
        $aliases = [];

        foreach ((array) config('enrichment.product_aliases', []) as $alias => $canonical) {
            $aliases[$this->fold((string) $alias)] = (string) $canonical;
        }

        return $aliases;
    }
}
