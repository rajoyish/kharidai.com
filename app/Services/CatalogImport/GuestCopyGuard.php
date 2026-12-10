<?php

namespace App\Services\CatalogImport;

/**
 * The confidentiality standard for copy every visitor sees: the product
 * description and its SEO title and description.
 *
 * That copy is a single-paragraph pitch of the product's value and core
 * capabilities, written as an official listing the brand itself would find
 * appropriate. How an order is fulfilled or activated, where the store
 * sources it, warranty terms, discount or promotion mechanics and anything
 * that hints at an unofficial route belong in the members-only terms
 * (variant.hidden_description) or the post-purchase guide, never here.
 *
 * This catches the common leaks by phrase, so it is a safety net behind the
 * written rules (the AI prompt and the agent skills), not a replacement for
 * them. Phrases are chosen so real product names (Telegram Premium, NordVPN,
 * Canva for Education) still pass.
 */
class GuestCopyGuard
{
    /**
     * What a leak reveals => the phrases that reveal it.
     *
     * @var array<string, string>
     */
    private const LEAKS = [
        'how it is delivered or activated' => '/\b(?:activation (?:link|code|key)s?|invite links?|invitation links?|redeem(?:ption)? codes?|cdk|gift ?card codes?|login (?:details|credentials)|account (?:details|credentials)|credentials|e-?mail (?:and|&|\+|\|) ?pass(?:word)?|email:pass|(?:shared|private|ready-made|separate|fresh|dedicated|personal|new) accounts?|accounts? (?:details|access)|(?:on|to|via) your (?:own )?e-?mail|we (?:will )?(?:send|deliver|activate|invite|upgrade)|sent to your (?:inbox|e-?mail)|activated on your|upgraded? (?:on|to) your (?:own )?account|seat in our)\b/iu',
        'where the store sources it' => '/\b(?:suppliers?|resell(?:er|ers|ing)?|wholesale|sourced? from|third[- ]party (?:sellers?|sources?|providers?)|our partners?)\b/iu',
        'warranty terms' => '/\b(?:warrant(?:y|ies|ied)|replacements? (?:guarantee|policy|within)|money-?back)\b/iu',
        'discount or promotion mechanics' => '/(?:\b(?:discount(?:s|ed)?|cheap(?:er|est|ly)?|bargain|promo(?:s|tions?|tional)?|coupons?|vouchers?|lowest price|best price|low price|half price|for less|budget-friendly|affordabl[ey]|save (?:up to )?\d+ ?%)\b|\d+ ?% off\b)/iu',
        'an unofficial route to the product' => '/\b(?:crack(?:ed)?|modded|unofficial|loophole|workaround|bypass(?:es|ing)?|hack(?:ed|s)?|grey[- ]market|gray[- ]market|edu (?:e-?mails?|accounts?)|student e-?mails?)\b/iu',
    ];

    /**
     * What the text reveals that guests must not see, each with the phrase
     * that gave it away, such as `how it is delivered or activated ("invite link")`.
     *
     * @return list<string>
     */
    public function problems(string $text): array
    {
        $problems = [];

        foreach (self::LEAKS as $leak => $pattern) {
            if (preg_match($pattern, $text, $match) === 1) {
                $problems[] = $leak.' ("'.mb_strtolower($match[0]).'")';
            }
        }

        return $problems;
    }

    /**
     * One message for a field, or null when it meets the standard.
     */
    public function message(string $text, string $field): ?string
    {
        $problems = $this->problems($text);

        return $problems === []
            ? null
            : "{$field} is public, so it must not reveal ".implode(', or ', $problems).'. Keep it to what the product is and does; put delivery, activation, warranty and usage notes in the members-only terms.';
    }

    /**
     * Whether the text is a single paragraph: no line breaks at all.
     */
    public function isOneParagraph(string $text): bool
    {
        return preg_match('/\R/u', trim($text)) !== 1;
    }
}
