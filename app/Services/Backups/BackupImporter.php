<?php

namespace App\Services\Backups;

use App\Enums\BackupRunStatus;
use App\Enums\BackupType;
use App\Exceptions\BackupImportFailed;
use App\Models\BackupRun;
use Illuminate\Database\ConfigurationUrlParser;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;
use ValueError;
use ZipArchive;

/**
 * Loads a backup, usually one downloaded from production, into the local
 * database, so a bug can be reproduced against real data.
 *
 * Local development only. It refuses to run unless APP_ENV is `local` and the
 * database is on this machine, so a production server, or a laptop whose
 * .env points at the production database, can never be wiped by it. In
 * production a backup is restored by hand.
 *
 * An import:
 *  1. reads the archive (and its password, for an encrypted one) before
 *     anything is touched, so a wrong file or password changes nothing;
 *  2. backs up the current local database to Admin → Backups;
 *  3. drops every local table, loads the dump with the `mysql` client and
 *     runs the migrations, so the schema matches the local code; if loading
 *     fails, the local backup from step 2 is loaded back; backups the
 *     archive caught queued or running are marked failed;
 *  4. optionally copies the archive's uploads into storage/app (never the
 *     production Telegram scanner session, never .env);
 *  5. optionally lets this app read the production encrypted columns, by
 *     adding the archive's APP_KEY to APP_PREVIOUS_KEYS in the local .env.
 */
class BackupImporter
{
    /** Folder on the backups disk for archives uploaded to be imported. */
    public const UPLOADS_FOLDER = 'imports';

    /** Names an uploaded archive may have. */
    public const UPLOAD_NAME_PATTERN = '[A-Za-z0-9][A-Za-z0-9._-]*\.zip';

    /**
     * Where an archive is put together while its pieces arrive. It sits below
     * the uploads folder, whose listing does not look into subfolders.
     */
    private const PARTIAL_FOLDER = self::UPLOADS_FOLDER.'/.partial';

    /** A piece is never smaller than this, nor larger than the next. */
    private const MIN_CHUNK_BYTES = 64 * 1024;

    private const MAX_CHUNK_BYTES = 8 * 1024 * 1024;

    /** Room left under PHP's limit for the other form fields. */
    private const CHUNK_MARGIN_BYTES = 64 * 1024;

    /** An upload left unfinished this long is thrown away. */
    private const ABANDONED_AFTER_HOURS = 24;

    /** Archive folders copied back into storage/ when files are restored. */
    private const RESTORABLE_PREFIXES = ['storage/app/public/', 'storage/app/private/'];

    /**
     * Never restored: the production scanner's Telegram session (using it
     * from a second machine can get the account flagged) and backups kept
     * inside storage.
     */
    private const NEVER_RESTORED_PREFIXES = ['storage/app/private/telegram/', 'storage/app/backups/', 'storage/app/backup-temp/'];

    public function __construct(
        private readonly BackupManager $backups,
    ) {}

    /**
     * Whether this is a local development install, where the import exists
     * at all. Elsewhere the feature is hidden and its routes answer 404.
     */
    public function isOffered(): bool
    {
        return app()->environment('local');
    }

    /**
     * Why an import cannot run here, or null when it can.
     */
    public function blockedReason(): ?string
    {
        if (! $this->isOffered()) {
            return 'Importing a backup is only available in local development.';
        }

        $config = $this->connectionConfig();
        $driver = (string) ($config['driver'] ?? '');

        if (! in_array($driver, ['mysql', 'mariadb'], true)) {
            return "Importing needs a MySQL or MariaDB database; this app is using {$driver}.";
        }

        if (! self::isLocalDatabaseHost($config)) {
            return 'The database host ('.($config['host'] ?? 'unknown').') is not this machine, so it will not be wiped. Point DB_HOST at your local database.';
        }

        return null;
    }

    /**
     * Whether a connection's database runs on this machine: a socket, a
     * loopback address, or a `.test`/`.localhost` name.
     *
     * @param  array<string, mixed>  $config
     */
    public static function isLocalDatabaseHost(array $config): bool
    {
        if (filled($config['unix_socket'] ?? null)) {
            return true;
        }

        $host = strtolower(trim((string) (is_array($config['host'] ?? null) ? ($config['host'][0] ?? '') : ($config['host'] ?? ''))));

        return in_array($host, ['127.0.0.1', 'localhost', '::1', '[::1]'], true)
            || str_ends_with($host, '.test')
            || str_ends_with($host, '.localhost');
    }

    /**
     * The database an import replaces, for the warning shown before it runs.
     */
    public function targetDescription(): string
    {
        $config = $this->connectionConfig();

        return ($config['database'] ?? '?').' on '.($config['host'] ?? 'localhost');
    }

    /**
     * Archives uploaded for import, newest first.
     *
     * @return list<array{file_name: string, size_bytes: int, uploaded_at: string}>
     */
    public function uploads(): array
    {
        $disk = Storage::disk($this->backups->diskName());
        $uploads = [];

        foreach ($disk->files(self::UPLOADS_FOLDER) as $path) {
            $name = basename($path);

            if (preg_match('/^'.self::UPLOAD_NAME_PATTERN.'$/', $name) !== 1) {
                continue;
            }

            $uploads[] = [
                'file_name' => $name,
                'size_bytes' => (int) $disk->size($path),
                'uploaded_at' => date(DATE_ATOM, (int) $disk->lastModified($path)),
            ];
        }

        usort($uploads, fn (array $a, array $b): int => strcmp($b['uploaded_at'], $a['uploaded_at']));

        return $uploads;
    }

    /**
     * The size of each piece the browser sends: under PHP's upload and post
     * limits with room for the form fields, so an archive of any size gets
     * through however low those limits are.
     */
    public static function chunkBytes(): int
    {
        $limit = (int) min(UploadedFile::getMaxFilesize(), PHP_INT_MAX);

        return max(self::MIN_CHUNK_BYTES, min(self::MAX_CHUNK_BYTES, $limit - self::CHUNK_MARGIN_BYTES));
    }

    /**
     * Add one piece of an archive being uploaded in order. The first piece
     * starts the file, and the last checks it is a zip and files it under a
     * safe name, never overwriting another.
     *
     * @return string|null The name it was stored as, once the last piece is in.
     *
     * @throws BackupImportFailed When a piece arrives out of order or the file is not a zip.
     */
    public function appendChunk(string $uploadId, int $index, int $total, string $clientName, UploadedFile $chunk): ?string
    {
        $disk = Storage::disk($this->backups->diskName());
        $part = self::PARTIAL_FOLDER.'/'.$uploadId.'.part';
        $next = self::PARTIAL_FOLDER.'/'.$uploadId.'.next';

        if ($index === 0) {
            $this->forgetAbandonedUploads();
            $disk->put($part, '');
        } elseif (! $disk->exists($next) || (int) $disk->get($next) !== $index) {
            throw new BackupImportFailed('The upload lost its place. Choose the file and upload it again.');
        }

        $source = fopen((string) $chunk->getRealPath(), 'rb');
        $target = fopen($disk->path($part), 'ab');

        if ($source === false || $target === false) {
            throw new BackupImportFailed('The upload could not be written to storage/app/backups.');
        }

        try {
            stream_copy_to_stream($source, $target);
        } finally {
            fclose($source);
            fclose($target);
        }

        if ($index < $total - 1) {
            $disk->put($next, (string) ($index + 1));

            return null;
        }

        $disk->delete($next);

        if (! $this->startsLikeZip($disk->path($part))) {
            $disk->delete($part);

            throw new BackupImportFailed('This file is not a zip archive.');
        }

        $name = $this->freeUploadName($clientName);
        $disk->move($part, self::UPLOADS_FOLDER.'/'.$name);

        return $name;
    }

    /**
     * A free name in the uploads folder made from the name the file had.
     */
    private function freeUploadName(string $clientName): string
    {
        $base = Str::slug(pathinfo($clientName, PATHINFO_FILENAME)) ?: 'backup';
        $name = $base.'.zip';

        if (Storage::disk($this->backups->diskName())->exists(self::UPLOADS_FOLDER.'/'.$name)) {
            $name = $base.'-'.now()->format('YmdHis').'.zip';
        }

        return $name;
    }

    private function startsLikeZip(string $path): bool
    {
        $handle = fopen($path, 'rb');

        if ($handle === false) {
            return false;
        }

        $signature = fread($handle, 4);
        fclose($handle);

        return $signature === "PK\x03\x04";
    }

    /**
     * Drop the pieces of uploads that never finished, such as a closed tab.
     */
    private function forgetAbandonedUploads(): void
    {
        $disk = Storage::disk($this->backups->diskName());
        $cutoff = now()->subHours(self::ABANDONED_AFTER_HOURS)->getTimestamp();

        foreach ($disk->files(self::PARTIAL_FOLDER) as $path) {
            if ($disk->lastModified($path) < $cutoff) {
                $disk->delete($path);
            }
        }
    }

    /**
     * The absolute path of an uploaded archive, found in the folder listing
     * so no request value is used as a path.
     */
    public function uploadPath(string $fileName): ?string
    {
        foreach ($this->uploads() as $upload) {
            if ($upload['file_name'] === $fileName) {
                return Storage::disk($this->backups->diskName())->path(self::UPLOADS_FOLDER.'/'.$fileName);
            }
        }

        return null;
    }

    public function deleteUpload(string $fileName): bool
    {
        return $this->uploadPath($fileName) !== null
            && Storage::disk($this->backups->diskName())->delete(self::UPLOADS_FOLDER.'/'.$fileName);
    }

    /**
     * Open an archive and find its database dump, without changing anything.
     *
     * @return string The dump's entry name in the archive.
     *
     * @throws BackupImportFailed When the file is not a readable backup.
     */
    public function inspect(ZipArchive $zip, string $path, ?string $password): string
    {
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new BackupImportFailed('This file is not a zip archive.');
        }

        if (filled($password)) {
            $zip->setPassword((string) $password);
        }

        $dumps = [];

        for ($index = 0; $index < $zip->numFiles; $index++) {
            $name = (string) $zip->getNameIndex($index);

            if (str_starts_with($name, 'db-dumps/') && str_ends_with($name, '.sql')) {
                $dumps[] = $name;
            }
        }

        if (count($dumps) !== 1) {
            throw new BackupImportFailed(count($dumps) === 0
                ? 'This archive holds no database dump. Import a full or database-only backup.'
                : 'This archive holds more than one database dump, so it is not clear which to load.');
        }

        $stream = $zip->getStream($dumps[0]);
        $firstBytes = $stream === false ? false : fread($stream, 64);

        if ($stream !== false) {
            fclose($stream);
        }

        if ($firstBytes === false || $firstBytes === '') {
            throw new BackupImportFailed(filled($password)
                ? 'The database dump could not be read. Check the archive password.'
                : 'The database dump could not be read. If the archive is password-protected, enter its password.');
        }

        return $dumps[0];
    }

    /**
     * Replace the local database with the archive's, as described on the
     * class.
     *
     * @return array{safety_backup: string, files_restored: int, key: 'same'|'added'|'differs'|'unknown'}
     *
     * @throws BackupImportFailed
     */
    public function import(string $path, ?string $password, bool $shouldRestoreFiles, bool $shouldTrustArchiveKey): array
    {
        if (($reason = $this->blockedReason()) !== null) {
            throw new BackupImportFailed($reason);
        }

        @set_time_limit(0);
        ignore_user_abort(true);

        $zip = new ZipArchive;
        $workDirectory = storage_path('app/backup-temp/import-'.Str::lower(Str::random(10)));
        File::ensureDirectoryExists($workDirectory, 0700);

        try {
            $dumpEntry = $this->inspect($zip, $path, $password);
            $dumpPath = $workDirectory.'/import.sql';
            $this->extractDump($zip, $dumpEntry, $dumpPath);

            try {
                $safety = $this->backups->backUpNow(BackupType::Database);
            } catch (Throwable $exception) {
                report($exception);

                throw new BackupImportFailed('The local database could not be backed up first, so nothing was changed: '.$exception->getMessage());
            }

            try {
                $this->replaceDatabase($dumpPath);
            } catch (Throwable $exception) {
                report($exception);
                $this->rollBack($safety->path(), $workDirectory);

                throw new BackupImportFailed('The dump could not be loaded, so the local database was put back as it was. '.$exception->getMessage());
            }

            $this->closeArchivedRuns();

            $filesRestored = $shouldRestoreFiles ? $this->restoreFiles($zip, storage_path()) : 0;
            $key = $this->handleArchiveKey($zip, $shouldTrustArchiveKey);
        } finally {
            try {
                $zip->close();
            } catch (ValueError) {
                // It was never opened.
            }

            File::deleteDirectory($workDirectory);
        }

        // Cached menus, settings and counts describe the old data.
        Artisan::call('cache:clear');

        return [
            'safety_backup' => basename($safety->path()),
            'files_restored' => $filesRestored,
            'key' => $key,
        ];
    }

    /**
     * Copy the archive's uploads into a storage folder, overwriting files of
     * the same name and leaving local-only files alone. Entries outside the
     * restorable folders, and any path that tries to climb out of them, are
     * skipped.
     *
     * @return int How many files were written.
     */
    public function restoreFiles(ZipArchive $zip, string $storageRoot): int
    {
        $written = 0;

        for ($index = 0; $index < $zip->numFiles; $index++) {
            $name = (string) $zip->getNameIndex($index);

            if (! $this->isRestorable($name)) {
                continue;
            }

            $target = rtrim($storageRoot, '/').'/'.substr($name, strlen('storage/'));
            File::ensureDirectoryExists(dirname($target));
            $source = $zip->getStream($name);

            if ($source === false) {
                continue;
            }

            $destination = fopen($target, 'wb');

            if ($destination !== false) {
                stream_copy_to_stream($source, $destination);
                fclose($destination);
                $written++;
            }

            fclose($source);
        }

        return $written;
    }

    /**
     * Rewrite one line of a dump so a local MySQL accepts what a production
     * MySQL or MariaDB wrote. Returns null to drop the line.
     *
     * - MariaDB's "sandbox mode" first line is a client command MySQL rejects.
     * - GTID and binary-log statements need privileges a local import does
     *   not have, and describe the production server, not the data.
     * - MariaDB's uca1400 collations do not exist in MySQL; the nearest one is
     *   used. Only schema lines are touched, never INSERT data.
     */
    public static function normalizeDumpLine(string $line, bool $isFirstLine): ?string
    {
        if ($isFirstLine && str_starts_with($line, '/*M!999999')) {
            return null;
        }

        if (preg_match('/^SET @@(GLOBAL\.GTID_PURGED|SESSION\.SQL_LOG_BIN)\b/i', $line) === 1 || preg_match('/^SET @MYSQLDUMP_TEMP_LOG_BIN\b/i', $line) === 1) {
            return null;
        }

        if (! str_starts_with($line, 'INSERT ')) {
            return preg_replace('/\butf8mb4_uca1400_\w+/', 'utf8mb4_unicode_ci', $line) ?? $line;
        }

        return $line;
    }

    private function isRestorable(string $name): bool
    {
        if (str_ends_with($name, '/') || str_contains($name, "\0") || str_contains($name, '\\')) {
            return false;
        }

        if (in_array('..', explode('/', $name), true)) {
            return false;
        }

        foreach (self::NEVER_RESTORED_PREFIXES as $prefix) {
            if (str_starts_with($name, $prefix)) {
                return false;
            }
        }

        foreach (self::RESTORABLE_PREFIXES as $prefix) {
            if (str_starts_with($name, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Write the dump to disk line by line through normalizeDumpLine(). A
     * multi-line GTID statement is dropped up to its closing semicolon.
     */
    private function extractDump(ZipArchive $zip, string $entry, string $target): void
    {
        $source = $zip->getStream($entry);
        $destination = fopen($target, 'wb');

        if ($source === false || $destination === false) {
            throw new BackupImportFailed('The database dump could not be extracted.');
        }

        $isFirstLine = true;
        $isSkippingStatement = false;

        while (($line = fgets($source)) !== false) {
            if ($isSkippingStatement) {
                $isSkippingStatement = ! str_ends_with(rtrim($line), ';');

                continue;
            }

            $normalized = self::normalizeDumpLine($line, $isFirstLine);
            $isFirstLine = false;

            if ($normalized === null) {
                $isSkippingStatement = ! str_ends_with(rtrim($line), ';') && ! str_starts_with($line, '/*M!999999');

                continue;
            }

            fwrite($destination, $normalized);
        }

        fclose($source);
        fclose($destination);

        if ((int) filesize($target) === 0) {
            throw new BackupImportFailed('The database dump is empty.');
        }
    }

    /**
     * Drop every local table, load the dump, and migrate the result up to
     * the local code.
     */
    private function replaceDatabase(string $dumpPath): void
    {
        Artisan::call('db:wipe', ['--force' => true]);
        $this->loadDump($dumpPath);

        if (Artisan::call('migrate', ['--force' => true]) !== 0) {
            throw new BackupImportFailed('The data loaded, but the migrations failed: '.trim(Artisan::output()));
        }
    }

    /**
     * Fail the backups the archive holds as queued or running.
     *
     * A backup's dump is taken while its own run is still in progress, so
     * every archive carries that run as running, on the production server.
     * Here no process can ever finish it, and BackupManager::failAbandonedRuns()
     * only recognises a dead process on this machine, so it would hold the
     * backup buttons for an hour or more. A queued one would otherwise be
     * taken up by the local scheduler.
     */
    public function closeArchivedRuns(): void
    {
        BackupRun::query()
            ->whereIn('status', [BackupRunStatus::Pending, BackupRunStatus::Running])
            ->update([
                'status' => BackupRunStatus::Failed,
                'error' => 'Imported from a backup taken while this run was still in progress, so it cannot finish here.',
                'finished_at' => now(),
            ]);
    }

    /**
     * Put the local database back from the backup taken before the import.
     */
    private function rollBack(string $safetyArchivePath, string $workDirectory): void
    {
        $zip = new ZipArchive;

        try {
            $entry = $this->inspect($zip, Storage::disk($this->backups->diskName())->path($safetyArchivePath), config('backup.backup.password'));
            $dumpPath = $workDirectory.'/rollback.sql';
            $this->extractDump($zip, $entry, $dumpPath);
            $zip->close();

            Artisan::call('db:wipe', ['--force' => true]);
            $this->loadDump($dumpPath);
        } catch (Throwable $exception) {
            report($exception);

            throw new BackupImportFailed('The dump could not be loaded, and putting the local database back failed too. Import the backup '.basename($safetyArchivePath).' from Admin → Backups to recover. '.$exception->getMessage());
        }
    }

    private function loadDump(string $dumpPath): void
    {
        $config = $this->connectionConfig();
        $binaryFolder = rtrim((string) ($config['dump']['dump_binary_path'] ?? ''), '/');

        $command = [
            $binaryFolder === '' ? 'mysql' : $binaryFolder.'/mysql',
            '--default-character-set=utf8mb4',
            '--user='.($config['username'] ?? ''),
        ];

        if (filled($config['unix_socket'] ?? null)) {
            $command[] = '--socket='.$config['unix_socket'];
        } else {
            $command[] = '--host='.($config['host'] ?? '127.0.0.1');
            $command[] = '--port='.($config['port'] ?? 3306);
        }

        $command[] = (string) $config['database'];

        $input = fopen($dumpPath, 'rb');

        $result = Process::forever()
            ->env(['MYSQL_PWD' => (string) ($config['password'] ?? '')])
            ->input($input)
            ->run($command);

        if (is_resource($input)) {
            fclose($input);
        }

        if ($result->failed()) {
            throw new BackupImportFailed('mysql: '.mb_strimwidth(trim($result->errorOutput()) ?: 'exited with code '.$result->exitCode(), 0, 500, '…'));
        }
    }

    /**
     * Compare the archive's APP_KEY with this app's keys and, when asked,
     * add it to APP_PREVIOUS_KEYS so the imported encrypted columns can be
     * read. The key is never shown or logged.
     *
     * @return 'same'|'added'|'differs'|'unknown'
     */
    private function handleArchiveKey(ZipArchive $zip, bool $shouldTrust): string
    {
        $env = $zip->getFromName('.env');

        if ($env === false || preg_match('/^APP_KEY=(.*)$/m', $env, $matches) !== 1) {
            return 'unknown';
        }

        $archiveKey = trim(trim($matches[1]), '"\'');
        $knownKeys = [config('app.key'), ...config('app.previous_keys', [])];

        if ($archiveKey === '' || in_array($archiveKey, $knownKeys, true)) {
            return 'same';
        }

        if (! $shouldTrust) {
            return 'differs';
        }

        $envPath = app()->environmentFilePath();
        $contents = File::exists($envPath) ? File::get($envPath) : '';

        if (preg_match('/^APP_PREVIOUS_KEYS=(.*)$/m', $contents, $previous) === 1) {
            $keys = array_values(array_filter([...explode(',', trim($previous[1], '"\'')), $archiveKey]));
            $contents = (string) preg_replace('/^APP_PREVIOUS_KEYS=.*$/m', 'APP_PREVIOUS_KEYS='.implode(',', array_unique($keys)), $contents);
        } else {
            $contents = rtrim($contents)."\n\n# Added by a backup import so production's encrypted columns can be read.\nAPP_PREVIOUS_KEYS={$archiveKey}\n";
        }

        File::put($envPath, $contents);
        config(['app.previous_keys' => [...config('app.previous_keys', []), $archiveKey]]);

        return 'added';
    }

    /**
     * @return array<string, mixed>
     */
    private function connectionConfig(): array
    {
        $name = (string) config('database.default');
        $config = (array) config("database.connections.{$name}", []);

        return (new ConfigurationUrlParser)->parseConfiguration($config);
    }
}
