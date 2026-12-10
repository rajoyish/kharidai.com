import { useId, useState } from 'react';
import { formatCompact } from '@/components/stats/stat-cards';
import { formatNpr } from '@/lib/currency';
import { cn } from '@/lib/utils';

export type RevenueMonth = {
    month: string;
    label: string;
    sales: number;
    profit: number;
};

const SERIES = [
    { key: 'sales', label: 'Sales', color: 'var(--primary)' },
    { key: 'profit', label: 'Profit', color: 'var(--chart-2)' },
] as const;

/**
 * Ticks at a "nice" step (1, 2, 2.5 or 5 times a power of ten) that span every
 * value in four to six steps, reaching below zero only when a month made a
 * loss. Allowing up to six steps keeps one small loss from doubling the scale.
 */
function niceTicks(values: number[]): number[] {
    const largest = Math.max(0, ...values);
    const smallest = Math.min(0, ...values);
    const range = largest - smallest;

    if (range <= 0) {
        return [0, 1, 2, 3, 4];
    }

    const magnitude = 10 ** Math.floor(Math.log10(range / 6));

    for (const factor of [1, 2, 2.5, 5, 10, 20]) {
        const step = factor * magnitude;
        const min = Math.floor(smallest / step) * step;
        const steps = Math.max(4, Math.ceil((largest - min) / step));

        if (steps <= 6) {
            return Array.from(
                { length: steps + 1 },
                (_, index) => min + step * index,
            );
        }
    }

    return [0, largest];
}

/**
 * Monthly sales and profit as two lines on one rupee axis, with a shaded
 * area under sales. Hovering or focusing a month draws a crosshair and a
 * tooltip with both figures.
 */
export function RevenueChart({ months }: { months: RevenueMonth[] }) {
    const [activeIndex, setActiveIndex] = useState<number | null>(null);
    const fillId = useId();
    const ticks = niceTicks(
        months.flatMap((month) => [month.sales, month.profit]),
    );
    const min = ticks[0];
    const max = ticks[ticks.length - 1];
    const lastIndex = Math.max(1, months.length - 1);
    const x = (index: number) => (index / lastIndex) * 100;
    const y = (value: number) => 100 - ((value - min) / (max - min)) * 100;
    const linePath = (key: 'sales' | 'profit') =>
        months
            .map(
                (month, index) =>
                    `${index === 0 ? 'M' : 'L'} ${x(index)} ${y(month[key])}`,
            )
            .join(' ');
    const active = activeIndex === null ? null : months[activeIndex];

    return (
        <div>
            <ul className="mb-3 flex items-center gap-4 text-xs text-muted-foreground">
                {SERIES.map((series) => (
                    <li
                        key={series.key}
                        className="inline-flex items-center gap-1.5"
                    >
                        <span
                            className="h-0.5 w-4 rounded-full"
                            style={{ backgroundColor: series.color }}
                            aria-hidden
                        />
                        {series.label}
                    </li>
                ))}
            </ul>

            <div
                className="grid grid-cols-[auto_minmax(0,1fr)] gap-x-2"
                role="img"
                aria-label={`Completed sales and profit per month: ${months
                    .map(
                        (month) =>
                            `${month.label} sales ${formatNpr(month.sales)}, profit ${formatNpr(month.profit)}`,
                    )
                    .join('; ')}`}
            >
                <div className="relative h-52" aria-hidden>
                    {ticks.map((tick) => (
                        <span
                            key={tick}
                            className="absolute right-0 -translate-y-1/2 text-[10px] text-muted-foreground tabular-nums"
                            style={{ top: `${y(tick)}%` }}
                        >
                            {formatCompact(tick)}
                        </span>
                    ))}
                </div>

                <div
                    className="relative h-52"
                    onMouseLeave={() => setActiveIndex(null)}
                >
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
                            style={{ top: `${y(tick)}%` }}
                        />
                    ))}

                    <svg
                        viewBox="0 0 100 100"
                        preserveAspectRatio="none"
                        className="absolute inset-0 size-full overflow-visible"
                        aria-hidden
                    >
                        <defs>
                            <linearGradient
                                id={fillId}
                                x1="0"
                                y1="0"
                                x2="0"
                                y2="1"
                            >
                                <stop
                                    offset="0%"
                                    style={{
                                        stopColor: 'var(--primary)',
                                        stopOpacity: 0.22,
                                    }}
                                />
                                <stop
                                    offset="100%"
                                    style={{
                                        stopColor: 'var(--primary)',
                                        stopOpacity: 0,
                                    }}
                                />
                            </linearGradient>
                        </defs>
                        <path
                            d={`${linePath('sales')} L 100 ${y(Math.max(min, 0))} L 0 ${y(Math.max(min, 0))} Z`}
                            fill={`url(#${fillId})`}
                        />
                        {SERIES.map((series) => (
                            <path
                                key={series.key}
                                d={linePath(series.key)}
                                fill="none"
                                stroke={series.color}
                                strokeWidth={2}
                                strokeLinejoin="round"
                                strokeLinecap="round"
                                vectorEffect="non-scaling-stroke"
                            />
                        ))}
                    </svg>

                    {active && activeIndex !== null && (
                        <>
                            <div
                                aria-hidden
                                className="pointer-events-none absolute inset-y-0 border-l border-foreground/25"
                                style={{ left: `${x(activeIndex)}%` }}
                            />
                            {SERIES.map((series) => (
                                <span
                                    key={series.key}
                                    aria-hidden
                                    className="pointer-events-none absolute size-2.5 -translate-x-1/2 -translate-y-1/2 rounded-full border-2 border-card"
                                    style={{
                                        left: `${x(activeIndex)}%`,
                                        top: `${y(active[series.key])}%`,
                                        backgroundColor: series.color,
                                    }}
                                />
                            ))}
                            <div
                                className={cn(
                                    'pointer-events-none absolute top-0 z-10 rounded-md border border-border bg-popover px-2.5 py-1.5 text-xs whitespace-nowrap text-popover-foreground shadow-md',
                                    activeIndex > months.length / 2
                                        ? '-translate-x-[calc(100%+10px)]'
                                        : 'translate-x-2.5',
                                )}
                                style={{ left: `${x(activeIndex)}%` }}
                            >
                                <div className="mb-1 text-muted-foreground">
                                    {active.label}
                                </div>
                                {SERIES.map((series) => (
                                    <div
                                        key={series.key}
                                        className="flex items-center gap-1.5"
                                    >
                                        <span
                                            className="size-2 rounded-full"
                                            style={{
                                                backgroundColor: series.color,
                                            }}
                                            aria-hidden
                                        />
                                        <span className="text-muted-foreground">
                                            {series.label}
                                        </span>
                                        <span className="ml-auto pl-3 font-semibold tabular-nums">
                                            {formatNpr(active[series.key])}
                                        </span>
                                    </div>
                                ))}
                            </div>
                        </>
                    )}

                    {/* One hit zone per month, wider than the point, centred on it. */}
                    {months.map((month, index) => (
                        <div
                            key={month.month}
                            tabIndex={0}
                            aria-label={`${month.label}: sales ${formatNpr(month.sales)}, profit ${formatNpr(month.profit)}`}
                            className="absolute inset-y-0 rounded-sm outline-none focus-visible:ring-2 focus-visible:ring-ring"
                            style={{
                                left: `${Math.max(0, x(index) - 50 / lastIndex)}%`,
                                width: `${(index === 0 || index === lastIndex ? 50 : 100) / lastIndex}%`,
                            }}
                            onMouseEnter={() => setActiveIndex(index)}
                            onFocus={() => setActiveIndex(index)}
                            onBlur={() => setActiveIndex(null)}
                        />
                    ))}
                </div>

                <div />
                <div className="relative mt-2 h-4" aria-hidden>
                    {months.map((month, index) => (
                        <span
                            key={month.month}
                            className={cn(
                                'absolute text-[11px] whitespace-nowrap',
                                index === 0
                                    ? 'translate-x-0'
                                    : index === lastIndex
                                      ? '-translate-x-full'
                                      : '-translate-x-1/2',
                                index === months.length - 1
                                    ? 'font-semibold text-foreground'
                                    : 'text-muted-foreground',
                            )}
                            style={{ left: `${x(index)}%` }}
                        >
                            {month.label.slice(0, 3)}
                        </span>
                    ))}
                </div>
            </div>
        </div>
    );
}
