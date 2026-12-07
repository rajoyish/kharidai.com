<?php

namespace App\Services\Telegram\Scanner;

use App\Casts\WalletCredits;
use App\Services\CatalogImport\CreditTextSanitizer;

/**
 * Reads items, prices and stock out of a supplier bot's messages using the
 * `extract` part of the supplier's scan recipe:
 *
 *     "extract": {
 *       "scope": "line",                       // "line": one item per matching line; "message": one per message;
 *                                              // "buttons": one per button label, for bots that list prices on buttons
 *       "pattern": "^(?<name>.+?)\\s+[-–]\\s+(?<price>[\\d.,]+)",
 *       "out_of_stock": "sold out|out of stock|❌",
 *       "key": "name",                         // or "button": the item's button (the one that opened it, or its label's)
 *       "key_pattern": "^item:(\\w+):"         // optional: the stable part of the button's data, in group 1
 *     },
 *     "credits_per_unit": "1"                  // credits per unit of the bot's price
 *
 * `pattern` needs a `price` group, and a `name` group unless each item has its
 * own message opened by a button. A line without a price still counts when
 * `out_of_stock` matches it: many bots drop the price of a sold-out item, and
 * its cost is then reported as null. Patterns are case-insensitive. Nothing is
 * guessed: a message the pattern does not match is ignored, and a recipe that
 * matches nothing is reported as broken by the caller.
 *
 * The same rules read scanned messages and messages forwarded to the admin
 * bot, so both stay in step.
 */
class RecipeParser
{
    public function __construct(private readonly CreditTextSanitizer $sanitizer) {}

    /**
     * @param  array<string, mixed>  $recipe
     * @param  array<array-key, mixed>  $messages  Messages as the scanner reports them: text, and the button that opened each, if any.
     * @return list<array{key: string, name: string, cost_credits: string|null, in_stock: bool}>
     */
    public function parse(array $recipe, array $messages): array
    {
        if ($this->errors($recipe) !== []) {
            return [];
        }

        $extract = $recipe['extract'];
        $scope = in_array($extract['scope'] ?? 'line', ['message', 'buttons'], true) ? $extract['scope'] : 'line';
        $pattern = $this->compile((string) $extract['pattern'], $scope === 'message');
        $keyPattern = filled($extract['key_pattern'] ?? null) ? $this->compile((string) $extract['key_pattern'], false) : null;
        $outOfStock = filled($extract['out_of_stock'] ?? null) ? $this->compile((string) $extract['out_of_stock'], true) : null;
        $creditsPerUnit = (float) ($recipe['credits_per_unit'] ?? 1);
        $keyByButton = ($extract['key'] ?? 'name') === 'button';

        $items = [];

        foreach ($messages as $message) {
            if (! is_array($message)) {
                continue;
            }

            foreach ($this->chunks($message, $scope) as [$chunk, $button]) {
                if (preg_match($pattern, $chunk, $match) !== 1) {
                    continue;
                }

                $name = trim((string) ($match['name'] ?? $button['text'] ?? ''));
                $price = isset($match['price']) && $match['price'] !== '' ? $this->number((string) $match['price']) : null;
                $stockText = isset($match['stock']) && $match['stock'] !== '' ? (string) $match['stock'] : $chunk;
                $isOutOfStock = $outOfStock !== null && preg_match($outOfStock, $stockText) === 1;

                if ($name === '' || ($price === null && ! $isOutOfStock) || ($price !== null && $price <= 0)) {
                    continue;
                }

                $name = $this->sanitizer->clean($name);
                $buttonKey = $keyByButton ? $this->buttonKey($button, $keyPattern) : null;
                $key = $buttonKey !== null ? 'btn:'.$buttonKey : 'name:'.$this->normalize($name);

                $items[$key] = [
                    'key' => mb_substr($key, 0, 191),
                    'name' => mb_substr($name, 0, 255),
                    'cost_credits' => $price === null ? null : WalletCredits::toDecimal((int) round($price * $creditsPerUnit * WalletCredits::SCALE)),
                    'in_stock' => ! $isOutOfStock,
                ];
            }
        }

        return array_values($items);
    }

    /**
     * What is wrong with a recipe, so a broken one is refused when saved.
     *
     * @param  array<string, mixed>  $recipe
     * @return list<string>
     */
    public function errors(array $recipe): array
    {
        $errors = [];
        $extract = $recipe['extract'] ?? null;

        if (! is_array($extract) || ! is_string($extract['pattern'] ?? null) || $extract['pattern'] === '') {
            return ['The recipe needs "extract.pattern".'];
        }

        if (isset($extract['scope']) && ! in_array($extract['scope'], ['line', 'message', 'buttons'], true)) {
            $errors[] = '"extract.scope" must be "line", "message" or "buttons".';
        }

        foreach (['pattern', 'out_of_stock', 'key_pattern'] as $field) {
            if (is_string($extract[$field] ?? null) && $extract[$field] !== '' && @preg_match($this->compile($extract[$field], false), '') === false) {
                $errors[] = "\"extract.{$field}\" is not a valid regular expression.";
            }
        }

        if (! str_contains($extract['pattern'], '(?<price>')) {
            $errors[] = 'The pattern needs a (?<price>...) group.';
        }

        if (isset($recipe['credits_per_unit']) && (! is_numeric($recipe['credits_per_unit']) || (float) $recipe['credits_per_unit'] <= 0)) {
            $errors[] = '"credits_per_unit" must be a number above 0.';
        }

        foreach ((array) ($recipe['steps'] ?? []) as $index => $step) {
            if (! is_array($step) || (! is_string($step['send'] ?? null) && ! is_string($step['click'] ?? null))) {
                $errors[] = 'Step '.($index + 1).' needs "send" or "click".';
            }
        }

        return $errors;
    }

    /**
     * The pieces of a message to match, each with the button it belongs to:
     * the button that opened the message, or for "buttons" the label's own.
     *
     * @param  array<array-key, mixed>  $message
     * @return list<array{0: string, 1: array<array-key, mixed>|null}>
     */
    private function chunks(array $message, string $scope): array
    {
        if ($scope === 'buttons') {
            $buttons = array_merge(...array_values(array_filter((array) ($message['buttons'] ?? []), is_array(...))));

            return array_values(array_map(
                fn (array $button): array => [(string) ($button['text'] ?? ''), $button],
                array_filter($buttons, is_array(...)),
            ));
        }

        $text = is_string($message['text'] ?? null) ? $message['text'] : '';
        $button = is_array($message['source_button'] ?? null) ? $message['source_button'] : null;
        $pieces = $scope === 'message' ? [$text] : (preg_split('/\R/u', $text) ?: []);

        return array_map(fn (string $piece): array => [$piece, $button], $pieces);
    }

    /**
     * A key from the button's callback data (base64, as the scanner reports
     * it), narrowed to group 1 of `key_pattern` when the recipe gives one.
     *
     * @param  array<array-key, mixed>|null  $button
     */
    private function buttonKey(?array $button, ?string $keyPattern): ?string
    {
        $data = is_string($button['data'] ?? null) ? $button['data'] : '';

        if ($data === '') {
            return null;
        }

        if ($keyPattern === null) {
            return $data;
        }

        $decoded = base64_decode($data, true);

        return is_string($decoded) && preg_match($keyPattern, $decoded, $match) === 1 && ($match[1] ?? '') !== ''
            ? $match[1]
            : null;
    }

    private function compile(string $pattern, bool $dotAll): string
    {
        return '~'.str_replace('~', '\~', $pattern).'~iu'.($dotAll ? 's' : '');
    }

    /**
     * "1,299.50" and "2.04" read as numbers; a lone comma is a decimal point.
     */
    private function number(string $value): ?float
    {
        $value = str_replace([' ', "\u{00A0}"], '', $value);

        if (str_contains($value, ',') && str_contains($value, '.')) {
            $value = str_replace(',', '', $value);
        } elseif (str_contains($value, ',')) {
            $value = str_replace(',', '.', $value);
        }

        return is_numeric($value) ? (float) $value : null;
    }

    private function normalize(string $name): string
    {
        return trim(preg_replace('/\s+/u', ' ', mb_strtolower($name)) ?? $name);
    }
}
