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
 *       "key_pattern": "^item:(\\w+):",        // optional: the stable part of the button's data, in group 1
 *       "name_prefix": "source"                // optional, with "key": "button": put the label of the menu
 *                                              // button that opened the listing in front of each name, for bots
 *                                              // whose nested menus list "USA 50 USD" under several brands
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
 *
 * A recipe may also say how to open each product's own page, for exports:
 *
 *     "details": {
 *       "button": "USDT|out of stock",          // the product buttons to open
 *       "back": "Back to List",                // the button that returns to the listing
 *       "pattern": "📦\\s*(?<name>[^\\n]+).*?📝\\s*(?:Description:)?\\s*(?<description>.+?)\\s*💵"
 *     }
 *
 * `details.pattern` is optional and matches the whole page (dot matches new
 * lines): `description` narrows the text kept, otherwise the whole page is;
 * `name` gives the product's full name, which bots often cut short on
 * buttons. Product pages never count as items: prices come from listings.
 *
 * A bot's wallet screen, forwarded to the admin bot, gives the wallet's
 * balance. A default pattern reads labels such as "Available balance: 0.18$"
 * and "Current Balance: 0.00 USDT"; a recipe whose bot words it differently
 * gives its own, with a `balance` group:
 *
 *     "wallet": { "pattern": "Credits left:\\s*(?<balance>[\\d.,]+)" }
 *
 * A bot's purchase receipt or order list, forwarded the same way, gives
 * purchases for the ledger. Default patterns read receipts ("Total Paid: 1.2
 * USDT", "Product: ...", "Quantity: 1") and order lines ("AB-12CD34 — Plan
 * ×1 — 1.82$", then "Status: Delivered"). A recipe whose bot words them
 * differently gives its own, matched once per purchase (`^` and `$` at each
 * line), with a `total` group and optional `product`, `quantity`,
 * `reference` (the bot's order number) and `status` groups:
 *
 *     "purchase": { "pattern": "Bought (?<quantity>\\d+) x (?<product>.+?) for (?<total>[\\d.,]+)" }
 */
class RecipeParser
{
    /** Reads "Available balance: 0.18$", "Current Balance: 0.00 USDT" and the like. */
    public const DEFAULT_WALLET_PATTERN = '\bbalance\b[^\d\n]{0,12}(?<balance>\d[\d,]*(?:\.\d+)?)';

    /** Reads "Total Paid: 1.2 USDT", "Amount charged: 3$" and the like. */
    public const DEFAULT_PURCHASE_TOTAL_PATTERN = '\b(?:total|amount)\s+(?:paid|charged)\b[^\d\n]{0,12}(?<total>\d[\d,]*(?:\.\d+)?)';

    public const DEFAULT_PURCHASE_PRODUCT_PATTERN = '\bproduct\b[^\S\n]*:[^\S\n]*(?<product>[^\n]+)';

    public const DEFAULT_PURCHASE_QUANTITY_PATTERN = '\b(?:quantity|qty)\b[^\d\n]{0,12}(?<quantity>\d+)';

    /** Reads order lines such as "AB-12CD34 — Plan 30 days ×1 — 1.82$", with an optional "Status: ..." line under each. */
    public const DEFAULT_ORDER_LINE_PATTERN = '^\W*(?<reference>[A-Z]{1,6}-[A-Z0-9]{4,})\s*[—–-]\s*(?<product>.+?)\s+[×x]\s*(?<quantity>\d+)\s*[—–-]\s*\D{0,3}(?<total>\d[\d,]*(?:\.\d+)?)[^\n]*(?:\R[^\S\n]*status\s*:\s*(?<status>[^\n]+))?';

    /** Orders in one of these states never took the credits, or gave them back. */
    private const UNPAID_ORDER_STATUS_PATTERN = '\b(?:refund\w*|cancel+ed|failed|rejected|expired|unpaid)\b';

    public function __construct(private readonly CreditTextSanitizer $sanitizer) {}

    /**
     * The purchases a message from the supplier's bot shows: one for a
     * receipt, one per order for an order list, none for anything else.
     * Totals are converted with `credits_per_unit`, exactly as prices are; a
     * purchase without a quantity is for one item. An order whose status says
     * it was refunded, cancelled or failed is left out. `reference` is the
     * bot's own order number, when it shows one.
     *
     * @param  array<string, mixed>  $recipe
     * @return list<array{reference: string|null, product: string|null, quantity: int, total_credits: string}>
     */
    public function purchases(array $recipe, string $text): array
    {
        if ($this->errors($recipe) !== []) {
            return [];
        }

        if (filled($recipe['purchase']['pattern'] ?? null)) {
            $matches = $this->allMatches((string) $recipe['purchase']['pattern'], $text);
        } else {
            $matches = $this->allMatches(self::DEFAULT_ORDER_LINE_PATTERN, $text);

            if ($matches === [] && preg_match($this->compile(self::DEFAULT_PURCHASE_TOTAL_PATTERN, false), $text, $match) === 1) {
                preg_match($this->compile(self::DEFAULT_PURCHASE_PRODUCT_PATTERN, false), $text, $productMatch);
                preg_match($this->compile(self::DEFAULT_PURCHASE_QUANTITY_PATTERN, false), $text, $quantityMatch);
                $matches = [$match + ['product' => $productMatch['product'] ?? '', 'quantity' => $quantityMatch['quantity'] ?? '']];
            }
        }

        $unpaid = $this->compile(self::UNPAID_ORDER_STATUS_PATTERN, false);
        $purchases = [];

        foreach ($matches as $match) {
            $total = $this->number((string) ($match['total'] ?? ''));

            if ($total === null || $total <= 0 || preg_match($unpaid, (string) ($match['status'] ?? '')) === 1) {
                continue;
            }

            $product = $this->sanitizer->clean(trim((string) ($match['product'] ?? '')));
            $reference = trim((string) ($match['reference'] ?? ''));

            $purchases[] = [
                'reference' => $reference === '' ? null : mb_substr($reference, 0, 255),
                'product' => $product === '' ? null : mb_substr($product, 0, 255),
                'quantity' => max(1, (int) ($match['quantity'] ?? 0)),
                'total_credits' => WalletCredits::toDecimal((int) round($total * (float) ($recipe['credits_per_unit'] ?? 1) * WalletCredits::SCALE)),
            ];
        }

        return $purchases;
    }

    /**
     * Every match of a pattern in the message; `^` and `$` match at each line.
     *
     * @return list<array<array-key, string>>
     */
    private function allMatches(string $pattern, string $text): array
    {
        preg_match_all($this->compile($pattern, false).'m', $text, $matches, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);

        return array_map(fn (array $match): array => array_map(fn (?string $value): string => (string) $value, $match), $matches);
    }

    /**
     * The wallet balance a message from the supplier's bot shows, in credits,
     * or null when it shows none. The bot's amount is converted with
     * `credits_per_unit`, exactly as prices are.
     *
     * @param  array<string, mixed>  $recipe
     */
    public function walletBalance(array $recipe, string $text): ?string
    {
        if ($this->errors($recipe) !== []) {
            return null;
        }

        $pattern = filled($recipe['wallet']['pattern'] ?? null) ? (string) $recipe['wallet']['pattern'] : self::DEFAULT_WALLET_PATTERN;

        if (preg_match($this->compile($pattern, false), $text, $match) !== 1 || ($match['balance'] ?? '') === '') {
            return null;
        }

        $amount = $this->number((string) $match['balance']);

        if ($amount === null || $amount < 0) {
            return null;
        }

        return WalletCredits::toDecimal((int) round($amount * (float) ($recipe['credits_per_unit'] ?? 1) * WalletCredits::SCALE));
    }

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
        $prefixesSource = ($extract['name_prefix'] ?? null) === 'source';

        $items = [];

        foreach ($messages as $message) {
            if (! is_array($message) || ($message['details'] ?? false) === true) {
                continue;
            }

            $prefix = $prefixesSource ? $this->sourcePrefix($message) : null;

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

                if ($prefix !== null && ! str_contains($this->normalize($name), $this->normalize($prefix))) {
                    $name = "{$prefix} · {$name}";
                }

                $key = $this->itemKey($name, $keyByButton ? $this->buttonKey($button, $keyPattern) : null);

                $items[$key] = [
                    'key' => $key,
                    'name' => mb_substr($name, 0, 255),
                    'cost_credits' => $price === null ? null : WalletCredits::toDecimal((int) round($price * $creditsPerUnit * WalletCredits::SCALE)),
                    'in_stock' => ! $isOutOfStock,
                ];
            }
        }

        return array_values($items);
    }

    /**
     * Add what each item's own product page says, read by `recipe.details`:
     * `supplier_title`, the full name, and `supplier_description`, the text
     * as the supplier wrote it, coin names replaced. Pages are matched to
     * items by the button that opened them, keyed as the item is; an item
     * whose page was not read gets nulls.
     *
     * @param  array<string, mixed>  $recipe
     * @param  list<array{key: string, name: string, cost_credits: string|null, in_stock: bool}>  $items
     * @param  array<array-key, mixed>  $messages
     * @return list<array{key: string, name: string, cost_credits: string|null, in_stock: bool, supplier_title: string|null, supplier_description: string|null}>
     */
    public function withDetails(array $recipe, array $items, array $messages): array
    {
        $pages = $this->errors($recipe) === [] ? $this->detailPages($recipe, $messages) : [];

        return array_map(fn (array $item): array => [
            ...$item,
            'supplier_title' => $pages[$item['key']]['title'] ?? null,
            'supplier_description' => $pages[$item['key']]['description'] ?? null,
        ], $items);
    }

    /**
     * @param  array<string, mixed>  $recipe
     * @param  array<array-key, mixed>  $messages
     * @return array<string, array{title: string|null, description: string|null}>
     */
    private function detailPages(array $recipe, array $messages): array
    {
        $extract = $recipe['extract'];
        $listingPattern = $this->compile((string) $extract['pattern'], false);
        $keyPattern = filled($extract['key_pattern'] ?? null) ? $this->compile((string) $extract['key_pattern'], false) : null;
        $keyByButton = ($extract['key'] ?? 'name') === 'button';
        $pagePattern = filled($recipe['details']['pattern'] ?? null) ? $this->compile((string) $recipe['details']['pattern'], true) : null;

        $pages = [];

        foreach ($messages as $message) {
            if (! is_array($message) || ($message['details'] ?? false) !== true || ! is_array($message['source_button'] ?? null)) {
                continue;
            }

            $button = $message['source_button'];
            $label = trim((string) ($button['text'] ?? ''));
            $name = preg_match($listingPattern, $label, $match) === 1 && trim((string) ($match['name'] ?? '')) !== '' ? trim($match['name']) : $label;
            $key = $this->itemKey($this->sanitizer->clean($name), $keyByButton ? $this->buttonKey($button, $keyPattern) : null);

            $text = $this->tidy((string) ($message['text'] ?? ''));
            $match = [];

            if ($pagePattern !== null) {
                preg_match($pagePattern, $text, $match);
            }

            $title = $this->tidy((string) ($match['name'] ?? ''));
            $description = $this->tidy((string) ($match['description'] ?? $text));

            $pages[$key] = [
                'title' => $title === '' ? null : mb_substr($this->sanitizer->clean($title), 0, 255),
                'description' => $description === '' ? null : $this->sanitizer->clean($description),
            ];
        }

        return $pages;
    }

    /**
     * The label of the menu button that opened a listing, to put in front of
     * its item names, or null when the listing was not opened by one. A
     * trailing count such as "(12)" is left off.
     *
     * @param  array<array-key, mixed>  $message
     */
    private function sourcePrefix(array $message): ?string
    {
        $label = is_array($message['source_button'] ?? null) ? (string) ($message['source_button']['text'] ?? '') : '';
        $label = trim(preg_replace('/\s*[(\[]\s*\d+\s*[)\]]\s*$/u', '', $this->sanitizer->clean($label)) ?? '');

        return $label === '' ? null : $label;
    }

    /**
     * Trim each line and drop runs of blank lines, keeping the paragraphs.
     */
    private function tidy(string $text): string
    {
        $lines = array_map(trim(...), preg_split('/\R/u', $text) ?: []);

        return trim(preg_replace('/\n{3,}/', "\n\n", implode("\n", $lines)) ?? '');
    }

    private function itemKey(string $name, ?string $buttonKey): string
    {
        return mb_substr($buttonKey !== null ? 'btn:'.$buttonKey : 'name:'.$this->normalize($name), 0, 191);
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

        if (isset($extract['name_prefix'])) {
            if ($extract['name_prefix'] !== 'source') {
                $errors[] = '"extract.name_prefix" must be "source".';
            } elseif (($extract['key'] ?? 'name') !== 'button') {
                // A name key would change with the prefix, and product pages could no longer be matched to items.
                $errors[] = '"extract.name_prefix" needs "extract.key": "button".';
            }
        }

        if (array_key_exists('pages', $recipe)) {
            $this->validatePages($recipe['pages'], 'pages', $errors);
        }

        if (array_key_exists('items', $recipe)) {
            $this->validateOpener($recipe['items'], 'items', false, 0, $errors);
        }

        if (array_key_exists('details', $recipe)) {
            $this->validateOpener($recipe['details'], 'details', true, 0, $errors);
        }

        if (array_key_exists('wallet', $recipe)) {
            $walletPattern = is_array($recipe['wallet']) ? ($recipe['wallet']['pattern'] ?? null) : null;

            if (! is_string($walletPattern) || $walletPattern === '' || @preg_match($this->compile($walletPattern, false), '') === false) {
                $errors[] = '"wallet.pattern" must be a valid regular expression.';
            } elseif (! str_contains($walletPattern, '(?<balance>')) {
                $errors[] = '"wallet.pattern" needs a (?<balance>...) group.';
            }
        }

        if (array_key_exists('purchase', $recipe)) {
            $purchasePattern = is_array($recipe['purchase']) ? ($recipe['purchase']['pattern'] ?? null) : null;

            if (! is_string($purchasePattern) || $purchasePattern === '' || @preg_match($this->compile($purchasePattern, false), '') === false) {
                $errors[] = '"purchase.pattern" must be a valid regular expression.';
            } elseif (! str_contains($purchasePattern, '(?<total>')) {
                $errors[] = '"purchase.pattern" needs a (?<total>...) group.';
            }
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

    /**
     * @param  list<string>  $errors
     */
    private function validatePages(mixed $pages, string $path, array &$errors): void
    {
        if (! is_array($pages) || ! is_string($pages['next'] ?? null) || $pages['next'] === '') {
            $errors[] = "\"{$path}\" needs \"next\": the button that opens the next page.";

            return;
        }

        if (@preg_match($this->compile($pages['next'], false), '') === false) {
            $errors[] = "\"{$path}.next\" is not a valid regular expression.";
        }

        if (isset($pages['max']) && (! is_int($pages['max']) || $pages['max'] < 1)) {
            $errors[] = "\"{$path}.max\" must be a positive integer.";
        }
    }

    /**
     * @param  list<string>  $errors
     */
    private function validateOpener(mixed $opener, string $path, bool $isDetails, int $depth, array &$errors): void
    {
        if (! is_array($opener) || ! is_string($opener['button'] ?? null) || $opener['button'] === '') {
            $errors[] = $isDetails
                ? '"details" needs "button": the product buttons to open.'
                : "\"{$path}\" needs \"button\": the buttons to open.";

            return;
        }

        $regexFields = $isDetails ? ['button', 'data', 'back', 'pattern'] : ['button', 'data', 'back'];

        foreach ($regexFields as $field) {
            if (isset($opener[$field]) && (! is_string($opener[$field]) || @preg_match($this->compile($opener[$field], false), '') === false)) {
                $errors[] = "\"{$path}.{$field}\" is not a valid regular expression.";
            }
        }

        if (isset($opener['max']) && (! is_int($opener['max']) || $opener['max'] < 1)) {
            $errors[] = "\"{$path}.max\" must be a positive integer.";
        }

        if (isset($opener['skip_styles'])) {
            if (! is_array($opener['skip_styles']) || array_any($opener['skip_styles'], fn (mixed $style): bool => ! in_array($style, ['danger', 'primary', 'success'], true))) {
                $errors[] = "\"{$path}.skip_styles\" must list \"danger\", \"primary\" or \"success\".";
            }
        }

        if (! $isDetails && array_key_exists('pages', $opener)) {
            $this->validatePages($opener['pages'], "{$path}.pages", $errors);
        }

        if (! $isDetails && array_key_exists('items', $opener)) {
            if ($depth >= 4) {
                $errors[] = "\"{$path}.items\" is nested too deeply.";
            } else {
                $this->validateOpener($opener['items'], "{$path}.items", false, $depth + 1, $errors);
            }
        }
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
