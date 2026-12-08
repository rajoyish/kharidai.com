import { useSyncExternalStore } from 'react';
import { Progress } from '@/components/ui/progress';
import { cn } from '@/lib/utils';

/**
 * A background job the scheduler picks up: a backup in Admin → Backups or a
 * supplier catalog export in Admin → Imports. Every field comes from the
 * server; nothing here is invented.
 */
export type ProgressTask = {
    status: 'pending' | 'running';
    requested_at: string | null;
    /** The scheduler tick that picks the job up. */
    starts_at: string | null;
    started_at: string | null;
    /** The step the worker reports having reached, when it reports steps. */
    stage_label?: string | null;
    /** How far along the bar that step starts (0–100). */
    stage_percent?: number | null;
    /** How long the last successful run took, the estimate for this one. */
    expected_seconds: number | null;
};

/**
 * A once-a-second clock shared by every progress bar on the page. The server
 * snapshot is null, so the server render and hydration agree; the browser
 * then takes over.
 */
let clockNow = 0;

function subscribeToClock(onTick: () => void): () => void {
    clockNow = Date.now();
    const timer = window.setInterval(() => {
        clockNow = Date.now();
        onTick();
    }, 1000);

    return () => window.clearInterval(timer);
}

function readClock(): number {
    if (clockNow === 0) {
        clockNow = Date.now();
    }

    return clockNow;
}

/** After the tick, how long to call it "starting" before calling it late. */
const START_GRACE_SECONDS = 20;

/** A running estimate never claims to be done before the server says so. */
const ESTIMATE_CEILING = 95;

type View = {
    label: string;
    detail: string | null;
    percent: number | null;
    isLate: boolean;
};

function clock(seconds: number): string {
    const whole = Math.max(0, Math.round(seconds));

    return whole < 60
        ? `${whole}s`
        : `${Math.floor(whole / 60)}m ${String(whole % 60).padStart(2, '0')}s`;
}

function secondsBetween(from: string, to: number): number {
    return (to - new Date(from).getTime()) / 1000;
}

function describe(task: ProgressTask, now: number, waitingFor: string): View {
    if (task.status === 'pending') {
        if (!task.starts_at || !task.requested_at) {
            return {
                label: 'Queued',
                detail: null,
                percent: null,
                isLate: false,
            };
        }

        const untilStart = -secondsBetween(task.starts_at, now);

        if (untilStart > 0) {
            const window = Math.max(
                1,
                (new Date(task.starts_at).getTime() -
                    new Date(task.requested_at).getTime()) /
                    1000,
            );

            return {
                label: 'Queued',
                detail: `Starts in ${clock(untilStart)}`,
                percent: Math.min(100, ((window - untilStart) / window) * 100),
                isLate: false,
            };
        }

        if (-untilStart < START_GRACE_SECONDS) {
            return {
                label: 'Starting…',
                detail: null,
                percent: null,
                isLate: false,
            };
        }

        return {
            label: `Waiting for ${waitingFor}`,
            detail: `${clock(-untilStart)} late`,
            percent: null,
            isLate: true,
        };
    }

    const elapsed = task.started_at ? secondsBetween(task.started_at, now) : 0;
    const elapsedText = `${clock(elapsed)} elapsed`;

    if (
        task.stage_label &&
        task.stage_percent !== null &&
        task.stage_percent !== undefined
    ) {
        return {
            label: task.stage_label,
            detail: elapsedText,
            percent: task.stage_percent,
            isLate: false,
        };
    }

    if (task.expected_seconds) {
        const remaining = task.expected_seconds - elapsed;

        return {
            label: 'Running',
            detail:
                remaining > 0
                    ? `${elapsedText} · about ${clock(remaining)} left`
                    : `${elapsedText} · longer than last time`,
            percent: Math.min(
                ESTIMATE_CEILING,
                (elapsed / task.expected_seconds) * 100,
            ),
            isLate: false,
        };
    }

    return {
        label: 'Running',
        detail: elapsedText,
        percent: null,
        isLate: false,
    };
}

/**
 * The progress of one queued or running job, shared by Admin → Backups and
 * Admin → Imports.
 *
 * - Queued: fills towards the scheduler tick that will pick the job up, with
 *   a countdown. Past that tick it says so instead of pretending.
 * - Running: fills to the step the worker reports, or against how long the
 *   last run took. With neither, the bar sweeps without claiming a number.
 *
 * The clock only runs in the browser (see subscribeToClock), so the server
 * render and hydration agree.
 */
export function TaskProgress({
    task,
    waitingFor = 'the scheduler',
    className,
}: {
    task: ProgressTask;
    /** Named when the start tick passes and the job is still queued. */
    waitingFor?: string;
    className?: string;
}) {
    const now = useSyncExternalStore(subscribeToClock, readClock, () => null);

    const view =
        now === null
            ? {
                  label: task.status === 'pending' ? 'Queued' : 'Running',
                  detail: null,
                  percent: null,
                  isLate: false,
              }
            : describe(task, now, waitingFor);

    return (
        <ProgressRow
            label={view.label}
            detail={view.detail}
            percent={view.percent}
            isLate={view.isLate}
            className={className}
        />
    );
}

/**
 * The look every progress bar in the admin shares: what is happening on the
 * left, the numbers on the right, the bar underneath. `percent` null means
 * there is no honest number, so the bar sweeps instead.
 */
export function ProgressRow({
    label,
    detail = null,
    percent,
    isLate = false,
    className,
}: {
    label: string;
    detail?: string | null;
    percent: number | null;
    isLate?: boolean;
    className?: string;
}) {
    return (
        <div className={cn('grid gap-1.5', className)}>
            <div className="flex items-baseline justify-between gap-3 text-xs">
                <span
                    className={cn(
                        'font-medium',
                        isLate ? 'text-warning' : 'text-foreground',
                    )}
                >
                    {label}
                </span>
                {detail && (
                    <span className="text-muted-foreground tabular-nums">
                        {detail}
                    </span>
                )}
            </div>
            <Progress
                value={percent === null ? null : Math.round(percent)}
                aria-label={`${label}${detail ? `, ${detail}` : ''}`}
            />
        </div>
    );
}
