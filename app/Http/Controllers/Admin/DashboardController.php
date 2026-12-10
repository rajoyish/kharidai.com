<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\MonthlyTithe;
use App\Models\Order;
use App\Models\User;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    /**
     * How many months, the current one included, the sales chart covers.
     */
    private const int SALES_CHART_MONTHS = 8;

    public function index(): Response
    {
        $recentOrders = Order::with(['user', 'paymentReceipt', 'items.serviceEngagements'])
            ->latest()
            ->take(5)
            ->get()
            ->each->append('profit');

        // Sales and profit both hinge on per-item invoice data that SQL cannot sum
        // for us, so the orders are walked in chunks rather than hydrated all at
        // once — memory stays flat as the order history grows.
        $totalProfitNpr = 0.0;
        $totalSalesNpr = 0.0;

        $firstChartMonth = now()->startOfMonth()->subMonths(self::SALES_CHART_MONTHS - 1);
        $salesByMonth = [];

        Order::query()
            ->completed()
            ->with('items.serviceEngagements')
            ->lazy()
            ->each(function (Order $order) use (&$totalProfitNpr, &$totalSalesNpr, &$salesByMonth, $firstChartMonth): void {
                $saleNpr = $order->displayTotalNpr() - $order->refundedNpr();

                $totalProfitNpr += $order->profit;
                $totalSalesNpr += $saleNpr;

                if ($order->created_at?->gte($firstChartMonth)) {
                    $month = $order->created_at->format('Y-m');
                    $salesByMonth[$month]['sales'] = ($salesByMonth[$month]['sales'] ?? 0.0) + $saleNpr;
                    $salesByMonth[$month]['profit'] = ($salesByMonth[$month]['profit'] ?? 0.0) + $order->profit;
                }
            });

        $monthlyTithes = MonthlyTithe::query()->get();

        $stats = [
            'total_sales_npr' => round($totalSalesNpr, 2),
            'total_profit_npr' => round($totalProfitNpr, 2),
            'total_orders' => Order::count(),
            'completed_orders' => Order::query()->completed()->count(),
            'todays_orders' => Order::whereDate('created_at', today())->count(),
            'pending_orders' => Order::where('status', 'pending')->count(),
            'delivering_orders' => Order::where('status', 'delivering')->count(),
            'total_users' => User::count(),
            'new_users_this_month' => User::where('created_at', '>=', now()->startOfMonth())->count(),
            'sales_by_month' => collect(range(0, self::SALES_CHART_MONTHS - 1))
                ->map(function (int $offset) use ($firstChartMonth, $salesByMonth): array {
                    $month = $firstChartMonth->copy()->addMonths($offset);

                    $totals = $salesByMonth[$month->format('Y-m')] ?? [];

                    return [
                        'month' => $month->format('Y-m'),
                        'label' => $month->format('M Y'),
                        'sales' => round($totals['sales'] ?? 0.0, 2),
                        'profit' => round($totals['profit'] ?? 0.0, 2),
                    ];
                })
                ->all(),
            'total_tithes_collected_npr' => round($monthlyTithes
                ->filter(fn (MonthlyTithe $monthlyTithe): bool => $monthlyTithe->is_paid)
                ->sum(fn (MonthlyTithe $monthlyTithe): float => $monthlyTithe->total_amount), 2),
            'pending_tithes_npr' => round($monthlyTithes
                ->reject(fn (MonthlyTithe $monthlyTithe): bool => $monthlyTithe->is_paid)
                ->sum(fn (MonthlyTithe $monthlyTithe): float => $monthlyTithe->total_amount), 2),
        ];

        return Inertia::render('Admin/Dashboard', [
            'recentOrders' => $recentOrders,
            'stats' => $stats,
        ]);
    }
}
