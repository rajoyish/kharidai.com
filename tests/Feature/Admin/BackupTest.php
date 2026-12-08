<?php

use App\Enums\BackupRunStatus;
use App\Enums\BackupStage;
use App\Enums\BackupType;
use App\Models\BackupRun;
use App\Models\User;
use App\Services\Backups\BackupManager;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    Storage::fake('backups');
    config(['backup.backup.name' => 'kharidai']);
});

function backupAdmin(): User
{
    return User::factory()->create(['is_admin' => true]);
}

/**
 * Put an archive on the fake backups disk, as the package would name it.
 */
function storeArchive(BackupType $type, string $fileName, string $contents = 'zip-bytes'): void
{
    Storage::disk('backups')->put($type->backupName().'/'.$fileName, $contents);
}

it('keeps every backup page and action from guests and non-admins', function () {
    storeArchive(BackupType::Full, '2026-12-01-02-30-00.zip');
    $customer = User::factory()->create(['is_admin' => false]);

    $this->get(route('admin.backups.index'))->assertRedirect(route('login'));
    $this->get(route('admin.backups.download', ['type' => 'full', 'fileName' => '2026-12-01-02-30-00.zip']))->assertRedirect(route('login'));

    $this->actingAs($customer)->get(route('admin.backups.index'))->assertForbidden();
    $this->actingAs($customer)->get(route('admin.backups.download', ['type' => 'full', 'fileName' => '2026-12-01-02-30-00.zip']))->assertForbidden();
    $this->actingAs($customer)->post(route('admin.backups.store'), ['type' => 'full'])->assertForbidden();
    $this->actingAs($customer)->delete(route('admin.backups.destroy', ['type' => 'full', 'fileName' => '2026-12-01-02-30-00.zip']))->assertForbidden();
    $this->actingAs($customer)->post(route('admin.backups.clean'))->assertForbidden();

    expect(BackupRun::query()->count())->toBe(0);
    Storage::disk('backups')->assertExists('kharidai/2026-12-01-02-30-00.zip');
});

it('lists the archives of both kinds newest first, with health and recent runs', function () {
    storeArchive(BackupType::Full, '2026-12-01-02-30-00.zip', str_repeat('x', 2048));
    storeArchive(BackupType::Database, '2026-12-03-10-00-00.zip');
    $admin = backupAdmin();
    BackupRun::factory()->create(['type' => BackupType::Database, 'status' => BackupRunStatus::Failed, 'requested_by' => $admin->id, 'error' => 'mysqldump: command not found']);

    $this->actingAs($admin)->get(route('admin.backups.index'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Admin/Backups/Index')
            ->where('diskError', null)
            ->has('backups', 2)
            ->where('backups.0.type', 'database')
            ->where('backups.0.file_name', '2026-12-03-10-00-00.zip')
            ->where('backups.1.type', 'full')
            ->where('backups.1.size_bytes', 2048)
            ->has('health', 2)
            ->where('runs.0.status', 'failed')
            ->where('runs.0.error', 'mysqldump: command not found')
            ->where('runs.0.requester_name', $admin->name));
});

it('queues a backup for the background process', function () {
    $admin = backupAdmin();

    $this->actingAs($admin)->post(route('admin.backups.store'), ['type' => 'database'])->assertRedirect();

    $run = BackupRun::query()->sole();
    expect($run->type)->toBe(BackupType::Database)
        ->and($run->status)->toBe(BackupRunStatus::Pending)
        ->and($run->requested_by)->toBe($admin->id);
});

it('refuses a second backup while one is queued or running', function () {
    BackupRun::factory()->running()->create();

    $this->actingAs(backupAdmin())->post(route('admin.backups.store'), ['type' => 'full'])
        ->assertSessionHas('inertia.flash_data.toast.message', 'A backup is already queued or running. Wait for it to finish.');

    expect(BackupRun::query()->count())->toBe(1);
});

it('lets a new backup be queued once a running one has gone stale', function () {
    $stale = BackupRun::factory()->create([
        'status' => BackupRunStatus::Running,
        'started_at' => now()->subMinutes(BackupManager::STALE_AFTER_MINUTES + 1),
    ]);

    $this->actingAs(backupAdmin())->post(route('admin.backups.store'), ['type' => 'full']);

    expect($stale->fresh()->status)->toBe(BackupRunStatus::Failed)
        ->and(BackupRun::query()->where('status', BackupRunStatus::Pending)->count())->toBe(1);
});

it('shows how far a running backup has got and when a queued one starts', function () {
    $this->travelTo(Carbon::parse('2026-12-08 10:00:20'));
    BackupRun::factory()->create([
        'type' => BackupType::Full,
        'status' => BackupRunStatus::Succeeded,
        'started_at' => now()->subHour(),
        'finished_at' => now()->subHour()->addSeconds(42),
    ]);
    BackupRun::factory()->running()->create(['type' => BackupType::Full, 'stage' => BackupStage::ZippingFiles]);
    BackupRun::factory()->create(['type' => BackupType::Database]);

    $this->actingAs(backupAdmin())->get(route('admin.backups.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('runs.0.status', 'pending')
            ->where('runs.0.starts_at', '2026-12-08T10:01:00+00:00')
            ->where('runs.0.stage_label', null)
            ->where('runs.0.expected_seconds', null)
            ->where('runs.1.status', 'running')
            ->where('runs.1.stage_label', 'Zipping files')
            ->where('runs.1.stage_percent', 40)
            ->where('runs.1.expected_seconds', 42)
            ->where('runs.2.stage_label', null));
});

it('rejects an unknown backup type', function () {
    $this->actingAs(backupAdmin())->post(route('admin.backups.store'), ['type' => 'everything'])
        ->assertSessionHasErrors(['type' => 'The selected type is invalid.']);

    expect(BackupRun::query()->count())->toBe(0);
});

it('downloads an archive', function () {
    storeArchive(BackupType::Full, '2026-12-01-02-30-00.zip', 'full-archive');

    $response = $this->actingAs(backupAdmin())->get(route('admin.backups.download', ['type' => 'full', 'fileName' => '2026-12-01-02-30-00.zip']));

    $response->assertOk()->assertDownload('kharidai-2026-12-01-02-30-00.zip');
    expect($response->streamedContent())->toBe('full-archive');
});

it('only serves archives that are listed on the backups disk', function (string $type, string $fileName) {
    storeArchive(BackupType::Full, '2026-12-01-02-30-00.zip');
    Storage::disk('backups')->put('kharidai/notes.txt', 'secret');

    $this->actingAs(backupAdmin())
        ->get('/admin/backups/'.$type.'/'.$fileName.'/download')
        ->assertNotFound();
})->with([
    'a file that does not exist' => ['full', '2026-01-01-00-00-00.zip'],
    'the right file under the other kind' => ['database', '2026-12-01-02-30-00.zip'],
    'an unknown kind' => ['secrets', '2026-12-01-02-30-00.zip'],
    'a file that is not a backup' => ['full', 'notes.txt'],
    'an encoded traversal' => ['full', '..%2F..%2F.env'],
]);

it('deletes an archive', function () {
    storeArchive(BackupType::Database, '2026-12-03-10-00-00.zip');
    storeArchive(BackupType::Database, '2026-12-04-10-00-00.zip');

    $this->actingAs(backupAdmin())
        ->delete(route('admin.backups.destroy', ['type' => 'database', 'fileName' => '2026-12-03-10-00-00.zip']))
        ->assertRedirect();

    Storage::disk('backups')->assertMissing('kharidai-database/2026-12-03-10-00-00.zip');
    Storage::disk('backups')->assertExists('kharidai-database/2026-12-04-10-00-00.zip');
});

it('cleans up archives outside the retention policy but keeps the newest', function () {
    $this->travelTo(now()->setDate(2026, 12, 8));
    storeArchive(BackupType::Full, '2026-12-07-02-30-00.zip');
    storeArchive(BackupType::Full, '2025-01-10-02-30-00.zip');
    storeArchive(BackupType::Full, '2025-01-10-14-00-00.zip');
    storeArchive(BackupType::Full, '2020-05-01-02-30-00.zip');
    storeArchive(BackupType::Database, '2020-03-01-09-00-00.zip');

    $this->actingAs(backupAdmin())->post(route('admin.backups.clean'))
        ->assertSessionHas('inertia.flash_data.toast.type', 'success');

    Storage::disk('backups')->assertExists('kharidai/2026-12-07-02-30-00.zip');
    // Past the monthly window only the newest of each year is kept, for two years.
    Storage::disk('backups')->assertExists('kharidai/2025-01-10-14-00-00.zip');
    Storage::disk('backups')->assertMissing('kharidai/2025-01-10-02-30-00.zip');
    Storage::disk('backups')->assertMissing('kharidai/2020-05-01-02-30-00.zip');
    // The only database backup is also its newest, so it is kept however old.
    Storage::disk('backups')->assertExists('kharidai-database/2020-03-01-09-00-00.zip');
});

it('writes the backup a run asked for and records it', function () {
    $source = storage_path('framework/testing/backup-source');
    File::ensureDirectoryExists($source);
    File::put($source.'/upload.txt', 'an uploaded file');
    config([
        'backup.backup.source.files.include' => [$source],
        'backup.backup.source.files.relative_path' => $source,
        'backup.backup.source.databases' => [],
    ]);
    $run = BackupRun::factory()->create(['type' => BackupType::Full]);

    $this->artisan('backups:process')->assertSuccessful();

    $run->refresh();
    expect($run->status)->toBe(BackupRunStatus::Succeeded)
        ->and($run->file_name)->toMatch('/^'.BackupManager::FILE_NAME_PATTERN.'$/')
        ->and($run->size_bytes)->toBeGreaterThan(0)
        // The last step the backup reported on its way through.
        ->and($run->stage)->toBe(BackupStage::SavingArchive);
    Storage::disk('backups')->assertExists('kharidai/'.$run->file_name);

    File::deleteDirectory($source);
});

it('records a failed backup, reports it, and alerts the admin bot', function () {
    $admin = backupAdmin();
    config([
        'backup.backup.source.databases' => ['missing-connection'],
        'telegram.bot.enabled' => true,
        'telegram.bot.token' => 'bot-token',
        'telegram.bot.webhook_secret' => 'hook-secret',
        'telegram.bot.webhook_path_token' => 'path-token',
        'telegram.admin.telegram_id' => 111,
        'telegram.admin.website_user_id' => $admin->id,
    ]);
    Http::fake(['*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);
    $run = BackupRun::factory()->create(['type' => BackupType::Database]);

    $this->artisan('backups:process')->assertFailed();

    $run->refresh();
    expect($run->status)->toBe(BackupRunStatus::Failed)
        ->and($run->error)->toContain('missing-connection')
        ->and($run->file_name)->toBeNull();
    Storage::disk('backups')->assertDirectoryEmpty('/');
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/sendMessage')
        && str_contains($request['text'], 'Database only backup failed'));
});

it('does not alert the admin bot about the same failure twice in a window', function () {
    $admin = backupAdmin();
    config([
        'backup.backup.source.databases' => ['missing-connection'],
        'telegram.bot.enabled' => true,
        'telegram.bot.token' => 'bot-token',
        'telegram.bot.webhook_secret' => 'hook-secret',
        'telegram.bot.webhook_path_token' => 'path-token',
        'telegram.admin.telegram_id' => 111,
        'telegram.admin.website_user_id' => $admin->id,
    ]);
    Http::fake(['*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);
    BackupRun::factory()->count(2)->create(['type' => BackupType::Database]);

    $this->artisan('backups:process')->assertFailed();

    expect(BackupRun::query()->where('status', BackupRunStatus::Failed)->count())->toBe(2);
    Http::assertSentCount(1);
});

function enableBackupAlerts(User $admin): void
{
    config([
        'telegram.bot.enabled' => true,
        'telegram.bot.token' => 'bot-token',
        'telegram.bot.webhook_secret' => 'hook-secret',
        'telegram.bot.webhook_path_token' => 'path-token',
        'telegram.admin.telegram_id' => 111,
        'telegram.admin.website_user_id' => $admin->id,
    ]);
    Http::fake(['*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);
}

/**
 * The text of every alert the admin bot sent.
 *
 * @return list<string>
 */
function sentBackupAlerts(): array
{
    return Http::recorded()
        ->map(fn (array $pair): Request => $pair[0])
        ->filter(fn (Request $request): bool => str_ends_with($request->url(), '/sendMessage'))
        ->map(fn (Request $request): string => (string) $request['text'])
        ->values()
        ->all();
}

it('tells the admin bot about each backup that is written, and who asked for it', function () {
    $admin = backupAdmin();
    enableBackupAlerts($admin);
    $source = storage_path('framework/testing/backup-alert-source');
    File::ensureDirectoryExists($source);
    File::put($source.'/upload.txt', 'an uploaded file');
    config([
        'backup.backup.source.files.include' => [$source],
        'backup.backup.source.files.relative_path' => $source,
        'backup.backup.source.databases' => [],
    ]);
    BackupRun::factory()->create(['type' => BackupType::Full, 'requested_by' => $admin->id]);

    $this->artisan('backups:process')->assertSuccessful();

    $alerts = sentBackupAlerts();
    expect($alerts)->toHaveCount(1)
        ->and($alerts[0])->toContain('Full backup done')
        ->and($alerts[0])->toContain('Asked for by '.$admin->name);

    File::deleteDirectory($source);
});

it('tells the admin bot who downloaded an archive, with their name escaped', function () {
    $admin = User::factory()->create(['is_admin' => true, 'name' => 'Ram <b>Admin</b>']);
    enableBackupAlerts($admin);
    storeArchive(BackupType::Full, '2026-12-01-02-30-00.zip');

    $this->withoutDefer()->actingAs($admin)
        ->get(route('admin.backups.download', ['type' => 'full', 'fileName' => '2026-12-01-02-30-00.zip']))
        ->assertOk();

    $alerts = sentBackupAlerts();
    expect($alerts)->toHaveCount(1)
        ->and($alerts[0])->toContain('Full backup downloaded')
        ->and($alerts[0])->toContain('2026-12-01-02-30-00.zip')
        ->and($alerts[0])->toContain('Ram &lt;b&gt;Admin&lt;/b&gt;')
        ->and($alerts[0])->not->toContain('<b>Admin</b>');
});

it('tells the admin bot who deleted an archive', function () {
    $admin = backupAdmin();
    enableBackupAlerts($admin);
    storeArchive(BackupType::Database, '2026-12-03-10-00-00.zip');

    $this->withoutDefer()->actingAs($admin)
        ->delete(route('admin.backups.destroy', ['type' => 'database', 'fileName' => '2026-12-03-10-00-00.zip']));

    $alerts = sentBackupAlerts();
    expect($alerts)->toHaveCount(1)
        ->and($alerts[0])->toContain('Database only backup deleted')
        ->and($alerts[0])->toContain($admin->name);
});
