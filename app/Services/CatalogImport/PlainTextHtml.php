<?php

namespace App\Services\CatalogImport;

/**
 * Turns typed or imported plain text into the rich editor's HTML: one <p>
 * per paragraph (blank-line separated), line breaks kept, everything escaped.
 */
class PlainTextHtml
{
    public static function from(?string $text): ?string
    {
        $paragraphs = array_filter(
            preg_split('/\R\s*\R/u', trim((string) $text)) ?: [],
            fn (string $paragraph): bool => trim($paragraph) !== '',
        );

        if ($paragraphs === []) {
            return null;
        }

        return implode('', array_map(
            fn (string $paragraph): string => '<p>'.nl2br(e(trim($paragraph)), false).'</p>',
            $paragraphs,
        ));
    }

    /**
     * Whether the text is a single paragraph.
     */
    public static function isOneParagraph(string $text): bool
    {
        return preg_match('/\R\s*\R/u', trim($text)) !== 1;
    }
}
