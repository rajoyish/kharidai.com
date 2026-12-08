<?php

namespace App\Services\Telegram\AdminBot;

use App\Events\ActiveOfferChanged;
use App\Events\ImportBatchCreated;
use App\Events\OfferCostChanged;
use App\Events\VariantOffersExhausted;
use App\Events\VariantOffersRestocked;
use App\Models\ProductVariant;
use App\Services\Procurement\PriceCalculator;
use App\Services\Procurement\SupplierPricingRule;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Events\Dispatcher;

/**
 * Tells the super admin about supplier offer changes, with buttons to act on
 * them. Nothing here changes the catalog by itself: a stock change a verified
 * supplier's scan already made is reported, with a button to undo it.
 *
 * Queued, so a scan or a webhook never waits on Telegram. Kept out of
 * app/Listeners and registered by subscription in AppServiceProvider, so event
 * discovery cannot register it a second time.
 */
class CatalogAlerts implements ShouldQueue
{
    /** A variant deleted before the alert runs needs no alert. */
    public bool $deleteWhenMissingModels = true;

    public function __construct(
        private readonly AdminNotifier $notifier,
        private readonly CallbackStore $callbacks,
        private readonly CatalogBotActions $catalog,
        private readonly ImportBotActions $imports,
        private readonly PriceCalculator $calculator,
        private readonly SupplierPricingRule $pricingRule,
    ) {}

    public function activeOfferChanged(ActiveOfferChanged $event): void
    {
        $variant = $event->variant->loadMissing('product');
        $event->offer->loadMissing('supplier');

        $this->notifier->send(new BotReply(
            '🔁 <b>'.$this->name($variant).'</b> now buys from '.e($event->offer->supplier->name)
                .' at '.$this->credits($event->offer->cost_credits).' credits. The selling price is unchanged.',
            [[
                $this->callbacks->button('🧮 Quote price', 'variant.quote', ['id' => $variant->id]),
                $this->callbacks->button('🧾 Offers', 'variant.offers', ['id' => $variant->id]),
            ]],
        ), "offer-changed:{$variant->id}:{$event->offer->id}");
    }

    public function offerCostChanged(OfferCostChanged $event): void
    {
        $variant = $event->variant->loadMissing(['product', 'supplier']);
        $quoteReply = $this->catalog->quote($variant->id);
        $isLoss = $this->sellsAtALoss($variant);

        $header = ($isLoss ? '🚨 <b>Urgent: now selling at a loss.</b> ' : '💱 ')
            .'<b>'.$this->name($variant).'</b> costs '.$this->credits($variant->supplier_cost_credits)
            .' credits now (was '.$this->credits($event->previousCostCredits).').';

        $this->notifier->send(
            new BotReply($header."\n\n".$quoteReply->html, $quoteReply->keyboard),
            "cost-changed:{$variant->id}:{$variant->supplier_cost_credits}",
        );
    }

    public function offersExhausted(VariantOffersExhausted $event): void
    {
        $variant = $event->variant->loadMissing('product');
        $adminLink = [Keyboard::link('🌐 Open in admin', route('admin.products.variants.pricing.show', ['product' => $variant->product, 'variant' => $variant]))];

        if ($event->wasApplied) {
            $this->notifier->send(new BotReply(
                '🔴 No supplier has <b>'.$this->name($variant).'</b> in stock, so it was marked out of stock automatically.',
                [
                    [Keyboard::style($this->callbacks->button('🟢 Undo: restock', 'variant.toggle_stock', ['id' => $variant->id]), 'success')],
                    $adminLink,
                ],
            ), "auto-out:{$variant->id}");

            return;
        }

        $this->notifier->send(new BotReply(
            '🔴 No supplier has <b>'.$this->name($variant).'</b> in stock. It is still listed as in stock.',
            [
                [
                    Keyboard::style($this->callbacks->button('🔴 Mark out of stock', 'variant.toggle_stock', ['id' => $variant->id]), 'danger'),
                    $this->callbacks->button('🙈 Ignore', 'alert.ignore'),
                ],
                $adminLink,
            ],
        ), "exhausted:{$variant->id}");
    }

    public function offersRestocked(VariantOffersRestocked $event): void
    {
        $variant = $event->variant->loadMissing('product');
        $event->offer->loadMissing('supplier');

        if ($event->wasApplied) {
            $this->notifier->send(new BotReply(
                '🟢 '.e($event->offer->supplier->name).' has <b>'.$this->name($variant).'</b> again, so it was restocked automatically.',
                [
                    [Keyboard::style($this->callbacks->button('🔴 Undo: mark out of stock', 'variant.toggle_stock', ['id' => $variant->id]), 'danger')],
                    [Keyboard::link('🌐 Open in admin', route('admin.products.variants.pricing.show', ['product' => $variant->product, 'variant' => $variant]))],
                ],
            ), "auto-restocked:{$variant->id}");

            return;
        }

        $this->notifier->send(new BotReply(
            '🟢 '.e($event->offer->supplier->name).' has <b>'.$this->name($variant).'</b> again. It is still marked out of stock.',
            [[
                Keyboard::style($this->callbacks->button('🟢 Restock', 'variant.toggle_stock', ['id' => $variant->id]), 'success'),
                $this->callbacks->button('🙈 Ignore', 'alert.ignore'),
            ]],
        ), "restocked:{$variant->id}");
    }

    public function importBatchCreated(ImportBatchCreated $event): void
    {
        $summary = $this->imports->show($event->batch->id);

        $this->notifier->send(new BotReply('📥 <b>New import batch to review</b>'."\n\n".$summary->html, $summary->keyboard));
    }

    /**
     * @return array<class-string, string>
     */
    public function subscribe(Dispatcher $events): array
    {
        return [
            ActiveOfferChanged::class => 'activeOfferChanged',
            OfferCostChanged::class => 'offerCostChanged',
            VariantOffersExhausted::class => 'offersExhausted',
            VariantOffersRestocked::class => 'offersRestocked',
            ImportBatchCreated::class => 'importBatchCreated',
        ];
    }

    /**
     * Whether the current selling price is below what the variant now costs.
     */
    private function sellsAtALoss(ProductVariant $variant): bool
    {
        if ($variant->supplier === null || $variant->supplier_cost_credits === null) {
            return false;
        }

        $quote = $this->calculator->quote($this->pricingRule->quoteInput($variant->supplier, $variant->supplier_cost_credits));

        return $quote['total_cost_npr'] !== null && $variant->price_npr < $quote['total_cost_npr'];
    }

    private function name(ProductVariant $variant): string
    {
        return e($variant->product->title.' · '.$variant->name);
    }

    private function credits(?string $credits): string
    {
        return $credits === null ? '—' : rtrim(rtrim($credits, '0'), '.');
    }
}
