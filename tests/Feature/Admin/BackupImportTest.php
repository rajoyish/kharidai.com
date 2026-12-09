<?php

use App\Enums\BackupRunStatus;
use App\Enums\BackupType;
use App\Exceptions\BackupImportFailed;
use App\Models\BackupRun;
use App\Models\User;
use App\Services\Backups\BackupImporter;
use App\Services\Backups\BackupManager;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    Storage::fake('backups');
    config(['backup.backup.name' => 'kharidai']);
});

function importAdmin(): User
{
    return User::factory()->create(['is_admin' => true]);
}

/**
 * Pretend to be a local development install. Laravel only skips its CSRF
 * check while APP_ENV is `testing`, so it is switched off here too.
 */
function runAsLocalDevelopment(): void
{
    app()['env'] = 'local';
    test()->withoutMiddleware(PreventRequestForgery::class);
}

/**
 * Build a zip in the testing folder from entry name => contents.
 *
 * @param  array<string, string>  $entries
 */
function makeArchive(array $entries, ?string $password = null): string
{
    $path = storage_path('framework/testing/import-'.uniqid().'.zip');
    File::ensureDirectoryExists(dirname($path));
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);

    foreach ($entries as $name => $contents) {
        $zip->addFromString($name, $contents);

        if ($password !== null) {
            $zip->setEncryptionName($name, ZipArchive::EM_AES_256, $password);
        }
    }

    $zip->close();

    return $path;
}

it('does not offer the import outside local development', function () {
    $admin = importAdmin();
    Storage::disk('backups')->put('imports/prod.zip', 'zip');

    $this->actingAs($admin)->get(route('admin.backups.index'))
        ->assertInertia(fn (Assert $page) => $page->where('import', null));

    $this->actingAs($admin)->post(route('admin.backups.import.upload'), ['archive' => UploadedFile::fake()->create('prod.zip', 10)])->assertNotFound();
    $this->actingAs($admin)->post(route('admin.backups.import.run', ['source' => 'uploaded', 'fileName' => 'prod.zip']), ['restore_files' => true, 'trust_key' => true])->assertNotFound();
    $this->actingAs($admin)->delete(route('admin.backups.import.destroy-upload', 'prod.zip'))->assertNotFound();

    Storage::disk('backups')->assertExists('imports/prod.zip');
});

it('refuses the import command outside local development', function () {
    $path = makeArchive(['db-dumps/mysql-shop.sql' => 'SELECT 1;']);

    $this->artisan('backups:import', ['file' => $path, '--force' => true])
        ->expectsOutputToContain('only available in local development')
        ->assertFailed();

    File::delete($path);
});

it('keeps the import from non-admins in local development', function () {
    runAsLocalDevelopment();
    Storage::disk('backups')->put('imports/prod.zip', 'zip');

    $this->actingAs(User::factory()->create(['is_admin' => false]))
        ->post(route('admin.backups.import.run', ['source' => 'uploaded', 'fileName' => 'prod.zip']), ['restore_files' => true, 'trust_key' => true])
        ->assertForbidden();
});

it('shows why the import cannot run and changes nothing when the database is not MySQL', function () {
    runAsLocalDevelopment();
    $admin = importAdmin();
    Storage::disk('backups')->put('imports/prod.zip', 'zip');

    $this->actingAs($admin)->get(route('admin.backups.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('import.blocked_reason', 'Importing needs a MySQL or MariaDB database; this app is using sqlite.')
            ->where('import.uploads.0.file_name', 'prod.zip'));

    $this->actingAs($admin)
        ->post(route('admin.backups.import.run', ['source' => 'uploaded', 'fileName' => 'prod.zip']), ['restore_files' => true, 'trust_key' => true])
        ->assertSessionHas('inertia.flash_data.toast.message', 'Importing needs a MySQL or MariaDB database; this app is using sqlite.')
        ->assertSessionHas('inertia.flash_data.toast.persist', true);

    $this->assertModelExists($admin);
});

/**
 * Send one piece of an archive the way the upload form does.
 */
function uploadPiece(string $uploadId, int $index, int $total, string $contents, string $name = 'Kharidai Prod.zip'): TestResponse
{
    return test()->postJson(route('admin.backups.import.upload'), [
        'upload_id' => $uploadId,
        'index' => $index,
        'total' => $total,
        'name' => $name,
        'chunk' => UploadedFile::fake()->createWithContent('chunk', $contents),
    ]);
}

it('puts an archive sent in pieces back together under a safe name without overwriting another', function () {
    runAsLocalDevelopment();
    $this->actingAs(importAdmin());
    Storage::disk('backups')->put('imports/kharidai-prod.zip', 'older');
    $archive = File::get(makeArchive(['db-dumps/mysql-shop.sql' => str_repeat('INSERT INTO t VALUES (1);', 200)]));
    [$first, $second] = str_split($archive, (int) ceil(strlen($archive) / 2));
    $uploadId = (string) Str::uuid();

    uploadPiece($uploadId, 0, 2, $first)->assertOk()->assertJson(['file_name' => null]);
    $name = uploadPiece($uploadId, 1, 2, $second)->assertOk()->json('file_name');

    expect($name)->toMatch('/^kharidai-prod-\d{14}\.zip$/')
        ->and(Storage::disk('backups')->get('imports/'.$name))->toBe($archive)
        ->and(Storage::disk('backups')->get('imports/kharidai-prod.zip'))->toBe('older')
        ->and(Storage::disk('backups')->files('imports/.partial'))->toBe([]);
});

it('refuses a piece that arrives out of order', function () {
    runAsLocalDevelopment();
    $this->actingAs(importAdmin());

    uploadPiece((string) Str::uuid(), 1, 2, 'PK')
        ->assertUnprocessable()
        ->assertJson(['message' => 'The upload lost its place. Choose the file and upload it again.']);
});

it('rejects an upload that is not a zip', function () {
    runAsLocalDevelopment();
    $this->actingAs(importAdmin());

    uploadPiece((string) Str::uuid(), 0, 1, 'SELECT 1;', 'dump.sql')
        ->assertJsonValidationErrors(['name' => 'Choose a .zip backup archive.']);
    uploadPiece((string) Str::uuid(), 0, 1, 'plain text renamed to zip', 'prod.zip')
        ->assertUnprocessable()
        ->assertJson(['message' => 'This file is not a zip archive.']);

    expect(Storage::disk('backups')->files('imports'))->toBe([])
        ->and(Storage::disk('backups')->files('imports/.partial'))->toBe([]);
});

it('deletes an uploaded archive', function () {
    runAsLocalDevelopment();
    Storage::disk('backups')->put('imports/prod.zip', 'zip');

    $this->actingAs(importAdmin())->delete(route('admin.backups.import.destroy-upload', 'prod.zip'))->assertRedirect();

    Storage::disk('backups')->assertMissing('imports/prod.zip');
});

it('only treats a database on this machine as safe to wipe', function (array $config, bool $isLocal) {
    expect(BackupImporter::isLocalDatabaseHost($config))->toBe($isLocal);
})->with([
    'loopback address' => [['host' => '127.0.0.1'], true],
    'localhost' => [['host' => 'localhost'], true],
    'IPv6 loopback' => [['host' => '::1'], true],
    'a .test name' => [['host' => 'mysql.test'], true],
    'a socket' => [['host' => 'db.example.com', 'unix_socket' => '/tmp/mysql.sock'], true],
    'a remote host' => [['host' => 'db.example.com'], false],
    'a remote IP' => [['host' => '203.0.113.7'], false],
    'no host' => [['host' => ''], false],
]);

it('rewrites dump lines a local MySQL would reject', function (string $line, bool $isFirstLine, ?string $expected) {
    expect(BackupImporter::normalizeDumpLine($line, $isFirstLine))->toBe($expected);
})->with([
    'MariaDB sandbox line' => ["/*M!999999\\- enable the sandbox mode */\n", true, null],
    'GTID statement' => ["SET @@GLOBAL.GTID_PURGED=/*!80000 '+'*/ 'abc:1-5';\n", false, null],
    'binary log switch' => ["SET @@SESSION.SQL_LOG_BIN= 0;\n", false, null],
    'MariaDB collation in schema' => [") ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;\n", false, ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;\n"],
    'collation text inside data' => ["INSERT INTO `notes` VALUES (1,'utf8mb4_uca1400_ai_ci');\n", false, "INSERT INTO `notes` VALUES (1,'utf8mb4_uca1400_ai_ci');\n"],
    'an ordinary line' => ["CREATE TABLE `users` (\n", false, "CREATE TABLE `users` (\n"],
]);

it('restores uploads but never the Telegram session, .env, or paths outside storage', function () {
    $path = makeArchive([
        'db-dumps/mysql-shop.sql' => 'SELECT 1;',
        '.env' => 'APP_KEY=base64:production',
        'storage/app/public/products/phone.webp' => 'image',
        'storage/app/private/guides/setup.png' => 'guide',
        'storage/app/private/telegram/session.enc' => 'session',
        'storage/app/public/../../../escaped.txt' => 'escaped',
        'storage/framework/views/compiled.php' => 'view',
    ]);
    $root = storage_path('framework/testing/restore-'.uniqid());
    $zip = new ZipArchive;
    $zip->open($path);

    $written = app(BackupImporter::class)->restoreFiles($zip, $root);
    $zip->close();

    expect($written)->toBe(2)
        ->and(File::get($root.'/app/public/products/phone.webp'))->toBe('image')
        ->and(File::get($root.'/app/private/guides/setup.png'))->toBe('guide')
        ->and(File::exists($root.'/app/private/telegram/session.enc'))->toBeFalse()
        ->and(File::exists($root.'/framework/views/compiled.php'))->toBeFalse()
        ->and(File::exists(dirname($root).'/escaped.txt'))->toBeFalse()
        ->and(File::exists($root.'/.env'))->toBeFalse();

    File::deleteDirectory($root);
    File::delete($path);
});

it('reads an archive before anything is changed', function (array $entries, ?string $archivePassword, ?string $givenPassword, string $message) {
    $path = makeArchive($entries, $archivePassword);

    expect(fn () => app(BackupImporter::class)->inspect(new ZipArchive, $path, $givenPassword))
        ->toThrow(BackupImportFailed::class, $message);

    File::delete($path);
})->with([
    'no dump' => [['storage/app/public/a.txt' => 'a'], null, null, 'This archive holds no database dump.'],
    'two dumps' => [['db-dumps/a.sql' => 'a', 'db-dumps/b.sql' => 'b'], null, null, 'more than one database dump'],
    'encrypted, no password given' => [['db-dumps/a.sql' => 'SELECT 1;'], 'secret', null, 'enter its password'],
    'encrypted, wrong password' => [['db-dumps/a.sql' => 'SELECT 1;'], 'secret', 'wrong', 'Check the archive password'],
]);

it('fails the backups an archive caught queued or running, so they never block a local backup', function () {
    $production = ['process_host' => 'live.example.com', 'process_id' => 4242];
    $caughtRunning = BackupRun::factory()->running()->create([...$production, 'started_at' => now()->addHours(5)]);
    $caughtQueued = BackupRun::factory()->create();
    $finished = BackupRun::factory()->create(['status' => BackupRunStatus::Succeeded, 'finished_at' => now()->subDay()]);

    app(BackupImporter::class)->closeArchivedRuns();

    expect($caughtRunning->fresh()->status)->toBe(BackupRunStatus::Failed)
        ->and($caughtRunning->fresh()->error)->toContain('still in progress')
        ->and($caughtQueued->fresh()->status)->toBe(BackupRunStatus::Failed)
        ->and($finished->fresh()->status)->toBe(BackupRunStatus::Succeeded)
        ->and(app(BackupManager::class)->request(BackupType::Database, null))->toBeNull();
});

it('finds the dump in a readable archive', function () {
    $path = makeArchive(['db-dumps/mysql-shop.sql' => 'SELECT 1;'], 'secret');

    expect(app(BackupImporter::class)->inspect(new ZipArchive, $path, 'secret'))->toBe('db-dumps/mysql-shop.sql');

    File::delete($path);
});

it('rejects a file that is not a zip', function () {
    $path = storage_path('framework/testing/not-a-zip-'.uniqid().'.zip');
    File::put($path, 'plain text');

    expect(fn () => app(BackupImporter::class)->inspect(new ZipArchive, $path, null))
        ->toThrow(BackupImportFailed::class, 'This file is not a zip archive.');

    File::delete($path);
});
