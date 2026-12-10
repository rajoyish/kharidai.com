<?php

namespace App\Services\Telegram\AdminBot;

use App\Events\AccountCreated;
use App\Events\OrderReceived;
use App\Models\Order;
use App\Models\OrderItem;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Events\Dispatcher;

/**
 * Tells the super admin about new accounts and new orders.
 *
 * Queued, so sign-up and checkout never wait on Telegram: the cron-driven
 * worker sends each alert within about a minute. When Telegram is down the
 * job fails and is retried with growing gaps, and each alert goes out at most
 * once (see AdminNotifier::sendOnce()). Registered by subscription in
 * AppServiceProvider, like CatalogAlerts, so event discovery cannot add it twice.
 *
 * Alerts carry what triage needs and nothing more: no passwords or tokens,
 * no phone numbers or street addresses, and no order notes or service briefs.
 */
class ActivityAlerts implements ShouldQueue
{
    /** At most this many order lines are listed; the rest are counted. */
    private const MAX_LISTED_ITEMS = 10;

    public int $tries = 5;

    /** An account or order deleted before the alert runs needs no alert. */
    public bool $deleteWhenMissingModels = true;

    public function __construct(
        private readonly AdminNotifier $notifier,
    ) {}

    /**
     * Seconds to wait before each retry, so a short Telegram outage is ridden out.
     *
     * @return list<int>
     */
    public function backoff(): array
    {
        return [60, 300, 900, 3600];
    }

    public function accountCreated(AccountCreated $event): void
    {
        $user = $event->user;

        $this->notifier->sendOnce(new BotReply(implode("\n", [
            '👤 <b>New account</b>: '.e($user->name),
            '✉️ '.e($user->email),
            '🔑 Signed up with '.e($event->method->label()),
            '🕒 '.$this->time($user->created_at),
        ])), "account-created:{$user->id}");
    }

    public function orderReceived(OrderReceived $event): void
    {
        $order = $event->order->loadMissing(['user', 'items.productVariant.product', 'shipment']);

        $lines = [
            '🛒 <b>New order '.e($order->order_number).'</b>',
            '👤 '.e($order->user->name).' · '.e($order->user->email),
            '',
            ...$order->items->take(self::MAX_LISTED_ITEMS)->map(fn (OrderItem $item): string => '• '.$this->itemLine($item))->all(),
        ];

        if ($order->items->count() > self::MAX_LISTED_ITEMS) {
            $lines[] = '…and '.($order->items->count() - self::MAX_LISTED_ITEMS).' more';
        }

        $lines[] = '';
        $lines[] = '💰 Total <b>'.$this->rupees($order->total_amount).'</b>'
            .($order->shipping_total > 0 ? ' (shipping '.$this->rupees($order->shipping_total).')' : '');
        $lines[] = '💳 '.$this->payment($order);

        if ($order->shipment !== null) {
            $lines[] = '📦 Ships to '.e($order->shipment->city).($order->shipment->zone_name ? ' · '.e($order->shipment->zone_name) : '');
        }

        $lines[] = '🕒 '.$this->time($order->created_at);

        $this->notifier->sendOnce(new BotReply(
            implode("\n", $lines),
            [[Keyboard::link('🌐 Open order in admin', route('admin.orders.show', $order->uuid))]],
        ), "order-placed:{$order->id}");
    }

    /**
     * @return array<class-string, string>
     */
    public function subscribe(Dispatcher $events): array
    {
        return [
            AccountCreated::class => 'accountCreated',
            OrderReceived::class => 'orderReceived',
        ];
    }

    private function itemLine(OrderItem $item): string
    {
        $variant = $item->productVariant;
        $name = $variant === null ? 'Removed item' : $variant->product->title.' · '.$variant->name;
        $options = $item->selected_options ? ' ('.implode(', ', array_map(fn (string $key, mixed $value): string => $key.': '.(is_scalar($value) ? $value : json_encode($value)), array_keys($item->selected_options), $item->selected_options)).')' : '';

        return e($name.$options).' × '.$item->quantity.' — '.$this->rupees($item->price * $item->quantity);
    }

    /**
     * What the customer pays now and later. Every new order awaits payment.
     */
    private function payment(Order $order): string
    {
        if ($order->amount_due_now <= 0) {
            return 'Nothing to pay up front';
        }

        $plan = $order->payment_option?->label() ?? 'Pay full amount now';
        $later = $order->balance_due > 0 ? ', '.$this->rupees($order->balance_due).' on delivery' : '';

        return e($plan).': awaiting '.$this->rupees($order->amount_due_now).$later;
    }

    private function time(?CarbonInterface $time): string
    {
        return ($time ?? now())->copy()->setTimezone((string) config('telegram.alerts.time_zone'))->format(config('app.shop_time_format'));
    }

    private function rupees(float $amount): string
    {
        return 'Rs. '.number_format($amount, fmod($amount, 1.0) === 0.0 ? 0 : 2);
    }
}
