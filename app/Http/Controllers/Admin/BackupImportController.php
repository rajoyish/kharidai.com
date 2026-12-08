<?php

namespace App\Http\Controllers\Admin;

use App\Enums\BackupType;
use App\Exceptions\BackupImportFailed;
use App\Http\Controllers\Concerns\FlashesToasts;
use App\Http\Controllers\Controller;
use App\Services\Backups\BackupImporter;
use App\Services\Backups\BackupManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Admin → Backups → Import into local: load a backup, usually one downloaded
 * from production, into the local database. Local development only: on any
 * other install every action here answers 404 (see BackupImporter).
 */
class BackupImportController extends Controller
{
    use FlashesToasts;

    /** At the smallest piece size this still allows an archive of several GB. */
    private const MAX_CHUNKS = 100000;

    public function __construct(private readonly BackupImporter $importer) {}

    /**
     * Take one piece of an archive. The browser sends an archive in pieces
     * under PHP's upload limit (BackupImporter::chunkBytes), one at a time.
     */
    public function upload(Request $request): JsonResponse
    {
        $this->ensureOffered();

        $validated = $request->validate([
            'upload_id' => ['required', 'uuid'],
            'total' => ['required', 'integer', 'min:1', 'max:'.self::MAX_CHUNKS],
            'index' => ['required', 'integer', 'min:0', 'lt:total'],
            'name' => ['required', 'string', 'max:255', 'regex:/\.zip$/i'],
            'chunk' => ['required', 'file'],
        ], [
            'name.regex' => 'Choose a .zip backup archive.',
            'chunk.uploaded' => 'A piece of the upload was larger than PHP allows. Reload the page and upload again.',
        ]);

        try {
            $name = $this->importer->appendChunk(
                $validated['upload_id'],
                (int) $validated['index'],
                (int) $validated['total'],
                $validated['name'],
                $request->file('chunk'),
            );
        } catch (BackupImportFailed $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        return response()->json(['file_name' => $name]);
    }

    public function import(Request $request, string $source, string $fileName, BackupManager $backups): RedirectResponse
    {
        $this->ensureOffered();

        $validated = $request->validate([
            'password' => ['nullable', 'string', 'max:255'],
            'restore_files' => ['required', 'boolean'],
            'trust_key' => ['required', 'boolean'],
        ]);

        $path = $source === 'uploaded'
            ? $this->importer->uploadPath($fileName)
            : (($backup = $backups->find(BackupType::from($source), $fileName)) === null ? null : $backups->absolutePath($backup));

        abort_if($path === null, 404);

        try {
            $result = $this->importer->import($path, $validated['password'] ?? null, $request->boolean('restore_files'), $request->boolean('trust_key'));
        } catch (BackupImportFailed $exception) {
            $this->toast('error', $exception->getMessage(), shouldPersist: true);

            return redirect()->back();
        } catch (Throwable $exception) {
            report($exception);
            $this->toast('error', 'The import failed unexpectedly. See the application log.');

            return redirect()->back();
        }

        Log::info('Backup imported into the local database.', ['file' => $fileName, 'source' => $source]);

        /*
         * The sessions and users tables are now the archive's, so this
         * session's user id may name somebody else. Start a fresh session and
         * sign in again.
         */
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        $this->toast('success', $this->summary($fileName, $result), shouldPersist: true);

        return redirect()->route('login');
    }

    public function destroyUpload(string $fileName): RedirectResponse
    {
        $this->ensureOffered();

        abort_unless($this->importer->deleteUpload($fileName), 404);
        $this->toast('success', "Deleted {$fileName}.");

        return redirect()->back();
    }

    private function ensureOffered(): void
    {
        abort_unless($this->importer->isOffered(), 404);
    }

    /**
     * @param  array{safety_backup: string, files_restored: int, key: 'same'|'added'|'differs'|'unknown'}  $result
     */
    private function summary(string $fileName, array $result): string
    {
        $lines = [
            "Imported {$fileName}. The accounts are the archive's now, so sign in again.",
            "Your previous local data was backed up as {$result['safety_backup']} (Database only).",
        ];

        if ($result['files_restored'] > 0) {
            $lines[] = "Restored {$result['files_restored']} uploaded files.";
        }

        $lines[] = match ($result['key']) {
            'added' => "The archive's APP_KEY was added to APP_PREVIOUS_KEYS in .env, so its encrypted fields can be read. Restart the dev server if it caches config.",
            'differs' => 'The archive was encrypted with a different APP_KEY, so its encrypted fields (supplier bot details, credentials) cannot be read here.',
            'unknown' => 'The archive has no .env, so its encrypted fields can only be read if APP_PREVIOUS_KEYS holds its APP_KEY.',
            'same' => '',
        };

        return trim(implode(' ', array_filter($lines)));
    }
}
