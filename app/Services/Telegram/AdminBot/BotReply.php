<?php

namespace App\Services\Telegram\AdminBot;

/**
 * One message for the admin chat: HTML text, inline buttons, and whether it
 * asks the admin to type a reply.
 */
final readonly class BotReply
{
    /**
     * @param  list<list<array<string, mixed>>>  $keyboard
     */
    public function __construct(
        public string $html,
        public array $keyboard = [],
        public bool $forceReply = false,
    ) {}

    public static function text(string $html): self
    {
        return new self($html);
    }
}
