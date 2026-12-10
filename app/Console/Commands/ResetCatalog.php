<?php

namespace App\Console\Commands;

use App\Enums\BackupType;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Backups\BackupManager;
use App\Services\CatalogImport\CatalogEnricher;
use App\Services\CatalogImport\CatalogReset;
use App\Services\CatalogImport\SupplierBatchExporter;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

/**
 * Empties the catalog and starts rebuilding it from the supplier bots.
 *
 * It backs up the database first and stops if that fails. After the wipe
 * (see CatalogReset) it queues a full export of every scannable supplier;
 * the scheduler then runs them one at a time, each export is enriched by AI
 * on its own and lands in a review batch with decisions filled in. New
 * products stay hidden until an admin approves and publishes them.
 *
 * Run it once, by hand, on the server or locally: it asks for confirmation
 * unless --force is given.
 */
#[Signature('catalog:reset
    {--force : Do not ask for confirmation}
    {--without-backup : Skip the database backup (local development only)}
    {--admin= : Id of the admin user the exports are queued for}')]
#[Description('Delete every product, variant and category, then rebuild the catalog from the supplier bots for review.')]
class ResetCatalog extends Command
{
    public function handle(CatalogReset $reset, BackupManager $backups, SupplierBatchExporter $exporter, CatalogEnricher $enricher): int
    {
        @set_time_limit(0);

        $admin = $this->admin();

        if ($admin === null) {
            $this->components->error('No admin user found. Pass --admin=<user id>.');

            return self::FAILURE;
        }

        $preview = $reset->preview();
        $this->components->twoColumnDetail('Products to delete', (string) $preview['products']);
        $this->components->twoColumnDetail('Variants to delete', (string) $preview['variants']);
        $this->components->twoColumnDetail('Categories to delete', (string) $preview['categories']);
        $this->components->twoColumnDetail('Ordered products kept, hidden', "{$preview['kept_products']} ({$preview['kept_variants']} variants)");
        $this->components->twoColumnDetail('Supplier offers to unlink', (string) $preview['linked_offers']);
        $this->components->twoColumnDetail('Pending batches to reject', (string) $preview['pending_batches']);

        if (! $this->option('force') && ! $this->confirm('Delete the catalog above? It cannot be undone except from the backup.')) {
            $this->components->info('Nothing changed.');

            return self::SUCCESS;
        }

        if (! $this->option('without-backup')) {
            try {
                $backup = $backups->backUpNow(BackupType::Database);
                $this->components->info('Database backed up: '.$backup->path());
            } catch (Throwable $exception) {
                report($exception);
                $this->components->error('The backup failed, so nothing was deleted: '.$exception->getMessage());

                return self::FAILURE;
            }
        }

        $reset->reset();
        $this->components->info('Catalog emptied.');

        if ($enricher->blockedReason() !== null) {
            $this->components->warn('AI enrichment is not set up, so exports will wait for the manual steps: '.$enricher->blockedReason());
        }

        $queued = 0;

        foreach (Supplier::query()->where('scan_enabled', true)->orderBy('id')->get() as $supplier) {
            $reason = $exporter->request($supplier, $admin, isFullCatalog: true);

            if ($reason === null) {
                $queued++;
                $this->components->twoColumnDetail($supplier->name, 'export queued');
            } else {
                $this->components->twoColumnDetail($supplier->name, $reason);
            }
        }

        $this->components->info("{$queued} exports queued. The scheduler runs one every few minutes; each is enriched by AI and lands in Admin → Imports for review.");

        return self::SUCCESS;
    }

    private function admin(): ?User
    {
        $id = $this->option('admin') ?? config('telegram.admin.website_user_id');

        return $id !== null
            ? User::query()->where('is_admin', true)->whereKey((int) $id)->first()
            : User::query()->where('is_admin', true)->orderBy('id')->first();
    }
}
