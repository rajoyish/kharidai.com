<?php

namespace App\Services\Telegram\AdminBot;

use App\Enums\ImportBatchStatus;
use App\Enums\ImportItemKind;
use App\Enums\ImportItemStatus;
use App\Models\ImportBatch;
use App\Models\ImportBatchItem;
use App\Models\User;
use App\Services\CatalogImport\ApplyImportBatch;
use Illuminate\Support\Str;

/**
 * Import batches in the admin bot: list, summarise, approve or reject.
 *
 * Approving from the bot applies only items that need no choice (changed and
 * disappeared items, and anything already decided in the admin panel). New
 * items need a decision about where they go, which the admin panel is for.
 */
class ImportBotActions
{
    public function __construct(
        private readonly CallbackStore $callbacks,
        private readonly ApplyImportBatch $applier,
    ) {}

    public function pendingBatches(): BotReply
    {
        $batches = ImportBatch::query()
            ->with('supplier:id,name')
            ->withCount(['items as pending_items_count' => fn ($query) => $query->where('status', ImportItemStatus::Pending)])
            ->where('status', ImportBatchStatus::Pending)
            ->latest('id')
            ->limit(10)
            ->get();

        if ($batches->isEmpty()) {
            return BotReply::text('No import batches are waiting for review.');
        }

        return new BotReply('Import batches waiting for review:', array_values($batches->map(fn (ImportBatch $batch): array => [
            $this->callbacks->button(
                '#'.$batch->id.' '.Str::limit($batch->supplier->name, 30).' · '.$batch->getAttribute('pending_items_count').' items',
                'batch.show',
                ['id' => $batch->id],
            ),
        ])->all()));
    }

    public function show(int $id): BotReply
    {
        $batch = ImportBatch::query()->with(['supplier:id,name', 'items'])->find($id);

        if ($batch === null) {
            return BotReply::text('That batch no longer exists.');
        }

        $pending = $batch->items->filter(fn (ImportBatchItem $item): bool => $item->isPending());
        $byKind = $pending->countBy(fn (ImportBatchItem $item): string => $item->kind->value);
        $undecided = $pending->filter(fn (ImportBatchItem $item): bool => $item->decision === null)->count();

        $lines = [
            '<b>Import batch #'.$batch->id.'</b> · '.e($batch->supplier->name).' · '.e($batch->source->label()),
            'Status: '.e($batch->status->label()),
            '',
            'New: '.($byKind[ImportItemKind::New->value] ?? 0),
            'Changed: '.($byKind[ImportItemKind::Changed->value] ?? 0),
            'Disappeared: '.($byKind[ImportItemKind::Missing->value] ?? 0),
        ];

        foreach ($pending->take(15) as $item) {
            $lines[] = '• '.e($item->kind->label()).': '.e(Str::limit((string) $item->payload['name'], 60)).' · '.rtrim(rtrim((string) $item->payload['cost_credits'], '0'), '.').' credits';
        }

        if ($undecided > 0) {
            $lines[] = '';
            $lines[] = "{$undecided} new item(s) need a decision in the admin panel before they can be applied.";
        }

        $keyboard = [];

        if ($batch->isPending()) {
            $keyboard[] = [
                $this->callbacks->button('Approve decided items', 'batch.approve', ['id' => $batch->id], 'Apply every decided item in batch #'.$batch->id.'?'),
                $this->callbacks->button('Reject', 'batch.reject', ['id' => $batch->id], 'Reject batch #'.$batch->id.' without changing the catalog?'),
            ];
        }

        $keyboard[] = [['text' => 'Open in admin', 'url' => route('admin.imports.show', $batch)]];

        return new BotReply(implode("\n", $lines), $keyboard);
    }

    public function approve(int $id, User $admin): BotReply
    {
        $batch = ImportBatch::query()->find($id);

        if ($batch === null || ! $batch->isPending()) {
            return BotReply::text('That batch is no longer waiting for review.');
        }

        $counts = $this->applier->apply($batch, $admin);

        $summary = "Batch #{$batch->id}: {$counts['applied']} applied, {$counts['skipped']} skipped";
        $summary .= $counts['failed'] > 0 ? ", {$counts['failed']} failed (see the admin panel)" : '';
        $summary .= $counts['undecided'] > 0 ? ", {$counts['undecided']} still need a decision" : '';

        return new BotReply(e($summary).'.', [[['text' => 'Open in admin', 'url' => route('admin.imports.show', $batch)]]]);
    }

    public function reject(int $id, User $admin): BotReply
    {
        $batch = ImportBatch::query()->find($id);

        if ($batch === null || ! $batch->isPending()) {
            return BotReply::text('That batch is no longer waiting for review.');
        }

        $this->applier->reject($batch, $admin);

        return BotReply::text("Batch #{$batch->id} rejected. Nothing in the catalog changed.");
    }
}
