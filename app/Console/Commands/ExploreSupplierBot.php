<?php

namespace App\Console\Commands;

use App\Models\Supplier;
use App\Services\Telegram\Scanner\ScannerProcess;
use App\Services\Telegram\Scanner\ScannerSessionStore;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Prints the raw messages a supplier's bot shows, as JSON, for writing or
 * fixing its scan recipe. Run it locally with the scanner account logged in.
 *
 * Without --recipe it follows the supplier's saved recipe; with it, a recipe
 * file being drafted. Only the navigation (steps, pages, items) is used here;
 * `extract` is tried afterwards with `suppliers:scan --dry-run`.
 */
#[Signature('suppliers:explore {supplier : Supplier id} {--recipe= : Path to a draft recipe JSON file} {--output= : Write the messages to this file instead of printing them}')]
#[Description('Dump a supplier bot\'s raw messages to help write its scan recipe.')]
class ExploreSupplierBot extends Command
{
    public function handle(ScannerProcess $process, ScannerSessionStore $sessions): int
    {
        $supplier = Supplier::query()->find($this->argument('supplier'));

        if ($supplier === null || $supplier->telegram_bot_username === null) {
            $this->components->error('That supplier has no bot username.');

            return self::FAILURE;
        }

        if (($reason = $sessions->foreignSessionReason()) !== null) {
            $this->components->error($reason);

            return self::FAILURE;
        }

        $recipe = $supplier->scan_recipe ?? [];

        if (filled($this->option('recipe'))) {
            $recipe = json_decode((string) @file_get_contents((string) $this->option('recipe')), true);

            if (! is_array($recipe)) {
                $this->components->error('The recipe file is not JSON.');

                return self::FAILURE;
            }
        }

        $run = $process->run([
            'mode' => 'collect',
            'session' => $sessions->session(),
            'bot_username' => $supplier->telegram_bot_username,
            'recipe' => $recipe,
            'limits' => [
                'min_delay_ms' => (int) config('telegram.scanner.min_delay_ms'),
                'max_delay_ms' => (int) config('telegram.scanner.max_delay_ms'),
                'max_messages' => (int) config('telegram.scanner.max_messages'),
                'reply_wait_ms' => (int) config('telegram.scanner.reply_wait_ms'),
            ],
            // Product pages are what a recipe's `details` is written against.
            'with_details' => true,
        ], (int) config('telegram.scanner.details_timeout_seconds'));

        if (! $run['ok']) {
            $this->components->error("{$run['error_code']}: {$run['error']}");

            return self::FAILURE;
        }

        $json = (string) json_encode($run['result']['messages'] ?? [], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        if (filled($this->option('output'))) {
            file_put_contents((string) $this->option('output'), $json."\n");
            $this->components->info(count($run['result']['messages'] ?? []).' messages written to '.$this->option('output').'.');
        } else {
            $this->line($json);
        }

        return self::SUCCESS;
    }
}
