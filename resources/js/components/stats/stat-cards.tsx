import { ArrowDown, ArrowUp } from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import type { ReactNode } from 'react';
import { cn } from '@/lib/utils';

/**
 * The building blocks of the admin overview panels (dashboard, products): a
 * headline card, a monthly bar chart, a segmented gauge and a small stat. They
 * share one card surface so the panels read as a single system.
 */
export const STAT_CARD_CLASSES =
    'rounded-2xl border border-border bg-card shadow-xs';

export const formatCount = (count: number) => count.toLocaleString('en-US');

/** A short axis label such as 950, 12k or 1.2M. */
export const formatCompact = (value: number) =>
    new Intl.NumberFormat('en-US', {
        notation: 'compact',
        maximumFractionDigits: 1,
    }).format(value);

export function KpiCard({
    title,
    icon: Icon,
    value,
    footer,
    action,
}: {
    title: string;
    icon: LucideIcon;
    value: ReactNode;
    footer: ReactNode;
    /** An optional link at the footer's end, such as "Details". */
    action?: ReactNode;
}) {
    return (
        <section className={cn(STAT_CARD_CLASSES, 'flex min-w-0 flex-col p-5')}>
            <div className="flex items-start justify-between gap-3">
                <h3 className="text-sm text-muted-foreground sm:text-base">
                    {title}
                </h3>
                <span className="grid size-9 shrink-0 place-items-center rounded-full border border-border bg-muted/50 text-foreground">
                    <Icon className="size-4" aria-hidden />
                </span>
            </div>
            <p
                className={cn(
                    'mt-4 truncate font-semibold tracking-tight tabular-nums',
                    // A long figure such as "Rs. 12,34,567" steps down a size
                    // so it fits a quarter-width card instead of truncating.
                    typeof value === 'string' && value.length > 9
                        ? 'text-2xl sm:text-3xl'
                        : 'text-3xl sm:text-4xl',
                )}
                title={typeof value === 'string' ? value : undefined}
            >
                {value}
            </p>
            <div className="mt-3 flex items-center justify-between gap-2 text-xs text-muted-foreground">
                <div className="min-w-0">{footer}</div>
                {action}
            </div>
        </section>
    );
}

/** A signed change with an arrow, so the direction never rests on color alone. */
export function Trend({
    change,
    suffix,
    format = formatCount,
}: {
    change: number;
    suffix: string;
    format?: (value: number) => string;
}) {
    const Arrow = change < 0 ? ArrowDown : ArrowUp;

    return (
        <span className="inline-flex flex-wrap items-center gap-1">
            {change === 0 ? (
                <span className="tabular-nums">{format(0)}</span>
            ) : (
                <span
                    className={cn(
                        'inline-flex items-center font-medium tabular-nums',
                        change > 0 ? 'text-success' : 'text-danger',
                    )}
                >
                    <Arrow className="size-3" aria-hidden />
                    {change > 0 ? '+' : '-'}
                    {format(Math.abs(change))}
                </span>
            )}
            {suffix}
        </span>
    );
}

/**
 * A change pill for a chart headline: green up, red down, grey when flat.
 * `label` is the text after the signed figure, e.g. "vs last month".
 */
export function ChangePill({
    change,
    label,
    format = formatCount,
}: {
    change: number;
    label: string;
    format?: (value: number) => string;
}) {
    return (
        <span
            className={cn(
                'inline-flex items-center gap-0.5 rounded-full px-2 py-0.5 text-xs font-medium whitespace-nowrap tabular-nums',
                change < 0 && 'bg-danger-surface text-danger',
                change > 0 && 'bg-accent-surface text-accent-strong',
                change === 0 && 'bg-muted text-muted-foreground',
            )}
        >
            {change === 0 ? (
                'Same as last month'
            ) : (
                <>
                    {change < 0 ? (
                        <ArrowDown className="size-3" aria-hidden />
                    ) : (
                        <ArrowUp className="size-3" aria-hidden />
                    )}
                    {change > 0 ? '+' : '-'}
                    {format(Math.abs(change))} {label}
                </>
            )}
        </span>
    );
}

/**
 * The smallest "nice" axis maximum (1, 2 or 5 times a power of ten, split
 * into four ticks) that fits the tallest bar.
 */
function niceAxisMaximum(largest: number): number {
    if (largest <= 0) {
        return 4;
    }

    const roughStep = largest / 4;
    const magnitude = 10 ** Math.floor(Math.log10(roughStep));
    const step =
        [1, 2, 5, 10]
            .map((factor) => factor * magnitude)
            .find((candidate) => candidate >= roughStep) ?? 10 * magnitude;

    return Math.max(4, step * 4);
}

export type MonthlyPoint = { month: string; label: string; value: number };

/**
 * One bar per month, oldest first, with the last (current) month in the
 * brand color and the rest hatched. Each column is focusable and shows its
 * value in a tooltip on hover or focus.
 */
export function MonthlyBarChart({
    months,
    describe,
    formatTick = formatCompact,
    ariaLabel,
}: {
    months: MonthlyPoint[];
    /** The tooltip and screen-reader text for one month's value. */
    describe: (value: number) => string;
    formatTick?: (value: number) => string;
    ariaLabel: string;
}) {
    const axisMaximum = niceAxisMaximum(
        Math.max(0, ...months.map((month) => month.value)),
    );
    const ticks = [4, 3, 2, 1, 0].map((index) => (axisMaximum / 4) * index);

    return (
        <div
            className="mt-4 grid flex-1 grid-cols-[auto_minmax(0,1fr)] gap-x-2"
            role="img"
            aria-label={`${ariaLabel}: ${months
                .map((month) => `${month.label} ${describe(month.value)}`)
                .join(', ')}`}
        >
            <div className="relative min-h-36" aria-hidden>
                {ticks.map((tick) => (
                    <span
                        key={tick}
                        className="absolute right-0 -translate-y-1/2 text-[10px] text-muted-foreground tabular-nums"
                        style={{
                            top: `${100 - (tick / axisMaximum) * 100}%`,
                        }}
                    >
                        {formatTick(tick)}
                    </span>
                ))}
            </div>
            <div className="relative min-h-36">
                {ticks.map((tick) => (
                    <div
                        key={tick}
                        aria-hidden
                        className={cn(
                            'absolute inset-x-0 border-t',
                            tick === 0
                                ? 'border-border'
                                : 'border-dashed border-border/70',
                        )}
                        style={{
                            top: `${100 - (tick / axisMaximum) * 100}%`,
                        }}
                    />
                ))}
                <div className="absolute inset-0 flex items-end gap-2">
                    {months.map((month, index) => {
                        const isCurrent = index === months.length - 1;
                        const height = (month.value / axisMaximum) * 100;

                        return (
                            <div
                                key={month.month}
                                tabIndex={0}
                                aria-label={`${month.label}: ${describe(month.value)}`}
                                className="group relative flex h-full flex-1 items-end justify-center rounded-sm outline-none focus-visible:ring-2 focus-visible:ring-ring"
                            >
                                <div
                                    className={cn(
                                        'w-full max-w-8 rounded-t-[4px]',
                                        isCurrent
                                            ? 'bg-primary'
                                            : 'bg-muted-foreground/15 group-hover:bg-muted-foreground/25',
                                    )}
                                    style={{
                                        height: `${height}%`,
                                        minHeight: month.value > 0 ? 4 : 0,
                                        backgroundImage: isCurrent
                                            ? undefined
                                            : 'repeating-linear-gradient(135deg, color-mix(in oklab, var(--muted-foreground) 22%, transparent) 0 1px, transparent 1px 6px)',
                                    }}
                                />
                                {/* Sits on the bar's top; the last columns align it right so it stays inside the card. */}
                                <div
                                    className={cn(
                                        'pointer-events-none absolute z-10 mb-1.5 rounded-md border border-border bg-popover px-2 py-1 text-xs whitespace-nowrap text-popover-foreground opacity-0 shadow-md transition-opacity group-hover:opacity-100 group-focus-visible:opacity-100',
                                        index >= months.length - 2
                                            ? 'right-0'
                                            : 'left-1/2 -translate-x-1/2',
                                    )}
                                    style={{ bottom: `${height}%` }}
                                >
                                    <div className="text-muted-foreground">
                                        {month.label}
                                    </div>
                                    <div className="font-semibold tabular-nums">
                                        {describe(month.value)}
                                    </div>
                                </div>
                            </div>
                        );
                    })}
                </div>
            </div>
            <div />
            <div className="mt-2 flex gap-2" aria-hidden>
                {months.map((month, index) => (
                    <span
                        key={month.month}
                        className={cn(
                            'flex-1 text-center text-[11px]',
                            index === months.length - 1
                                ? 'font-semibold text-foreground'
                                : 'text-muted-foreground',
                        )}
                    >
                        {month.label.slice(0, 3)}
                    </span>
                ))}
            </div>
        </div>
    );
}

const GAUGE_SEGMENTS = 12;
const GAUGE_GAP_DEGREES = 3.5;

/** One annular wedge of the gauge, between two angles in degrees (0 = right). */
function gaugeSegmentPath(startDegrees: number, endDegrees: number): string {
    const [cx, cy, outer, inner] = [100, 100, 92, 60];
    const point = (radius: number, degrees: number) => {
        const radians = (degrees * Math.PI) / 180;

        return `${(cx + radius * Math.cos(radians)).toFixed(2)} ${(cy - radius * Math.sin(radians)).toFixed(2)}`;
    };

    return [
        `M ${point(outer, startDegrees)}`,
        `A ${outer} ${outer} 0 0 1 ${point(outer, endDegrees)}`,
        `L ${point(inner, endDegrees)}`,
        `A ${inner} ${inner} 0 0 0 ${point(inner, startDegrees)}`,
        'Z',
    ].join(' ');
}

/** A half-circle of segments filled left to right up to `percent`. */
export function SegmentedGauge({
    percent,
    caption,
    ariaLabel,
}: {
    percent: number;
    caption: string;
    ariaLabel: string;
}) {
    const sweep = 180 / GAUGE_SEGMENTS;
    const filledSegments = Math.round(
        (Math.min(100, Math.max(0, percent)) / 100) * GAUGE_SEGMENTS,
    );

    return (
        <div className="relative mx-auto mt-3 w-full max-w-60">
            <svg
                viewBox="0 0 200 104"
                className="w-full"
                role="img"
                aria-label={ariaLabel}
            >
                {Array.from({ length: GAUGE_SEGMENTS }, (_, index) => {
                    const start = 180 - index * sweep - GAUGE_GAP_DEGREES / 2;
                    const end = start - sweep + GAUGE_GAP_DEGREES;
                    const isFilled = index < filledSegments;

                    return (
                        <path
                            key={index}
                            d={gaugeSegmentPath(start, end)}
                            strokeWidth={4}
                            strokeLinejoin="round"
                            className={
                                isFilled
                                    ? 'fill-accent stroke-accent'
                                    : 'fill-muted stroke-muted'
                            }
                            style={
                                isFilled
                                    ? {
                                          opacity:
                                              1 -
                                              (index /
                                                  Math.max(1, filledSegments)) *
                                                  0.45,
                                      }
                                    : undefined
                            }
                        />
                    );
                })}
            </svg>
            <div className="absolute inset-x-0 bottom-0 text-center">
                <p className="text-3xl font-semibold tracking-tight tabular-nums">
                    {percent}%
                </p>
                <p className="text-xs text-muted-foreground">{caption}</p>
            </div>
        </div>
    );
}

export function MiniStat({
    icon: Icon,
    label,
    value,
    exactValue,
    note,
    warn = false,
}: {
    icon: LucideIcon;
    label: string;
    value: ReactNode;
    /** The unabbreviated figure when `value` is shortened (e.g. "Rs. 37k"). */
    exactValue?: string;
    note?: string;
    warn?: boolean;
}) {
    return (
        // Placed 13px from the stat card's edge (see the -mx-2 -mb-2 row that
        // holds them), so its corners follow the card's: radius minus 13px.
        <div className="min-w-0 rounded-[calc(var(--radius-2xl)-13px)] bg-muted/60 p-3">
            <span className="grid size-7 place-items-center rounded-full border border-border bg-card">
                <Icon className="size-3.5" aria-hidden />
            </span>
            <p className="mt-2 text-xs text-muted-foreground">{label}</p>
            <p
                className="truncate text-xl font-semibold tabular-nums"
                title={exactValue}
            >
                {exactValue ? (
                    <>
                        <span aria-hidden>{value}</span>
                        <span className="sr-only">{exactValue}</span>
                    </>
                ) : (
                    value
                )}
            </p>
            {note && (
                <span
                    className={cn(
                        'mt-1 inline-flex max-w-full truncate rounded-full px-1.5 py-0.5 text-[10px] font-medium',
                        warn
                            ? 'bg-warning-surface text-warning'
                            : 'bg-accent-surface text-accent-strong',
                    )}
                >
                    {note}
                </span>
            )}
        </div>
    );
}
