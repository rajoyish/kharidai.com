<?php

namespace App\Services\Telegram\AdminBot;

/**
 * Lays out inline buttons for the admin bot.
 */
final class Keyboard
{
    /**
     * Put buttons side by side, $columns to a row.
     *
     * @param  iterable<array<string, mixed>>  $buttons
     * @return list<list<array<string, mixed>>>
     */
    public static function grid(iterable $buttons, int $columns = 2): array
    {
        $buttons = is_array($buttons) ? array_values($buttons) : iterator_to_array($buttons, false);

        return $buttons === [] ? [] : array_chunk($buttons, $columns);
    }

    /**
     * Colour a button: primary (blue), success (green) or danger (red).
     *
     * @param  array<string, mixed>  $button
     * @return array<string, mixed>
     */
    public static function style(array $button, string $style): array
    {
        return [...$button, 'style' => $style];
    }

    /**
     * A button that opens a page in the browser.
     *
     * @return array{text: string, url: string}
     */
    public static function link(string $text, string $url): array
    {
        return ['text' => $text, 'url' => $url];
    }
}
