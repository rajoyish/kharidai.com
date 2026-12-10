import { Link } from '@inertiajs/react';
import {
    ArrowUpRight,
    Eye,
    HandCoins,
    HandHeart,
    ReceiptText,
    Users,
} from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import type { ReactNode } from 'react';
import { OrderPipeline } from '@/components/dashboard/order-pipeline';
import { RevenueChart } from '@/components/dashboard/revenue-chart';
import type { RevenueMonth } from '@/components/dashboard/revenue-chart';
import { PagePanel } from '@/components/page-panel';
import { SeoHead } from '@/components/seo-head';
import {
    ChangePill,
    formatCompact,
    formatCount,
    STAT_CARD_CLASSES,
} from '@/components/stats/stat-cards';
import {
    ApprovalStatusBadge,
    OrderStatusBadge,
} from '@/components/status-badge';
import { Button } from '@/components/ui/button';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { formatNpr } from '@/lib/currency';
import { cn } from '@/lib/utils';
import { dashboard } from '@/routes/admin';
import {
    index as adminOrdersIndex,
    show as showAdminOrder,
} from '@/routes/admin/orders';
import { index as adminTithesIndex } from '@/routes/admin/tithes';
import { index as adminUsersIndex } from '@/routes/admin/users';

type Order = {
    id: number;
    /** The order's URL key; the id is never used in links. */
    uuid: string;
    order_number: string;
    total_amount: string;
    status: string;
    profit: number;
    created_at: string;
    user: {
        name: string;
        email: string;
    };
    payment_receipt: {
        status: string;
    } | null;
};

type DashboardStats = {
    total_sales_npr: number;
    total_profit_npr: number;
    total_orders: number;
    completed_orders: number;
    todays_orders: number;
    pending_orders: number;
    delivering_orders: number;
    total_users: number;
    new_users_this_month: number;
    total_tithes_collected_npr: number;
    pending_tithes_npr: number;
    /** Completed sales and profit per month, oldest first, ending with this month. */
    sales_by_month: RevenueMonth[];
};

/** "Rs. 12K" where the full amount would crowd a pill. */
const formatCompactNpr = (value: number) => `Rs. ${formatCompact(value)}`;

function DetailsLink({ href, label }: { href: string; label: string }) {
    return (
        <Link
            href={href}
            className="inline-flex shrink-0 items-center gap-0.5 text-xs font-medium text-muted-foreground hover:text-primary"
            aria-label={label}
        >
            Details
            <ArrowUpRight className="size-3.5" aria-hidden />
        </Link>
    );
}

/**
 * A compact horizontal figure for the strip under the charts: a tinted icon,
 * the label over the value, and an optional line of context or link.
 */
function StripStat({
    icon: Icon,
    label,
    value,
    note,
    action,
}: {
    icon: LucideIcon;
    label: string;
    value: string;
    note?: ReactNode;
    action?: ReactNode;
}) {
    return (
        <section
            className={cn(
                STAT_CARD_CLASSES,
                'flex min-w-0 items-center gap-3 p-4',
            )}
        >
            <span className="grid size-10 shrink-0 place-items-center rounded-xl bg-primary-surface text-primary-text">
                <Icon className="size-5" aria-hidden />
            </span>
            <div className="min-w-0 flex-1">
                <div className="flex items-center justify-between gap-2">
                    <h3 className="truncate text-xs text-muted-foreground">
                        {label}
                    </h3>
                    {action}
                </div>
                <p
                    className="truncate text-lg font-semibold tabular-nums"
                    title={value}
                >
                    {value}
                </p>
                {note && (
                    <div className="truncate text-xs text-muted-foreground">
                        {note}
                    </div>
                )}
            </div>
        </section>
    );
}

export default function Dashboard({
    recentOrders = [],
    stats,
}: {
    recentOrders?: Order[];
    stats: DashboardStats;
}) {
    const months = stats.sales_by_month;
    const salesThisMonth = months.at(-1)?.sales ?? 0;
    const salesLastMonth = months.at(-2)?.sales ?? 0;
    const profitMargin =
        stats.total_sales_npr > 0
            ? Math.round((stats.total_profit_npr / stats.total_sales_npr) * 100)
            : 0;
    const averageOrder =
        stats.completed_orders > 0
            ? stats.total_sales_npr / stats.completed_orders
            : 0;

    return (
        <>
            <SeoHead title="Admin Dashboard" />

            <PagePanel title="Admin Dashboard" variant="transparent">
                <div className="mb-4 grid gap-4 lg:grid-cols-[minmax(0,2fr)_minmax(0,1fr)]">
                    <section className={cn(STAT_CARD_CLASSES, 'p-5 sm:p-6')}>
                        <div className="mb-5 flex flex-wrap items-end justify-between gap-x-8 gap-y-4">
                            <div>
                                <h3 className="text-sm text-muted-foreground">
                                    Total sales · completed orders
                                </h3>
                                <p className="mt-1 text-3xl font-semibold tracking-tight tabular-nums sm:text-4xl">
                                    {formatNpr(stats.total_sales_npr)}
                                </p>
                            </div>
                            <dl className="flex flex-wrap gap-x-8 gap-y-3 text-sm">
                                <div>
                                    <dt className="text-xs text-muted-foreground">
                                        Profit
                                    </dt>
                                    <dd className="font-semibold tabular-nums">
                                        {formatNpr(stats.total_profit_npr)}{' '}
                                        <span className="text-xs font-normal text-muted-foreground">
                                            {profitMargin}% margin
                                        </span>
                                    </dd>
                                </div>
                                <div>
                                    <dt className="text-xs text-muted-foreground">
                                        This month
                                    </dt>
                                    <dd className="flex items-center gap-2 font-semibold tabular-nums">
                                        {formatNpr(salesThisMonth)}
                                        <ChangePill
                                            change={
                                                salesThisMonth - salesLastMonth
                                            }
                                            label="vs last month"
                                            format={formatCompactNpr}
                                        />
                                    </dd>
                                </div>
                            </dl>
                        </div>
                        <RevenueChart months={months} />
                    </section>

                    <section
                        className={cn(
                            STAT_CARD_CLASSES,
                            'flex flex-col p-5 sm:p-6',
                        )}
                    >
                        <div className="flex items-start justify-between gap-3">
                            <div>
                                <h3 className="text-sm text-muted-foreground">
                                    Order pipeline
                                </h3>
                                <p className="mt-1 text-3xl font-semibold tracking-tight tabular-nums">
                                    {formatCount(stats.total_orders)}
                                    <span className="ml-1.5 text-sm font-normal text-muted-foreground">
                                        orders
                                    </span>
                                </p>
                            </div>
                            <DetailsLink
                                href={adminOrdersIndex().url}
                                label="View all orders"
                            />
                        </div>
                        <p className="mt-1 mb-4 text-xs text-muted-foreground">
                            {formatCount(stats.todays_orders)} placed today
                        </p>
                        <OrderPipeline
                            pending={stats.pending_orders}
                            delivering={stats.delivering_orders}
                            completed={stats.completed_orders}
                        />
                    </section>
                </div>

                <div className="mb-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                    <StripStat
                        icon={Users}
                        label="Customers"
                        value={formatCount(stats.total_users)}
                        note={`+${formatCount(stats.new_users_this_month)} this month`}
                        action={
                            <DetailsLink
                                href={adminUsersIndex().url}
                                label="View all customers"
                            />
                        }
                    />
                    <StripStat
                        icon={ReceiptText}
                        label="Average order"
                        value={formatNpr(averageOrder)}
                        note="Per completed order"
                    />
                    <StripStat
                        icon={HandHeart}
                        label="Tithes paid"
                        value={formatNpr(stats.total_tithes_collected_npr)}
                        note="All time"
                    />
                    <StripStat
                        icon={HandCoins}
                        label="Tithes pending"
                        value={formatNpr(stats.pending_tithes_npr)}
                        note={
                            stats.pending_tithes_npr > 0
                                ? 'Still to pay'
                                : 'Nothing owed'
                        }
                        action={
                            <DetailsLink
                                href={adminTithesIndex().url}
                                label="Manage tithes"
                            />
                        }
                    />
                </div>

                <RecentOrders orders={recentOrders} />
            </PagePanel>
        </>
    );
}

function RecentOrders({ orders }: { orders: Order[] }): ReactNode {
    return (
        <section>
            <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
                <h2 className="text-base font-semibold">Recent orders</h2>
                <div className="flex items-center gap-2">
                    <Button variant="outline" size="sm" asChild>
                        <Link href={adminTithesIndex()}>Manage tithes</Link>
                    </Button>
                    <Button variant="outline" size="sm" asChild>
                        <Link href={adminOrdersIndex()}>View all orders</Link>
                    </Button>
                </div>
            </div>
            <Table>
                <TableHeader>
                    <TableRow>
                        <TableHead>Order #</TableHead>
                        <TableHead>Customer</TableHead>
                        <TableHead>Date</TableHead>
                        <TableHead>Amount</TableHead>
                        <TableHead>Profit</TableHead>
                        <TableHead>Status</TableHead>
                        <TableHead>Receipt</TableHead>
                        <TableHead className="text-right">Actions</TableHead>
                    </TableRow>
                </TableHeader>
                <TableBody>
                    {orders.map((order) => (
                        <TableRow key={order.id}>
                            <TableCell className="font-medium text-primary">
                                <Link href={showAdminOrder.url(order.uuid)}>
                                    {order.order_number}
                                </Link>
                            </TableCell>
                            <TableCell>
                                <div className="font-medium">
                                    {order.user.name}
                                </div>
                                <div className="text-xs text-muted-foreground">
                                    {order.user.email}
                                </div>
                            </TableCell>
                            <TableCell className="whitespace-nowrap">
                                {new Date(
                                    order.created_at,
                                ).toLocaleDateString()}
                            </TableCell>
                            <TableCell className="font-semibold tabular-nums">
                                {formatNpr(order.total_amount)}
                            </TableCell>
                            <TableCell className="font-medium text-success tabular-nums">
                                {order.status === 'completed' ? (
                                    formatNpr(order.profit)
                                ) : (
                                    <span className="text-muted-foreground">
                                        —
                                    </span>
                                )}
                            </TableCell>
                            <TableCell>
                                <OrderStatusBadge status={order.status} />
                            </TableCell>
                            <TableCell>
                                {order.payment_receipt ? (
                                    <ApprovalStatusBadge
                                        status={order.payment_receipt.status}
                                    />
                                ) : (
                                    <span className="text-xs text-muted-foreground italic">
                                        Missing
                                    </span>
                                )}
                            </TableCell>
                            <TableCell className="flex justify-end gap-2">
                                <Button variant="ghost" size="sm" asChild>
                                    <Link href={showAdminOrder.url(order.uuid)}>
                                        <Eye className="size-4" />
                                        View
                                    </Link>
                                </Button>
                            </TableCell>
                        </TableRow>
                    ))}
                    {orders.length === 0 && (
                        <TableRow>
                            <TableCell
                                colSpan={8}
                                className="h-24 text-center text-muted-foreground"
                            >
                                No recent orders found.
                            </TableCell>
                        </TableRow>
                    )}
                </TableBody>
            </Table>
        </section>
    );
}

Dashboard.layout = {
    breadcrumbs: [{ title: 'Admin Dashboard', href: dashboard().url }],
};
