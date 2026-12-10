<?php

use App\Enums\BackupType;
use App\Models\ImportBatch;
use App\Services\Backups\BackupManager;
use App\Services\CatalogImport\CatalogEnricher;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
|--------------------------------------------------------------------------
| Queue Worker
|--------------------------------------------------------------------------
|
| Shared hosting gives us no long-running process to keep a queue daemon
| alive, so cron drains the queue instead: every minute this starts a worker
| that processes whatever is waiting and exits.
|
| --stop-when-empty  : exit as soon as the queue drains, so an idle site burns
|                      no CPU rather than holding a process open for a minute.
| --max-time=55      : cap a busy run just under the next cron tick, so a run
|                      never overruns into the one after it.
| --queue=…          : order is priority. Newsletter jobs are the long tail of
|                      any run, so `default` is drained first and an order
|                      confirmation never waits behind a mass mail.
| withoutOverlapping : two workers must not run at once — the 2-minute lock
|                      expiry means a worker killed by the host (rather than
|                      exiting cleanly) blocks the queue for one tick, not
|                      forever.
|
| A job therefore leaves the queue within roughly a minute of being pushed.
| That is well inside the tolerance for notifying the shop of an order, and it
| buys us retries, which sending inline would not.
|
*/
Schedule::command('queue:work', ['--stop-when-empty', '--max-time=55', '--queue=default,newsletter'])
    ->everyMinute()
    ->withoutOverlapping(2);

/*
| A failed job is silent: it sits in failed_jobs and waits for someone to look,
| and nobody looks. Hourly is often enough to catch a broken mail transport the
| same day without turning the inbox into a monitoring feed.
*/
Schedule::command('queue:alert-failed')
    ->hourly()
    ->withoutOverlapping(2);

/*
| The send-quota ledger only enforces anything for 24 hours, but every email the
| shop sends leaves a row in it. Pruning keeps the rolling count a scan over a
| week rather than over the site's whole history.
*/
/*
| Finished import batches. Rejected ones go after a week and applied ones
| after a month (ImportBatch::prunable); waiting batches are never touched.
*/
Schedule::command('model:prune', ['--model' => [ImportBatch::class]])
    ->dailyAt('03:20')
    ->withoutOverlapping(5);
Schedule::command('mail:prune-dispatches')
    ->dailyAt('03:10')
    ->withoutOverlapping(5);

/*
| Supplier scanner. Each run scans at most one supplier (the most overdue), so
| a slow supplier bot cannot stack scans on shared hosting. runInBackground
| keeps a multi-minute scan from holding up the rest of the minute's schedule;
| the 125-minute lock outlasts the scanner's own limit, 60 minutes for a scan
| and 120 for a catalog export that opens every product's page.
*/
Schedule::command('suppliers:scan', ['--due'])
    ->everyFiveMinutes()
    ->withoutOverlapping(125)
    ->runInBackground();

/*
| Backups (Admin → Backups). The daily full backup is only queued here; the
| work happens in `backups:process`, which the scheduler starts in the
| background whenever a backup is waiting, so a multi-minute dump never holds
| up the rest of the minute's schedule or a web request. There is no overlap
| lock: one backup at a time is already ensured by BackupManager (nothing is
| queued while another backup is in flight, and claiming is atomic), and a
| lock would outlive a killed process and hold up the next backup for its
| whole expiry. Times are the shop's (Nepal),
| so the backup runs in its quietest hours. A scheduled backup that
| succeeds is followed by retention cleanup.
*/
Schedule::call(fn (BackupManager $backups) => $backups->request(BackupType::Full, null))
    ->name('backups:queue-daily')
    ->timezone('Asia/Kathmandu')
    ->dailyAt('02:30');

Schedule::command('backups:process')
    ->everyMinute()
    ->when(fn (BackupManager $backups): bool => $backups->hasPendingRun())
    ->runInBackground();

/*
| AI enrichment of supplier exports (Admin → Imports). The panel only queues
| a run; `suppliers:enrich-batch`, started in the background whenever one is
| waiting, sends the items to the model a few at a time, so a multi-minute run
| never holds up the rest of the minute's schedule or a web request. No
| overlap lock, as for backups: CatalogEnricher claims atomically and runs one
| at a time, and a lock would outlive a killed process.
*/
Schedule::command('suppliers:enrich-batch')
    ->everyMinute()
    ->when(fn (CatalogEnricher $enricher): bool => $enricher->hasPendingRun())
    ->runInBackground();

/*
| Checks the backups against the health rules in config/backup.php (a full
| backup from the last day, storage under the cap) and alerts the admin bot
| when they fail. Late morning, so a failed 02:30 backup is noticed that day.
*/
Schedule::command('backup:monitor')
    ->timezone('Asia/Kathmandu')
    ->dailyAt('09:00');
