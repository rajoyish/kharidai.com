<?php

namespace App\Http\Controllers\Admin;

use App\Enums\BackupRunStatus;
use App\Enums\BackupType;
use App\Events\BackupArchiveDeleted;
use App\Events\BackupArchiveDownloaded;
use App\Http\Controllers\Concerns\FlashesToasts;
use App\Http\Controllers\Controller;
use App\Models\BackupRun;
use App\Services\Backups\BackupImporter;
use App\Services\Backups\BackupManager;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Spatie\Backup\BackupDestination\Backup;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

use function Illuminate\Support\defer;

/**
 * Admin → Backups: health, the archives on the backups disk, and the recent
 * runs. Backups are queued here and made in the background (see
 * BackupManager); download, delete and cleanup act on the disk directly.
 */
class BackupController extends Controller
{
    use FlashesToasts;

    /** How many past runs each page of the list shows. */
    private const RUNS_PER_PAGE = 10;

    public function index(BackupManager $backups, BackupImporter $importer): Response
    {
        // The page polls while a backup is in flight, so a dead one clears here.
        $backups->failAbandonedRuns();

        $expectedSeconds = $this->lastDurations();

        $runs = BackupRun::query()
            ->with('requester:id,name')
            ->latest('id')
            ->paginate(self::RUNS_PER_PAGE)
            ->through(fn (BackupRun $run): array => $this->runSummary($run, $expectedSeconds));

        // Looked up apart from the list, so its progress shows on every page.
        $activeRun = BackupRun::query()
            ->with('requester:id,name')
            ->whereIn('status', [BackupRunStatus::Pending, BackupRunStatus::Running])
            ->latest('id')
            ->first();

        /*
         * The disk is read on every visit. If it cannot be read, the page
         * still renders with the runs and says what went wrong, rather than
         * taking the admin panel down with it.
         */
        try {
            $health = $backups->health();
            $archives = $backups->backups();
            $diskError = null;
        } catch (Throwable $exception) {
            report($exception);
            [$health, $archives] = [[], []];
            $diskError = 'The backups disk could not be read. See the application log.';
        }

        return Inertia::render('Admin/Backups/Index', [
            'health' => $health,
            'backups' => $archives,
            'diskError' => $diskError,
            'runs' => $runs,
            'activeRun' => $activeRun === null ? null : $this->runSummary($activeRun, $expectedSeconds),
            // Only a local development install offers the import at all.
            'import' => $importer->isOffered() ? [
                'blocked_reason' => $importer->blockedReason(),
                'target' => $importer->targetDescription(),
                'uploads' => $diskError === null ? $importer->uploads() : [],
                'chunk_bytes' => BackupImporter::chunkBytes(),
                'uploads_folder' => 'storage/app/backups/'.BackupImporter::UPLOADS_FOLDER,
            ] : null,
            'settings' => [
                'is_encrypted' => filled(config('backup.backup.password')),
                'keep_all_days' => (int) config('backup.cleanup.default_strategy.keep_all_backups_for_days'),
                'keep_daily_days' => (int) config('backup.cleanup.default_strategy.keep_daily_backups_for_days'),
                'keep_weekly_weeks' => (int) config('backup.cleanup.default_strategy.keep_weekly_backups_for_weeks'),
                'keep_monthly_months' => (int) config('backup.cleanup.default_strategy.keep_monthly_backups_for_months'),
                'max_storage_mb' => (int) config('backup.cleanup.default_strategy.delete_oldest_backups_when_using_more_megabytes_than'),
            ],
        ]);
    }

    /**
     * One run as the page shows it.
     *
     * @param  array<string, int>  $expectedSeconds
     * @return array<string, mixed>
     */
    private function runSummary(BackupRun $run, array $expectedSeconds): array
    {
        return [
            'id' => $run->id,
            'type' => $run->type->value,
            'type_label' => $run->type->label(),
            'status' => $run->status->value,
            'status_label' => $run->status->label(),
            'is_in_flight' => $run->status->isInFlight(),
            'stage_label' => $run->status === BackupRunStatus::Running ? $run->stage?->label() : null,
            'stage_percent' => $run->status === BackupRunStatus::Running ? $run->stage?->percent() : null,
            'starts_at' => $run->created_at === null ? null : BackupManager::startsAt($run->created_at)->toIso8601String(),
            'expected_seconds' => $expectedSeconds[$run->type->value] ?? null,
            'requester_name' => $run->isScheduled() ? null : ($run->requester->name ?? 'Deleted user'),
            'file_name' => $run->file_name,
            'size_bytes' => $run->size_bytes,
            'error' => $run->error,
            'requested_at' => $run->created_at?->toIso8601String(),
            'started_at' => $run->started_at?->toIso8601String(),
            'finished_at' => $run->finished_at?->toIso8601String(),
        ];
    }

    public function store(Request $request, BackupManager $backups): RedirectResponse
    {
        $validated = $request->validate([
            'type' => ['required', Rule::enum(BackupType::class)],
        ]);

        $type = BackupType::from($validated['type']);
        $reason = $backups->request($type, $request->user());

        $reason === null
            ? $this->toast('success', "{$type->label()} backup queued. It starts within a minute; this page updates when it is done.")
            : $this->toast('error', $reason);

        return redirect()->back();
    }

    public function download(Request $request, BackupType $type, string $fileName, BackupManager $backups): StreamedResponse
    {
        $backup = $this->findOrFail($backups, $type, $fileName);
        $admin = $request->user();
        $sizeBytes = (int) $backup->sizeInBytes();

        // After the response, so a slow Telegram never holds up the download.
        defer(fn () => BackupArchiveDownloaded::dispatch($type, $fileName, $sizeBytes, $admin));

        return $backups->download($type, $backup);
    }

    public function destroy(Request $request, BackupType $type, string $fileName, BackupManager $backups): RedirectResponse
    {
        $backup = $this->findOrFail($backups, $type, $fileName);

        if (! $backups->delete($backup)) {
            $this->toast('error', 'The backup could not be deleted. See the application log.');

            return redirect()->back();
        }

        Log::info('Backup deleted from the admin panel.', ['path' => $backup->path(), 'user_id' => $request->user()?->id]);
        $admin = $request->user();
        defer(fn () => BackupArchiveDeleted::dispatch($type, $fileName, $admin));
        $this->toast('success', "Deleted the {$type->label()} backup {$fileName}.");

        return redirect()->back();
    }

    public function clean(BackupManager $backups): RedirectResponse
    {
        try {
            $backups->clean();
            $this->toast('success', 'Old backups cleaned up by the retention policy.');
        } catch (Throwable $exception) {
            report($exception);
            $this->toast('error', 'Cleanup failed: '.mb_strimwidth($exception->getMessage(), 0, 300, '…'));
        }

        return redirect()->back();
    }

    /**
     * How long the last successful backup of each kind took, the estimate a
     * running one's progress is shown against.
     *
     * @return array<string, int>
     */
    private function lastDurations(): array
    {
        $durations = [];

        foreach (BackupType::cases() as $type) {
            $last = BackupRun::query()
                ->where('type', $type)
                ->where('status', BackupRunStatus::Succeeded)
                ->whereNotNull('started_at')
                ->whereNotNull('finished_at')
                ->latest('id')
                ->first();

            if ($last !== null) {
                $durations[$type->value] = max(1, (int) $last->started_at->diffInSeconds($last->finished_at, true));
            }
        }

        return $durations;
    }

    private function findOrFail(BackupManager $backups, BackupType $type, string $fileName): Backup
    {
        $backup = $backups->find($type, $fileName);

        abort_if($backup === null, 404);

        return $backup;
    }
}
