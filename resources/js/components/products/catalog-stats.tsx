import {
    EyeOff,
    FolderX,
    Layers,
    Package,
    PackageX,
    Store,
} from 'lucide-react';
import {
    ChangePill,
    formatCount,
    KpiCard,
    MiniStat,
    MonthlyBarChart,
    SegmentedGauge,
    STAT_CARD_CLASSES,
    Trend,
} from '@/components/stats/stat-cards';
import { cn } from '@/lib/utils';

export type CatalogStats = {
    total: number;
    listed: number;
    out_of_stock: number;
    hidden: number;
    uncategorized: number;
    variants: number;
    /** Oldest first, ending with the current month. */
    added_by_month: { month: string; label: string; count: number }[];
};

/**
 * The catalog overview above the admin product list: four headline counts, a
 * chart of products added per month, and the share of the catalog that is
 * live on the storefront. Every figure follows the selected product type.
 */
export function CatalogStatsOverview({ stats }: { stats: CatalogStats }) {
    const months = stats.added_by_month.map((month) => ({
        month: month.month,
        label: month.label,
        value: month.count,
    }));
    const addedThisMonth = months.at(-1)?.value ?? 0;
    const addedLastMonth = months.at(-2)?.value ?? 0;
    const addedInSpan = months.reduce((sum, month) => sum + month.value, 0);
    const listedShare =
        stats.total > 0 ? Math.round((stats.listed / stats.total) * 100) : 0;

    return (
        <div className="mb-4 grid gap-4 md:grid-cols-2 xl:grid-cols-[minmax(0,5fr)_minmax(0,4.2fr)_minmax(0,3.2fr)]">
            <div className="grid grid-cols-2 gap-4 md:col-span-2 xl:col-span-1">
                <KpiCard
                    title="Products"
                    icon={Package}
                    value={formatCount(stats.total)}
                    footer={
                        <Trend
                            change={addedThisMonth}
                            suffix="added this month"
                        />
                    }
                />
                <KpiCard
                    title="Listed"
                    icon={Store}
                    value={formatCount(stats.listed)}
                    footer={`${listedShare}% of the catalog`}
                />
                <KpiCard
                    title="Out of stock"
                    icon={PackageX}
                    value={formatCount(stats.out_of_stock)}
                    footer={
                        stats.out_of_stock > 0 ? (
                            <span className="font-medium text-warning">
                                Product or all variants out
                            </span>
                        ) : (
                            'Everything is in stock'
                        )
                    }
                />
                <KpiCard
                    title="Hidden"
                    icon={EyeOff}
                    value={formatCount(stats.hidden)}
                    footer="Switched off the storefront"
                />
            </div>

            <section className={cn(STAT_CARD_CLASSES, 'flex flex-col p-5')}>
                <h3 className="text-base font-semibold">Products added</h3>
                <div className="mt-2 flex flex-wrap items-center gap-2">
                    <p className="text-3xl font-semibold tracking-tight tabular-nums sm:text-4xl">
                        {formatCount(addedThisMonth)}
                    </p>
                    <ChangePill
                        change={addedThisMonth - addedLastMonth}
                        label="vs last month"
                    />
                </div>
                <p className="mt-1 text-xs text-muted-foreground">
                    This month · {formatCount(addedInSpan)} in the last{' '}
                    {months.length} months
                </p>
                <MonthlyBarChart
                    months={months}
                    describe={(value) => `${formatCount(value)} added`}
                    formatTick={formatCount}
                    ariaLabel="Products added per month"
                />
            </section>

            <section className={cn(STAT_CARD_CLASSES, 'flex flex-col p-5')}>
                <h3 className="text-base font-semibold">Listed share</h3>
                <SegmentedGauge
                    percent={listedShare}
                    caption={`${formatCount(stats.listed)} of ${formatCount(stats.total)} live`}
                    ariaLabel={`${listedShare}% of products are listed: ${stats.listed} of ${stats.total}`}
                />
                <div className="-mx-2 mt-auto -mb-2 grid grid-cols-2 gap-3 pt-4">
                    <MiniStat
                        icon={Layers}
                        label="Variants"
                        value={formatCount(stats.variants)}
                        note={
                            stats.total > 0
                                ? `${(stats.variants / stats.total).toFixed(1)} per product`
                                : undefined
                        }
                    />
                    <MiniStat
                        icon={FolderX}
                        label="Uncategorized"
                        value={formatCount(stats.uncategorized)}
                        note={
                            stats.uncategorized > 0
                                ? 'Needs a category'
                                : 'All filed'
                        }
                        warn={stats.uncategorized > 0}
                    />
                </div>
            </section>
        </div>
    );
}
