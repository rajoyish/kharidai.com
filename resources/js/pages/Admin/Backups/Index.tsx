import { router, usePoll } from '@inertiajs/react';
import {
    AlertTriangle,
    Database,
    DatabaseZap,
    Download,
    HardDrive,
    Lock,
    Trash2,
} from 'lucide-react';
import { useEffect, useState } from 'react';
import {
    BackupImportPanel,
    ImportBackupDialog,
} from '@/components/backup-import';
import type { ImportSettings, ImportSource } from '@/components/backup-import';
import { ConfirmDialog } from '@/components/confirm-dialog';
import { PagePanel } from '@/components/page-panel';
import { PaginationLinks } from '@/components/pagination-links';
import type { PaginationLink } from '@/components/pagination-links';
import { SeoHead } from '@/components/seo-head';
import { TaskProgress } from '@/components/task-progress';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { SHOP_TIME_ZONE } from '@/lib/dates';
import { clean, destroy, download, store } from '@/routes/admin/backups';

type BackupType = 'full' | 'database';

type Health = {
    type: BackupType;
    type_label: string;
    is_reachable: boolean;
    is_healthy: boolean;
    problems: string[];
    used_storage_bytes: number;
    count: number;
    newest_at: string | null;
};

type Archive = {
    type: BackupType;
    type_label: string;
    file_name: string;
    size_bytes: number;
    created_at: string;
};

type Run = {
    id: number;
    type: BackupType;
    type_label: string;
    status: 'pending' | 'running' | 'succeeded' | 'failed';
    status_label: string;
    is_in_flight: boolean;
    stage_label: string | null;
    stage_percent: number | null;
    starts_at: string | null;
    expected_seconds: number | null;
    requester_name: string | null;
    file_name: string | null;
    size_bytes: number | null;
    error: string | null;
    requested_at: string;
    started_at: string | null;
    finished_at: string | null;
};

type Settings = {
    is_encrypted: boolean;
    keep_all_days: number;
    keep_daily_days: number;
    keep_weekly_weeks: number;
    keep_monthly_months: number;
    max_storage_mb: number;
};

const RUN_STATUS_VARIANTS: Record<
    Run['status'],
    'success' | 'info' | 'danger' | 'neutral'
> = {
    pending: 'neutral',
    running: 'info',
    succeeded: 'success',
    failed: 'danger',
};

const dateTime = new Intl.DateTimeFormat('en-GB', {
    day: 'numeric',
    month: 'short',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
    timeZone: SHOP_TIME_ZONE,
});

function formatDate(iso: string | null): string {
    return iso ? dateTime.format(new Date(iso)) : '—';
}

function formatBytes(bytes: number): string {
    if (bytes < 1024) {
        return `${bytes} B`;
    }

    const units = ['KB', 'MB', 'GB'];
    let value = bytes / 1024;
    let unit = 0;

    while (value >= 1024 && unit < units.length - 1) {
        value /= 1024;
        unit++;
    }

    return `${value.toFixed(value >= 10 ? 0 : 1)} ${units[unit]}`;
}

function duration(run: Run): string | null {
    if (!run.started_at || !run.finished_at) {
        return null;
    }

    const seconds = Math.max(
        0,
        Math.round(
            (new Date(run.finished_at).getTime() -
                new Date(run.started_at).getTime()) /
                1000,
        ),
    );

    return seconds < 60
        ? `${seconds}s`
        : `${Math.floor(seconds / 60)}m ${seconds % 60}s`;
}

function HealthCard({ health }: { health: Health }) {
    return (
        <Card>
            <CardHeader>
                <div className="flex items-center justify-between gap-3">
                    <CardTitle className="flex items-center gap-2 text-base">
                        {health.type === 'full' ? (
                            <HardDrive className="size-4" />
                        ) : (
                            <Database className="size-4" />
                        )}
                        {health.type_label} backups
                    </CardTitle>
                    <Badge
                        variant={health.is_healthy ? 'success' : 'danger'}
                        className="rounded-full"
                    >
                        {health.is_healthy ? 'Healthy' : 'Needs attention'}
                    </Badge>
                </div>
                <CardDescription>
                    {health.type === 'full'
                        ? 'Database, .env and storage/app. Taken daily at 02:30 Nepal time.'
                        : 'The database alone. Taken on demand.'}
                </CardDescription>
            </CardHeader>
            <CardContent className="grid gap-3">
                <dl className="grid grid-cols-3 gap-3 text-sm">
                    <div>
                        <dt className="text-muted-foreground">Newest</dt>
                        <dd className="font-medium">
                            {formatDate(health.newest_at)}
                        </dd>
                    </div>
                    <div>
                        <dt className="text-muted-foreground">Kept</dt>
                        <dd className="font-medium">{health.count}</dd>
                    </div>
                    <div>
                        <dt className="text-muted-foreground">Storage</dt>
                        <dd className="font-medium">
                            {formatBytes(health.used_storage_bytes)}
                        </dd>
                    </div>
                </dl>
                {health.problems.length > 0 && (
                    <ul className="grid gap-1 text-sm text-danger">
                        {health.problems.map((problem) => (
                            <li key={problem} className="flex gap-2">
                                <AlertTriangle className="mt-0.5 size-4 shrink-0" />
                                {problem}
                            </li>
                        ))}
                    </ul>
                )}
            </CardContent>
        </Card>
    );
}

export default function BackupsIndex({
    health,
    backups,
    runs,
    activeRun: runInFlight,
    diskError,
    settings,
    import: importSettings,
}: {
    health: Health[];
    backups: Archive[];
    runs: { data: Run[]; links: PaginationLink[] };
    /** The newest queued or running backup, whichever page of runs is open. */
    activeRun: Run | null;
    diskError: string | null;
    settings: Settings;
    import: ImportSettings | null;
}) {
    const [importSource, setImportSource] = useState<ImportSource | null>(null);
    const [archiveToDelete, setArchiveToDelete] = useState<Archive | null>(
        null,
    );
    const [isConfirmingCleanup, setIsConfirmingCleanup] = useState(false);
    const [isSubmitting, setIsSubmitting] = useState(false);

    const { start, stop } = usePoll(
        5000,
        {
            only: [
                'health',
                'backups',
                'runs',
                'activeRun',
                'diskError',
                'import',
            ],
        },
        { autoStart: runInFlight !== null },
    );

    // Poll only while a backup is queued or running; a finished page is static.
    useEffect(() => {
        if (runInFlight !== null) {
            start();

            return;
        }

        stop();
    }, [runInFlight, start, stop]);

    const visit = {
        preserveScroll: true,
        onStart: () => setIsSubmitting(true),
        onFinish: () => setIsSubmitting(false),
    };

    const queueBackup = (type: BackupType) =>
        router.post(store.url(), { type }, visit);

    const isBusy = isSubmitting || runInFlight !== null;

    return (
        <>
            <SeoHead title="Backups" />

            <PagePanel
                eyebrow="Settings"
                title="Backups"
                description="Back up the database and uploaded files, download archives, and clear out old ones."
                variant="transparent"
                actions={
                    <div className="flex flex-wrap gap-2">
                        <Button
                            variant="outline"
                            disabled={isBusy}
                            onClick={() => queueBackup('database')}
                        >
                            <Database />
                            Back up database
                        </Button>
                        <Button
                            disabled={isBusy}
                            onClick={() => queueBackup('full')}
                        >
                            <HardDrive />
                            Full backup
                        </Button>
                    </div>
                }
            >
                <div className="flex flex-col gap-6">
                    {diskError && (
                        <Alert variant="destructive">
                            <AlertTriangle />
                            <AlertTitle>Backups unavailable</AlertTitle>
                            <AlertDescription>{diskError}</AlertDescription>
                        </Alert>
                    )}

                    {runInFlight && (
                        <div className="grid gap-3 rounded-lg border bg-card px-4 py-3">
                            <div>
                                <p className="text-sm font-medium">
                                    {runInFlight.type_label} backup
                                </p>
                                <p className="text-sm text-muted-foreground">
                                    Runs in the background, so you can leave
                                    this page; it updates when the backup is
                                    done.
                                </p>
                            </div>
                            <TaskProgress
                                task={{
                                    status:
                                        runInFlight.status === 'running'
                                            ? 'running'
                                            : 'pending',
                                    requested_at: runInFlight.requested_at,
                                    starts_at: runInFlight.starts_at,
                                    started_at: runInFlight.started_at,
                                    stage_label: runInFlight.stage_label,
                                    stage_percent: runInFlight.stage_percent,
                                    expected_seconds:
                                        runInFlight.expected_seconds,
                                }}
                            />
                        </div>
                    )}

                    {!settings.is_encrypted && (
                        <Alert>
                            <Lock />
                            <AlertTitle>
                                Archives are not password-protected
                            </AlertTitle>
                            <AlertDescription>
                                Full backups include .env and every customer
                                record. Set BACKUP_ARCHIVE_PASSWORD on the
                                server to encrypt them with AES-256.
                            </AlertDescription>
                        </Alert>
                    )}

                    {health.length > 0 && (
                        <div className="grid gap-4 md:grid-cols-2">
                            {health.map((item) => (
                                <HealthCard key={item.type} health={item} />
                            ))}
                        </div>
                    )}

                    <section className="flex flex-col gap-3">
                        <div className="flex flex-col justify-between gap-3 sm:flex-row sm:items-end">
                            <div>
                                <h2 className="text-lg font-semibold">
                                    Archives
                                </h2>
                                <p className="text-sm text-muted-foreground">
                                    Everything is kept for{' '}
                                    {settings.keep_all_days} days, then one a
                                    day for {settings.keep_daily_days} days, one
                                    a week for {settings.keep_weekly_weeks}{' '}
                                    weeks and one a month for{' '}
                                    {settings.keep_monthly_months} months, up to{' '}
                                    {formatBytes(
                                        settings.max_storage_mb * 1024 * 1024,
                                    )}{' '}
                                    of each kind. The newest is always kept.
                                </p>
                            </div>
                            <Button
                                variant="outline"
                                size="sm"
                                disabled={isBusy}
                                onClick={() => setIsConfirmingCleanup(true)}
                            >
                                Clean up now
                            </Button>
                        </div>

                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>Created</TableHead>
                                    <TableHead>Type</TableHead>
                                    <TableHead>Size</TableHead>
                                    <TableHead className="text-right">
                                        Actions
                                    </TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {backups.length === 0 ? (
                                    <TableRow>
                                        <TableCell
                                            colSpan={4}
                                            className="text-center text-muted-foreground"
                                        >
                                            No backups yet.
                                        </TableCell>
                                    </TableRow>
                                ) : (
                                    backups.map((archive) => (
                                        <TableRow
                                            key={`${archive.type}/${archive.file_name}`}
                                        >
                                            <TableCell className="whitespace-nowrap">
                                                <div className="font-medium">
                                                    {formatDate(
                                                        archive.created_at,
                                                    )}
                                                </div>
                                                <div className="font-mono text-xs text-muted-foreground">
                                                    {archive.file_name}
                                                </div>
                                            </TableCell>
                                            <TableCell>
                                                <Badge
                                                    variant={
                                                        archive.type === 'full'
                                                            ? 'info'
                                                            : 'neutral'
                                                    }
                                                >
                                                    {archive.type_label}
                                                </Badge>
                                            </TableCell>
                                            <TableCell className="whitespace-nowrap">
                                                {formatBytes(
                                                    archive.size_bytes,
                                                )}
                                            </TableCell>
                                            <TableCell>
                                                <div className="flex justify-end gap-2">
                                                    {importSettings && (
                                                        <Button
                                                            variant="outline"
                                                            size="sm"
                                                            disabled={
                                                                importSettings.blocked_reason !==
                                                                null
                                                            }
                                                            onClick={() =>
                                                                setImportSource(
                                                                    {
                                                                        source: archive.type,
                                                                        fileName:
                                                                            archive.file_name,
                                                                        label: `the ${archive.type_label.toLowerCase()} backup from ${formatDate(archive.created_at)}`,
                                                                    },
                                                                )
                                                            }
                                                        >
                                                            <DatabaseZap />
                                                            Import
                                                        </Button>
                                                    )}
                                                    <Button
                                                        variant="outline"
                                                        size="sm"
                                                        asChild
                                                    >
                                                        {/* A plain link: the zip is a file download, not an Inertia visit. */}
                                                        <a
                                                            href={download.url({
                                                                type: archive.type,
                                                                fileName:
                                                                    archive.file_name,
                                                            })}
                                                            download
                                                        >
                                                            <Download />
                                                            Download
                                                        </a>
                                                    </Button>
                                                    <Button
                                                        variant="outline"
                                                        size="sm"
                                                        aria-label={`Delete backup ${archive.file_name}`}
                                                        onClick={() =>
                                                            setArchiveToDelete(
                                                                archive,
                                                            )
                                                        }
                                                    >
                                                        <Trash2 />
                                                    </Button>
                                                </div>
                                            </TableCell>
                                        </TableRow>
                                    ))
                                )}
                            </TableBody>
                        </Table>
                    </section>

                    {importSettings && (
                        <BackupImportPanel
                            settings={importSettings}
                            formatBytes={formatBytes}
                            formatDate={formatDate}
                            onImport={setImportSource}
                        />
                    )}

                    <section className="flex flex-col gap-3">
                        <div>
                            <h2 className="text-lg font-semibold">
                                Recent runs
                            </h2>
                            <p className="text-sm text-muted-foreground">
                                Backups asked for here and by the daily
                                schedule, including the ones that failed.
                            </p>
                        </div>

                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>Requested</TableHead>
                                    <TableHead>Type</TableHead>
                                    <TableHead>By</TableHead>
                                    <TableHead>Status</TableHead>
                                    <TableHead>Result</TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {runs.data.length === 0 ? (
                                    <TableRow>
                                        <TableCell
                                            colSpan={5}
                                            className="text-center text-muted-foreground"
                                        >
                                            Nothing has run yet.
                                        </TableCell>
                                    </TableRow>
                                ) : (
                                    runs.data.map((run) => (
                                        <TableRow key={run.id}>
                                            <TableCell className="whitespace-nowrap">
                                                {formatDate(run.requested_at)}
                                            </TableCell>
                                            <TableCell>
                                                {run.type_label}
                                            </TableCell>
                                            <TableCell>
                                                {run.requester_name ?? (
                                                    <span className="text-muted-foreground">
                                                        Schedule
                                                    </span>
                                                )}
                                            </TableCell>
                                            <TableCell>
                                                <Badge
                                                    variant={
                                                        RUN_STATUS_VARIANTS[
                                                            run.status
                                                        ]
                                                    }
                                                    className="rounded-full"
                                                >
                                                    {run.status_label}
                                                </Badge>
                                            </TableCell>
                                            <TableCell className="max-w-md text-sm">
                                                {run.status === 'failed' ? (
                                                    <span className="break-words text-danger">
                                                        {run.error}
                                                    </span>
                                                ) : run.status ===
                                                  'succeeded' ? (
                                                    <span className="text-muted-foreground">
                                                        {formatBytes(
                                                            run.size_bytes ?? 0,
                                                        )}{' '}
                                                        in {duration(run)}
                                                    </span>
                                                ) : (
                                                    '—'
                                                )}
                                            </TableCell>
                                        </TableRow>
                                    ))
                                )}
                            </TableBody>
                        </Table>
                        <PaginationLinks
                            links={runs.links}
                            label="Backup run pages"
                            only={['runs']}
                        />
                    </section>
                </div>
            </PagePanel>

            {archiveToDelete && (
                <ConfirmDialog
                    title="Delete this backup?"
                    description={`The ${archiveToDelete.type_label.toLowerCase()} backup from ${formatDate(archiveToDelete.created_at)} is removed from the server for good.`}
                    confirmLabel="Delete backup"
                    onOpenChange={(open) => !open && setArchiveToDelete(null)}
                    onConfirm={() =>
                        router.delete(
                            destroy.url({
                                type: archiveToDelete.type,
                                fileName: archiveToDelete.file_name,
                            }),
                            {
                                ...visit,
                                onSuccess: () => setArchiveToDelete(null),
                            },
                        )
                    }
                />
            )}

            {importSettings && importSource && (
                <ImportBackupDialog
                    target={importSettings.target}
                    importSource={importSource}
                    onClose={() => setImportSource(null)}
                />
            )}

            {isConfirmingCleanup && (
                <ConfirmDialog
                    title="Clean up old backups?"
                    description="Backups outside the retention policy are deleted for good. The newest backup of each kind is always kept."
                    confirmLabel="Clean up"
                    onOpenChange={(open) =>
                        !open && setIsConfirmingCleanup(false)
                    }
                    onConfirm={() =>
                        router.post(
                            clean.url(),
                            {},
                            {
                                ...visit,
                                onSuccess: () => setIsConfirmingCleanup(false),
                            },
                        )
                    }
                />
            )}
        </>
    );
}
