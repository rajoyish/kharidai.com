<?php

namespace App\Console\Commands;

use App\Exceptions\BackupImportFailed;
use App\Services\Backups\BackupImporter;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Loads a backup archive, usually one downloaded from production, into the
 * local database: the command-line twin of Admin → Backups → Import into
 * local, with no upload size limit. Local development only (see
 * BackupImporter).
 */
#[Signature('backups:import
    {file : Path to the backup zip}
    {--password= : The archive password, for an encrypted backup}
    {--without-files : Load the database only, not the uploaded files}
    {--trust-key : Add the archive\'s APP_KEY to APP_PREVIOUS_KEYS so its encrypted fields can be read}
    {--force : Do not ask for confirmation}')]
#[Description('Replace the local database with a backup (local development only).')]
class ImportBackup extends Command
{
    public function handle(BackupImporter $importer): int
    {
        if (($reason = $importer->blockedReason()) !== null) {
            $this->components->error($reason);

            return self::FAILURE;
        }

        $path = (string) $this->argument('file');

        if (! is_file($path)) {
            $this->components->error("No file at {$path}.");

            return self::FAILURE;
        }

        if (! $this->option('force') && ! $this->confirm("Every table in {$importer->targetDescription()} is replaced with the archive's data. A backup of the current data is taken first. Continue?")) {
            return self::FAILURE;
        }

        try {
            $result = $importer->import(
                realpath($path) ?: $path,
                $this->option('password'),
                ! $this->option('without-files'),
                (bool) $this->option('trust-key'),
            );
        } catch (BackupImportFailed $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->components->info('Imported. The accounts are the archive\'s now, so sign in again.');
        $this->components->bulletList(array_filter([
            "Previous local data backed up as {$result['safety_backup']} (Database only).",
            $result['files_restored'] > 0 ? "Restored {$result['files_restored']} uploaded files." : null,
            match ($result['key']) {
                'added' => "Added the archive's APP_KEY to APP_PREVIOUS_KEYS in .env.",
                'differs' => 'The archive used a different APP_KEY: its encrypted fields cannot be read. Re-run with --trust-key to fix that.',
                'unknown' => 'The archive has no .env: its encrypted fields can only be read if APP_PREVIOUS_KEYS holds its APP_KEY.',
                'same' => null,
            },
        ]));

        return self::SUCCESS;
    }
}
