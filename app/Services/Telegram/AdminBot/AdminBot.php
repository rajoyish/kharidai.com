<?php

namespace App\Services\Telegram\AdminBot;

use App\Models\User;
use App\Services\Telegram\BotApi;

/**
 * Turns one Telegram update from the super admin into a reply.
 *
 * The webhook middleware has already checked the secret and the sender, so
 * everything here comes from the admin's private chat. A button press runs
 * the action stored behind it (see CallbackStore); a typed message is a
 * command, a reply to a "send the new value" prompt, or a forwarded supplier
 * catalog message.
 */
class AdminBot
{
    private const MENU_LAUNCHER_LABEL = 'Open admin menu';

    public const MENU_COMMANDS = [
        ['command' => 'menu', 'description' => 'Open Kharidai Admin'],
        ['command' => 'products', 'description' => 'Browse available products'],
        ['command' => 'find', 'description' => 'Find a product by name'],
        ['command' => 'batches', 'description' => 'Review pending import batches'],
        ['command' => 'scanner', 'description' => 'Check the supplier scanner'],
        ['command' => 'product', 'description' => 'Open a product by ID'],
        ['command' => 'variant', 'description' => 'Open a variant by ID'],
        ['command' => 'cancel', 'description' => 'Cancel the current prompt'],
    ];

    private const HELP = <<<'HTML'
        <b>Catalog bot</b>
        /menu: open the admin menu
        /products: browse available products
        /find <i>name</i>: search products
        /product <i>id</i>, /variant <i>id</i>: open one
        /batches: import batches waiting for review
        /scanner: supplier scanner status
        /cancel: stop typing a new value

        Forward a message from a supplier's bot to read its prices and stock.
        HTML;

    public function __construct(
        private readonly BotApi $api,
        private readonly AdminIdentity $identity,
        private readonly CallbackStore $callbacks,
        private readonly ReplyPrompt $prompt,
        private readonly CatalogBotActions $catalog,
        private readonly ImportBotActions $imports,
        private readonly ScannerBotActions $scanner,
    ) {}

    /**
     * @param  array<string, mixed>  $update
     */
    public function handle(array $update): void
    {
        $admin = $this->identity->websiteUser();
        $chatId = $this->identity->telegramId();

        if ($admin === null || $chatId === null) {
            return;
        }

        $reply = match (true) {
            isset($update['callback_query']) => $this->handleButton($update['callback_query'], $admin),
            isset($update['message']) => $this->handleMessage($update['message'], $admin, $chatId),
            default => null,
        };

        if ($reply !== null) {
            $this->api->sendMessage($chatId, $reply->html, $reply->keyboard, $reply->forceReply);
        }
    }

    /**
     * @param  array<string, mixed>  $callbackQuery
     */
    private function handleButton(array $callbackQuery, User $admin): BotReply
    {
        $this->api->answerCallbackQuery((string) ($callbackQuery['id'] ?? ''));
        $entry = $this->callbacks->pull((string) ($callbackQuery['data'] ?? ''));

        if ($entry === null) {
            return BotReply::text('That button has expired. Open the item again.');
        }

        if ($entry['confirm'] !== null) {
            return new BotReply(e($entry['confirm']), [[
                $this->callbacks->button('Yes', $entry['action'], $entry['payload']),
                $this->callbacks->button('No', 'noop'),
            ]]);
        }

        return $this->dispatch($entry['action'], $entry['payload'], $admin);
    }

    /**
     * @param  array<string, mixed>  $message
     */
    private function handleMessage(array $message, User $admin, int $chatId): BotReply
    {
        if (isset($message['forward_origin'])) {
            return $this->scanner->readForwardedMessage($message, $admin);
        }

        $text = trim((string) ($message['text'] ?? ''));

        if ($text === self::MENU_LAUNCHER_LABEL) {
            return $this->menu();
        }

        if (str_starts_with($text, '/')) {
            return $this->command($text, $chatId);
        }

        $pending = $text === '' ? null : $this->prompt->take();

        if ($pending !== null) {
            if ($pending['action'] === 'catalog.search') {
                return $this->catalog->search($text);
            }

            [$model] = explode('.', $pending['action'], 2);

            return $this->catalog->previewTyped($model, $pending['payload'], $text);
        }

        return BotReply::text(self::HELP);
    }

    private function command(string $text, int $chatId): BotReply
    {
        [$command, $argument] = array_pad(preg_split('/\s+/', $text, 2) ?: [], 2, '');
        $command = strtolower(explode('@', $command)[0]);

        return match ($command) {
            '/start', '/menu' => $this->setupMenu($chatId),
            '/products' => $this->catalog->availableProducts(),
            '/find' => $argument === '' ? $this->promptForSearch() : $this->catalog->search($argument),
            '/product' => ctype_digit($argument) ? $this->catalog->showProduct((int) $argument) : BotReply::text('Send <code>/product 12</code>.'),
            '/variant' => ctype_digit($argument) ? $this->catalog->showVariant((int) $argument) : BotReply::text('Send <code>/variant 34</code>.'),
            '/batches' => $this->imports->pendingBatches(),
            '/scanner' => $this->scanner->status(),
            '/cancel' => BotReply::text($this->prompt->cancel() ? 'Cancelled.' : 'Nothing to cancel.'),
            default => BotReply::text(self::HELP),
        };
    }

    private function setupMenu(int $chatId): BotReply
    {
        $this->api->setCommandMenu($chatId, self::MENU_COMMANDS);
        $this->api->sendMenuLauncher($chatId, self::MENU_LAUNCHER_LABEL);

        return $this->menu();
    }

    private function menu(): BotReply
    {
        return new BotReply('<b>Kharidai Admin</b>', [
            [
                [...$this->callbacks->button('Browse products', 'product.index'), 'style' => 'primary'],
                $this->callbacks->button('Find products', 'catalog.search'),
            ],
            [
                [...$this->callbacks->button('Import batches', 'batch.index'), 'style' => 'success'],
                $this->callbacks->button('Scanner status', 'scanner.status'),
            ],
        ]);
    }

    private function promptForSearch(): BotReply
    {
        $this->prompt->await('catalog.search', []);

        return new BotReply('Send part of a product name. Send /cancel to stop.', forceReply: true);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function dispatch(string $action, array $payload, User $admin): BotReply
    {
        $id = (int) ($payload['id'] ?? 0);

        return match ($action) {
            'noop' => BotReply::text('OK, nothing changed.'),
            'alert.ignore' => BotReply::text('Ignored.'),
            'catalog.search' => $this->promptForSearch(),
            'product.index' => $this->catalog->availableProducts((int) ($payload['page'] ?? 1)),
            'product.show' => $this->catalog->showProduct($id),
            'product.toggle_visible' => $this->catalog->toggleProduct($id, 'is_visible', $admin),
            'product.toggle_stock' => $this->catalog->toggleProduct($id, 'in_stock', $admin),
            'product.edit' => $this->catalog->promptEdit('product', $id, (string) $payload['field']),
            'product.save' => $this->catalog->saveTyped('product', $payload, $admin),
            'variant.show' => $this->catalog->showVariant($id),
            'variant.toggle_stock' => $this->catalog->toggleVariantStock($id, $admin),
            'variant.edit' => $this->catalog->promptEdit('variant', $id, (string) $payload['field']),
            'variant.save' => $this->catalog->saveTyped('variant', $payload, $admin),
            'variant.quote' => $this->catalog->quote($id),
            'variant.apply_quote' => $this->catalog->applyQuote($id, (array) $payload['input'], $admin),
            'variant.offers' => $this->catalog->offers($id),
            'variant.pin' => $this->catalog->pin($id, (int) $payload['offer_id'], $admin),
            'variant.unpin' => $this->catalog->pin($id, null, $admin),
            'batch.index' => $this->imports->pendingBatches(),
            'batch.show' => $this->imports->show($id),
            'batch.approve' => $this->imports->approve($id, $admin),
            'batch.reject' => $this->imports->reject($id, $admin),
            'scanner.status' => $this->scanner->status(),
            'scanner.scan_now' => $this->scanner->scanNow($id),
            default => BotReply::text('Unknown action.'),
        };
    }
}
