<?php

namespace App\Services\Telegram\AdminBot;

use App\Models\CatalogEnrichment;
use Carbon\CarbonInterface;
use Illuminate\Support\Number;
use Illuminate\Support\Str;
use Throwable;

/**
 * Tells the super admin about AI enrichment in Admin → Imports: each run
 * queued, started, finished (what it wrote, how the upload check went, the
 * model and tokens it used) and every failure.
 *
 * Sent directly rather than queued, like BackupAlerts: the runs happen in the
 * background `suppliers:enrich-batch` process, and the panel defers its one
 * alert until after the response, so no request waits on Telegram. A Telegram
 * outage is reported to the log and never stops or fails an enrichment.
 *
 * Nothing sent here may carry a credential: every message passes redact(),
 * which removes the AI provider's key wherever an error might echo it.
 */
class EnrichmentAlerts
{
    /** Upload check errors named in a finished alert before the rest are counted. */
    private const NAMED_ERRORS = 3;

    /** Telegram refuses messages over 4096 characters. */
    private const MAX_MESSAGE_LENGTH = 3800;

    public function __construct(private readonly AdminNotifier $notifier) {}

    public function queued(CatalogEnrichment $run): void
    {
        $this->send(implode("\n", [
            '🕒 <b>AI enrichment queued</b>',
            '🏪 '.e($run->supplier->name).' · '.$this->items($run->items_total),
            '👤 '.e($run->requester->name ?? $run->trigger->label()),
            '🕒 '.$this->time($run->requested_at),
        ]));
    }

    public function started(CatalogEnrichment $run, int $requests): void
    {
        $this->send(implode("\n", [
            '🤖 <b>AI enrichment started</b>',
            '🏪 '.e($run->supplier->name).' · '.$this->items($run->items_total).' in '.$requests.' '.Str::plural('request', $requests),
            '🔁 '.e($run->trigger->label()),
            '🧠 '.e((string) $run->model),
        ]));
    }

    /**
     * @param  array{cache_read_tokens: int, repaired: int, batch_id: int|null, prefilled: int, batch_error: string|null}  $stats
     */
    public function finished(CatalogEnrichment $run, array $stats): void
    {
        $items = collect($run->resultItems());
        $plan = collect($run->review_plan ?? [])->countBy('decision');
        $passed = $run->passedCheck();

        $lines = [
            ($passed ? '✅' : '🟠').' <b>AI enrichment ready</b> · '.($passed ? 'passes the upload check' : 'needs fixes before upload'),
            '🏪 '.e($run->supplier->name).' · '.$this->items($items->count()),
            '🧭 '.$this->plan($plan->all()),
            '✍️ '.$items->filter(fn (array $item): bool => filled($item['variant']['hidden_description'] ?? null))->count().' members-only terms · '
                .$items->filter(fn (array $item): bool => ($item['guide'] ?? null) !== null)->count().' guides',
        ];

        $categories = $run->declaredCategoryNames();

        if ($categories !== []) {
            $lines[] = '🏷️ New categories: '.e(implode(', ', $categories));
        }

        if ($stats['repaired'] > 0) {
            $lines[] = '🔧 Rewrote '.$this->items($stats['repaired']).' the upload check refused';
        }

        $lines[] = '🧠 '.e((string) $run->model).' · '.$run->requests_count.' '.Str::plural('request', $run->requests_count)
            .' · '.Number::format($run->input_tokens).' in / '.Number::format($run->output_tokens).' out tokens'
            .($stats['cache_read_tokens'] > 0 ? ' ('.Number::format($stats['cache_read_tokens']).' cached)' : '')
            .($run->last_run_seconds !== null ? ' · '.$this->duration($run->last_run_seconds) : '');

        if ($stats['batch_id'] !== null || $stats['prefilled'] > 0) {
            $lines[] = '📥 '.($stats['batch_id'] !== null ? 'Batch #'.$stats['batch_id'].' waits for review · ' : 'Waiting batches updated · ')
                .$this->items($stats['prefilled']).' with a decision filled in';
        }

        if ($stats['batch_error'] !== null) {
            $lines[] = '⚠️ No review batch: '.e(Str::limit($this->redact($stats['batch_error']), 300));
        }

        foreach (array_slice($run->check['errors'] ?? [], 0, self::NAMED_ERRORS) as $group) {
            $lines[] = '⚠️ '.($group['item'] === null ? 'File' : 'Item '.$group['item']).': '.e(Str::limit(implode(' ', $group['messages']), 200));
        }

        $more = count($run->check['errors'] ?? []) - self::NAMED_ERRORS;

        if ($more > 0) {
            $lines[] = '⚠️ and '.$more.' more';
        }

        $this->send(implode("\n", $lines));
    }

    public function failed(CatalogEnrichment $run, string $error): void
    {
        $this->send(implode("\n", [
            '🔴 <b>AI enrichment failed</b>',
            '🏪 '.e($run->supplier->name).' · '.$this->items($run->items_done).' of '.$run->items_total.' written',
            '❗ '.e(Str::limit($this->redact($error), 600)),
            '🧠 '.e((string) $run->model).' · '.$run->requests_count.' '.Str::plural('request', $run->requests_count),
            '🛟 The manual steps still work: download the export and enrich it locally.',
        ]));
    }

    /**
     * Remove the AI provider's key, and anything shaped like an API key, from
     * text bound for the admin, the panel or the log.
     */
    public function redact(string $text): string
    {
        $key = (string) config('ai.providers.'.config('enrichment.provider').'.key');

        if ($key !== '') {
            $text = str_replace($key, '[redacted]', $text);
        }

        return (string) preg_replace('/\b(sk-[A-Za-z0-9_-]{8,}|(?:x-api-key|authorization)\s*[:=]\s*\S+)/i', '[redacted]', $text);
    }

    private function send(string $html): void
    {
        $reply = new BotReply(Str::limit($html, self::MAX_MESSAGE_LENGTH), [[
            Keyboard::link('📥 Open imports', route('admin.imports.index')),
        ]]);

        try {
            $this->notifier->send($reply);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * @param  array<string, int>  $counts
     */
    private function plan(array $counts): string
    {
        $labels = [
            'link' => 'link',
            'new_variant' => 'new variant',
            'new_product' => 'new product',
            'linked' => 'already linked',
            'sold_out' => 'sold out',
            'ignored' => 'ignored',
        ];

        $parts = [];

        foreach ($labels as $decision => $label) {
            if (($counts[$decision] ?? 0) > 0) {
                $parts[] = $counts[$decision].' '.$label;
            }
        }

        return $parts === [] ? 'No items' : implode(' · ', $parts);
    }

    private function items(int $count): string
    {
        return $count.' '.Str::plural('item', $count);
    }

    private function time(?CarbonInterface $time): string
    {
        return ($time ?? now())->copy()->setTimezone((string) config('telegram.alerts.time_zone'))->format(config('app.shop_time_format'));
    }

    private function duration(int $seconds): string
    {
        return $seconds < 60 ? "{$seconds}s" : intdiv($seconds, 60).'m '.($seconds % 60).'s';
    }
}
