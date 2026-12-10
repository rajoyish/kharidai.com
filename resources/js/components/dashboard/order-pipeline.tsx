import { CircleCheck, Clock, Truck } from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { formatCount } from '@/components/stats/stat-cards';

type Stage = {
    key: string;
    label: string;
    hint: string;
    count: number;
    icon: LucideIcon;
    /** Status colors: each stage also carries an icon and label, never color alone. */
    barClass: string;
    iconClass: string;
};

/**
 * Every order split by where it stands, as one stacked bar and a row per
 * stage with its count and share.
 */
export function OrderPipeline({
    pending,
    delivering,
    completed,
}: {
    pending: number;
    delivering: number;
    completed: number;
}) {
    const stages: Stage[] = [
        {
            key: 'pending',
            label: 'Pending',
            hint: 'Awaiting payment review',
            count: pending,
            icon: Clock,
            barClass: 'bg-warning',
            iconClass: 'bg-warning-surface text-warning',
        },
        {
            key: 'delivering',
            label: 'Delivering',
            hint: 'Paid, on its way',
            count: delivering,
            icon: Truck,
            barClass: 'bg-primary',
            iconClass: 'bg-primary-surface text-primary-text',
        },
        {
            key: 'completed',
            label: 'Completed',
            hint: 'Delivered and closed',
            count: completed,
            icon: CircleCheck,
            barClass: 'bg-success',
            iconClass: 'bg-success-surface text-success',
        },
    ];
    const total = pending + delivering + completed;
    const share = (count: number) =>
        total > 0 ? Math.round((count / total) * 100) : 0;

    return (
        <div>
            <div
                className="flex h-3 gap-0.5 overflow-hidden rounded-full bg-muted"
                role="img"
                aria-label={stages
                    .map((stage) => `${stage.label} ${stage.count}`)
                    .join(', ')}
            >
                {stages
                    .filter((stage) => stage.count > 0)
                    .map((stage) => (
                        <div
                            key={stage.key}
                            className={stage.barClass}
                            style={{ width: `${(stage.count / total) * 100}%` }}
                        />
                    ))}
            </div>

            <ul className="mt-4 divide-y divide-border">
                {stages.map((stage) => (
                    <li
                        key={stage.key}
                        className="flex items-center gap-3 py-2.5"
                    >
                        <span
                            className={`grid size-8 shrink-0 place-items-center rounded-lg ${stage.iconClass}`}
                        >
                            <stage.icon className="size-4" aria-hidden />
                        </span>
                        <div className="min-w-0 flex-1">
                            <p className="text-sm font-medium">{stage.label}</p>
                            <p className="truncate text-xs text-muted-foreground">
                                {stage.hint}
                            </p>
                        </div>
                        <div className="text-right">
                            <p className="text-sm font-semibold tabular-nums">
                                {formatCount(stage.count)}
                            </p>
                            <p className="text-xs text-muted-foreground tabular-nums">
                                {share(stage.count)}%
                            </p>
                        </div>
                    </li>
                ))}
            </ul>
        </div>
    );
}
