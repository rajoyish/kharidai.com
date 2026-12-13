<?php

namespace App\Services\Telegram\AdminBot;

use App\Enums\ImportBatchStatus;
use App\Models\ImportBatch;
use App\Models\Product;
use App\Models\User;
use App\Services\Telegram\BotApi;

/**
 * Turns one Telegram update from the super admin into a reply.
 *
 * The webhook middleware has already checked the secret and the sender, so
 * everything here comes from the admin's private chat. A button press runs
 * the action stored behind it (see CallbackStore) and redraws the message it
 * sits on, so browsing feels like one screen instead of a growing thread; a
 * typed message is a command, a reply to a "send the new value" prompt, or a
 * forwarded supplier catalog message.
 */
class AdminBot
{
    private const MENU_LAUNCHER_LABEL = '🏠 Admin menu';

    /** The launcher's label before it had an icon, still on older keyboards. */
    private const LEGACY_MENU_LAUNCHER_LABEL = 'Open admin menu';

    public const MENU_COMMANDS = [
        ['command' => 'menu', 'description' => '🏠 Open Kharidai Admin'],
        ['command' => 'products', 'description' => '🛍 Browse available products'],
        ['command' => 'find', 'description' => '🔎 Find a product by name'],
        ['command' => 'batches', 'description' => '📥 Review pending import batches'],
        ['command' => 'scanner', 'description' => '🛰 Check the supplier scanner'],
        ['command' => 'product', 'description' => '📦 Open a product by ID'],
        ['command' => 'variant', 'description' => '🏷 Open a variant by ID'],
        ['command' => 'cancel', 'description' => '✖️ Cancel the current prompt'],
    ];

    private const HELP = <<<'HTML'
        ❔ <b>How to use the bot</b>

        🏠 /menu · the admin menu
        🛍 /products · browse live products
        🔎 /find <i>name</i> · search products
        📦 /product <i>id</i> · 🏷 /variant <i>id</i>
        📥 /batches · review imports: open an item to edit it, choose what it becomes and apply it
        🛰 /scanner · supplier scanner
        ✖️ /cancel · stop typing a new value

        📨 Forward a message from a supplier's bot to read its prices and stock.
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

        if (isset($update['callback_query'])) {
            $this->handleButton($update['callback_query'], $admin, $chatId);

            return;
        }

        if (isset($update['message'])) {
            $this->deliver($chatId, $this->handleMessage($update['message'], $admin, $chatId));
        }
    }

    /**
     * Run a pressed button and redraw the message it was pressed on.
     *
     * @param  array<string, mixed>  $callbackQuery
     */
    private function handleButton(array $callbackQuery, User $admin, int $chatId): void
    {
        $callbackId = (string) ($callbackQuery['id'] ?? '');
        $messageId = (int) ($callbackQuery['message']['message_id'] ?? 0);
        $entry = $this->callbacks->pull((string) ($callbackQuery['data'] ?? ''));

        if ($entry === null) {
            $this->api->answerCallbackQuery($callbackId, '⌛ That button has expired. Open the item again.', asPopup: true);

            return;
        }

        if ($entry['action'] === 'alert.ignore') {
            $this->api->answerCallbackQuery($callbackId, '🙈 Ignored');
            $this->api->clearButtons($chatId, $messageId);

            return;
        }

        $this->api->answerCallbackQuery($callbackId);

        $reply = $entry['confirm'] !== null
            ? $this->confirmation($entry['confirm'], $entry['action'], $entry['payload'])
            : $this->dispatch($entry['action'], $entry['payload'], $admin);

        $this->deliver($chatId, $reply, $messageId);
    }

    /**
     * Edit the message in place when there is one to edit, or send a new one.
     * A prompt for a typed reply is always a new message: Telegram cannot
     * turn an existing message into one.
     */
    private function deliver(int $chatId, BotReply $reply, ?int $editMessageId = null): void
    {
        if (! $reply->forceReply && $editMessageId !== null && $editMessageId > 0
            && $this->api->editMessageText($chatId, $editMessageId, $reply->html, $reply->keyboard)) {
            return;
        }

        $this->api->sendMessage($chatId, $reply->html, $reply->keyboard, $reply->forceReply);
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

        if ($text === self::MENU_LAUNCHER_LABEL || $text === self::LEGACY_MENU_LAUNCHER_LABEL) {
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

            if ($pending['action'] === 'item.search') {
                return $this->imports->picker((int) $pending['payload']['id'], (string) $pending['payload']['decision'], $text);
            }

            if ($pending['action'] === 'item.typed') {
                return $this->imports->saveTyped($pending['payload'], $text);
            }

            [$model] = explode('.', $pending['action'], 2);

            return $this->catalog->previewTyped($model, $pending['payload'], $text);
        }

        return $this->help();
    }

    private function command(string $text, int $chatId): BotReply
    {
        [$command, $argument] = array_pad(preg_split('/\s+/', $text, 2) ?: [], 2, '');
        $command = strtolower(explode('@', $command)[0]);

        return match ($command) {
            '/start', '/menu' => $this->setupMenu($chatId),
            '/products' => $this->catalog->availableProducts(),
            '/find' => $argument === '' ? $this->promptForSearch() : $this->catalog->search($argument),
            '/product' => ctype_digit($argument) ? $this->catalog->showProduct((int) $argument) : BotReply::text('📦 Send <code>/product 12</code>.'),
            '/variant' => ctype_digit($argument) ? $this->catalog->showVariant((int) $argument) : BotReply::text('🏷 Send <code>/variant 34</code>.'),
            '/batches' => $this->imports->pendingBatches(),
            '/scanner' => $this->scanner->status(),
            '/cancel' => BotReply::text($this->prompt->cancel() ? '✖️ Cancelled.' : '👌 Nothing to cancel.'),
            default => $this->help(),
        };
    }

    private function setupMenu(int $chatId): BotReply
    {
        $this->api->setCommandMenu($chatId, self::MENU_COMMANDS);
        $this->api->sendMenuLauncher($chatId, self::MENU_LAUNCHER_LABEL);

        return $this->menu();
    }

    /**
     * The home screen: what needs attention, and where to go.
     */
    private function menu(): BotReply
    {
        $liveProducts = Product::query()->listable()->count();
        $pendingBatches = ImportBatch::query()->where('status', ImportBatchStatus::Pending)->count();

        $html = "🏪 <b>Kharidai Admin</b>\n"
            .'🟢 '.$liveProducts.' live '.($liveProducts === 1 ? 'product' : 'products')
            .' · '.($pendingBatches > 0 ? '📥 '.$pendingBatches.' to review' : '✅ imports clear');

        return new BotReply($html, [
            [
                Keyboard::style($this->callbacks->button('🛍 Products', 'product.index'), 'primary'),
                $this->callbacks->button('🔎 Find', 'catalog.search'),
            ],
            [
                Keyboard::style($this->callbacks->button($pendingBatches > 0 ? "📥 Imports ({$pendingBatches})" : '📥 Imports', 'batch.index'), 'success'),
                $this->callbacks->button('🛰 Scanner', 'scanner.status'),
            ],
            [$this->callbacks->button('❔ Help', 'help')],
        ]);
    }

    private function help(): BotReply
    {
        return new BotReply(self::HELP, [[$this->callbacks->menuButton()]]);
    }

    private function promptForSearch(): BotReply
    {
        $this->prompt->await('catalog.search', []);

        return new BotReply("🔎 Send part of a product name.\n<i>Send /cancel to stop.</i>", forceReply: true);
    }

    /**
     * Ask before a button acts. "No" goes back to the screen the button was
     * on, so a cancelled change leaves the admin where they were.
     *
     * @param  array<string, mixed>  $payload
     */
    private function confirmation(string $question, string $action, array $payload): BotReply
    {
        $id = $payload['id'] ?? null;

        [$backAction, $backPayload] = match (true) {
            in_array($action, ['variant.pin', 'variant.unpin'], true) => ['variant.offers', ['id' => $id]],
            str_starts_with($action, 'product.') => ['product.show', ['id' => $id]],
            str_starts_with($action, 'variant.') => ['variant.show', ['id' => $id]],
            str_starts_with($action, 'batch.') => ['batch.show', ['id' => $id]],
            str_starts_with($action, 'item.') => ['item.show', ['id' => $id]],
            default => ['noop', []],
        };

        return new BotReply('❓ '.e($question), [[
            Keyboard::style($this->callbacks->button('✅ Yes', $action, $payload), 'success'),
            Keyboard::style($this->callbacks->button('✖️ No', $backAction, $backPayload), 'danger'),
        ]]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function dispatch(string $action, array $payload, User $admin): BotReply
    {
        $id = (int) ($payload['id'] ?? 0);

        return match ($action) {
            'menu' => $this->menu(),
            'help' => $this->help(),
            'noop' => new BotReply('✖️ Cancelled. Nothing changed.', [[$this->callbacks->menuButton()]]),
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
            'batch.show' => $this->imports->show($id, (int) ($payload['page'] ?? 1)),
            'batch.approve' => $this->imports->approve($id, $admin),
            'batch.reject' => $this->imports->reject($id, $admin),
            'item.show' => $this->imports->showItem($id),
            'item.decide' => $this->imports->decide($id, (string) $payload['decision'], isset($payload['target']) ? (int) $payload['target'] : null),
            'item.pick' => $this->imports->picker($id, (string) $payload['decision']),
            'item.search' => $this->imports->promptSearch($id, (string) $payload['decision']),
            'item.edit' => $this->imports->promptEdit($id, (string) $payload['field']),
            'item.apply' => $this->imports->applyItem($id, $admin),
            'scanner.status' => $this->scanner->status(),
            'scanner.scan_now' => $this->scanner->scanNow($id),
            'purchase.undo' => $this->scanner->undoPurchase($id),
            default => BotReply::text('🤷 Unknown action.'),
        };
    }
}
