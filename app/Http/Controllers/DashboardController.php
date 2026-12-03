<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleDetail;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class DashboardController extends Controller
{
    /**
     * Resolve date range filters cleanly.
     */
    protected function resolveDateRange(Request $request): array
    {
        $today = Carbon::today();
        $yesterday = Carbon::yesterday();

        $period = $request->input('period', '7days');
        $customStart = $request->input('start_date');
        $customEnd = $request->input('end_date');

        switch ($period) {
            case 'today':
                $startDate = $today->copy()->startOfDay();
                $endDate = $today->copy()->endOfDay();
                $periodLabel = 'Today (' . $today->format('M j, Y') . ')';
                break;

            case 'yesterday':
                $startDate = $yesterday->copy()->startOfDay();
                $endDate = $yesterday->copy()->endOfDay();
                $periodLabel = 'Yesterday (' . $yesterday->format('M j, Y') . ')';
                break;

            case 'this_month':
                $startDate = Carbon::now()->startOfMonth();
                $endDate = Carbon::now()->endOfMonth();
                $periodLabel = 'This Month (' . Carbon::now()->format('F Y') . ')';
                break;

            case 'last_month':
                $startDate = Carbon::now()->subMonth()->startOfMonth();
                $endDate = Carbon::now()->subMonth()->endOfMonth();
                $periodLabel = 'Last Month (' . Carbon::now()->subMonth()->format('F Y') . ')';
                break;

            case 'custom':
                $startDate = $customStart ? Carbon::parse($customStart)->startOfDay() : Carbon::now()->subDays(29)->startOfDay();
                $endDate = $customEnd ? Carbon::parse($customEnd)->endOfDay() : Carbon::now()->endOfDay();
                if ($startDate->gt($endDate)) {
                    $tmp = $startDate;
                    $startDate = $endDate->copy()->startOfDay();
                    $endDate = $tmp->copy()->endOfDay();
                }
                $periodLabel = 'Custom (' . $startDate->format('M j, Y') . ' - ' . $endDate->format('M j, Y') . ')';
                break;

            case '7days':
            default:
                $period = '7days';
                $startDate = Carbon::now()->subDays(6)->startOfDay();
                $endDate = Carbon::now()->endOfDay();
                $periodLabel = 'Last 7 Days (' . $startDate->format('M j') . ' - ' . $endDate->format('M j') . ')';
                break;
        }

        return [$period, $startDate, $endDate, $periodLabel, $today, $yesterday];
    }

    /**
     * Get base completed revenue query scoped by cashier if applicable.
     */
    protected function getCompletedBase($user)
    {
        $completedBase = Sale::completedRevenue();
        if ($user && $user->role === 'cashier') {
            $completedBase->where('user_id', $user->id);
        }
        return $completedBase;
    }

    /**
     * Display the polished, role-aware skincare management dashboard.
     */
    public function index(Request $request): View
    {
        $user = Auth::user();
        $isCashier = $user->role === 'cashier';
        $isAdmin = $user->isAdmin();
        $isManager = $user->isManager();

        [$period, $startDate, $endDate, $periodLabel, $today, $yesterday] = $this->resolveDateRange($request);

        $completedBase = $this->getCompletedBase($user);

        $v = (int) Cache::get('dashboard_metrics_version', 1);
        $cacheKey = "dashboard_metrics_v{$v}_{$user->id}_{$user->role}_{$period}_{$startDate->toDateString()}_{$endDate->toDateString()}";

        $metrics = Cache::remember($cacheKey, 600, function () use (
            $completedBase, $today, $yesterday, $startDate, $endDate, $isCashier, $isAdmin, $isManager, $user
        ) {
            // ── 2. KPI 1: Today's Sales & Trend vs Yesterday ──
            $todayRow = (clone $completedBase)->whereDate('created_at', $today)
                ->selectRaw('COUNT(*) as count, COALESCE(SUM(final_total), 0) as total')
                ->first();
            $todaySalesTotal = (float) ($todayRow->total ?? 0.00);
            $todaySalesCount = (int) ($todayRow->count ?? 0);

            $yesterdaySalesTotal = (float) (clone $completedBase)->whereDate('created_at', $yesterday)->sum('final_total');

            $todayTrend = null;
            $todayTrendUp = true;
            if ($yesterdaySalesTotal > 0) {
                $diff = $todaySalesTotal - $yesterdaySalesTotal;
                $percent = round(($diff / $yesterdaySalesTotal) * 100, 1);
                $todayTrend = ($percent >= 0 ? '+' : '') . $percent . '% vs yesterday';
                $todayTrendUp = $percent >= 0;
            } elseif ($todaySalesTotal > 0 && $yesterdaySalesTotal == 0) {
                $todayTrend = '+$' . number_format($todaySalesTotal, 2) . ' vs yesterday';
                $todayTrendUp = true;
            }

            // ── 3. KPI 2: Monthly Revenue & Trend vs Previous Month ──
            $thisMonthStart = Carbon::now()->startOfMonth();
            $thisMonthEnd = Carbon::now()->endOfMonth();
            $lastMonthStart = Carbon::now()->subMonth()->startOfMonth();
            $lastMonthEnd = Carbon::now()->subMonth()->endOfMonth();

            $monthlyRevenue = (float) (clone $completedBase)
                ->whereBetween('created_at', [$thisMonthStart, $thisMonthEnd])
                ->sum('final_total');

            $lastMonthRevenue = (float) (clone $completedBase)
                ->whereBetween('created_at', [$lastMonthStart, $lastMonthEnd])
                ->sum('final_total');

            $monthlyTrend = null;
            $monthlyTrendUp = true;
            if ($lastMonthRevenue > 0) {
                $diffMonth = $monthlyRevenue - $lastMonthRevenue;
                $percentMonth = round(($diffMonth / $lastMonthRevenue) * 100, 1);
                $monthlyTrend = ($percentMonth >= 0 ? '+' : '') . $percentMonth . '% vs last month';
                $monthlyTrendUp = $percentMonth >= 0;
            } elseif ($monthlyRevenue > 0 && $lastMonthRevenue == 0) {
                $monthlyTrend = 'Initial active cycle';
                $monthlyTrendUp = true;
            }

            // ── 4. KPI 3 & 4: Products and Inventory Metrics (Single combined query) ──
            $productStats = Product::selectRaw("
                COUNT(*) as total,
                COUNT(CASE WHEN status = 'active' THEN 1 END) as active,
                COUNT(CASE WHEN qty <= low_stock_threshold AND qty > 0 THEN 1 END) as low_stock,
                COUNT(CASE WHEN qty <= 0 THEN 1 END) as out_of_stock,
                COUNT(CASE WHEN qty > low_stock_threshold THEN 1 END) as in_stock_healthy,
                COALESCE(SUM(qty), 0) as total_units,
                COALESCE(SUM(qty * cost_price), 0) as total_cost,
                COALESCE(SUM(qty * sale_price), 0) as total_retail
            ")->first();

            $totalProducts = (int) ($productStats->total ?? 0);
            $activeProductsCount = (int) ($productStats->active ?? 0);
            $activeCategoriesCount = Category::where('status', 'active')->count();
            $lowStockCount = (int) ($productStats->low_stock ?? 0);
            $outOfStockCount = (int) ($productStats->out_of_stock ?? 0);

            // ── 6. KPI 5: Total Customers (Single combined query) ──
            $custStats = Customer::selectRaw("
                COUNT(*) as total,
                COUNT(CASE WHEN membership_level IN ('Platinum', 'Gold', 'Silver') THEN 1 END) as vip
            ")->first();

            $totalCustomers = (int) ($custStats->total ?? 0);
            $vipCustomersCount = (int) ($custStats->vip ?? 0);

            // ── 7. KPI 6: Total Transactions in Selected Period ──
            $periodRow = (clone $completedBase)->whereBetween('created_at', [$startDate, $endDate])
                ->selectRaw('COUNT(*) as count, COALESCE(SUM(final_total), 0) as total')
                ->first();
            $periodTransactionsCount = (int) ($periodRow->count ?? 0);
            $periodRevenue = (float) ($periodRow->total ?? 0.00);
            $averageOrderValue = $periodTransactionsCount > 0 ? round($periodRevenue / $periodTransactionsCount, 2) : 0.00;

            // ── 8. Chart Series (Daily, Weekly, Monthly) ──
            $dailyRecords = (clone $completedBase)
                ->whereBetween('created_at', [$startDate, $endDate])
                ->selectRaw('DATE(created_at) as sale_date, SUM(final_total) as total')
                ->groupBy('sale_date')
                ->pluck('total', 'sale_date');

            $dailyChartLabels = [];
            $dailyChartData = [];
            $cursor = $startDate->copy();
            while ($cursor->lte($endDate)) {
                $key = $cursor->format('Y-m-d');
                $dailyChartLabels[] = $cursor->format('M j');
                $dailyChartData[] = (float) ($dailyRecords[$key] ?? 0.00);
                $cursor->addDay();
            }

            // Weekly Trend
            $eightWeeksAgo = Carbon::now()->subWeeks(7)->startOfWeek();
            $isSqlite = DB::getDriverName() === 'sqlite';
            $weekSelect = $isSqlite
                ? "strftime('%Y-%m-%d', created_at) as week_start, SUM(final_total) as total"
                : "DATE_TRUNC('week', created_at)::date as week_start, SUM(final_total) as total";

            $weeklyRecords = (clone $completedBase)
                ->where('created_at', '>=', $eightWeeksAgo)
                ->selectRaw($weekSelect)
                ->groupBy('week_start')
                ->pluck('total', 'week_start');

            $weeklyChartLabels = [];
            $weeklyChartData = [];
            for ($w = 7; $w >= 0; $w--) {
                $wStart = Carbon::now()->subWeeks($w)->startOfWeek();
                $wEnd = Carbon::now()->subWeeks($w)->endOfWeek();
                $key = $wStart->format('Y-m-d');
                $weeklyChartLabels[] = $wStart->format('M j') . ' - ' . $wEnd->format('M j');
                $weeklyChartData[] = round((float) ($weeklyRecords[$key] ?? 0.00), 2);
            }

            // Monthly Trend
            $sixMonthsAgo = Carbon::now()->subMonths(5)->startOfMonth();
            $monthSelect = $isSqlite
                ? "strftime('%Y-%m-01', created_at) as month_start, SUM(final_total) as total"
                : "DATE_TRUNC('month', created_at)::date as month_start, SUM(final_total) as total";

            $monthlyRecords = (clone $completedBase)
                ->where('created_at', '>=', $sixMonthsAgo)
                ->selectRaw($monthSelect)
                ->groupBy('month_start')
                ->pluck('total', 'month_start');

            $monthlyChartLabels = [];
            $monthlyChartData = [];
            for ($m = 5; $m >= 0; $m--) {
                $mDate = Carbon::now()->subMonths($m);
                $key = $mDate->copy()->startOfMonth()->format('Y-m-d');
                $monthlyChartLabels[] = $mDate->format('M Y');
                $monthlyChartData[] = round((float) ($monthlyRecords[$key] ?? 0.00), 2);
            }

            // ── 9. Sales by Payment Method ──
            $paymentRows = (clone $completedBase)
                ->whereBetween('created_at', [$startDate, $endDate])
                ->selectRaw('payment_type, SUM(final_total) as total, COUNT(*) as count')
                ->groupBy('payment_type')
                ->get();

            $paymentMap = [
                'cash' => ['label' => 'Cash', 'total' => 0.00, 'count' => 0, 'color' => '#71856B'],
                'card' => ['label' => 'Card', 'total' => 0.00, 'count' => 0, 'color' => '#557288'],
                'qr'   => ['label' => 'QR / QRIS', 'total' => 0.00, 'count' => 0, 'color' => '#D4973B'],
            ];

            $paymentTotalSum = 0.00;
            foreach ($paymentRows as $row) {
                $type = strtolower($row->payment_type);
                if (in_array($type, ['qris', 'qr'], true)) {
                    $canonical = 'qr';
                } elseif (in_array($type, ['card', 'credit_card', 'debit_card'], true)) {
                    $canonical = 'card';
                } elseif ($type === 'cash') {
                    $canonical = 'cash';
                } else {
                    $canonical = $type;
                    if (!isset($paymentMap[$canonical])) {
                        $paymentMap[$canonical] = [
                            'label' => ucfirst($type),
                            'total' => 0.00,
                            'count' => 0,
                            'color' => '#8C7355',
                        ];
                    }
                }

                $amount = (float) $row->total;
                $paymentMap[$canonical]['total'] += $amount;
                $paymentMap[$canonical]['count'] += (int) $row->count;
                $paymentTotalSum += $amount;
            }

            foreach ($paymentMap as $k => $val) {
                $paymentMap[$k]['percentage'] = $paymentTotalSum > 0 
                    ? round(($val['total'] / $paymentTotalSum) * 100, 1) 
                    : 0.0;
            }

            // ── 10. Best-Selling Products (Top 5) ──
            $bestSellers = SaleDetail::select(
                    'product_id',
                    DB::raw('SUM(qty) as total_units_sold'),
                    DB::raw('SUM(subtotal) as total_revenue')
                )
                ->whereHas('sale', function ($query) use ($isCashier, $user) {
                    $query->completedRevenue();
                    if ($isCashier) {
                        $query->where('user_id', $user->id);
                    }
                })
                ->groupBy('product_id')
                ->orderByDesc('total_units_sold')
                ->take(5)
                ->with(['product.category'])
                ->get();

            // ── 11. Recent Transactions ──
            $recentSales = Sale::completedRevenue()
                ->with(['user:id,name', 'customer:id,name,phone'])
                ->when($isCashier, fn($q) => $q->where('user_id', $user->id))
                ->latest()
                ->take(8)
                ->get();

            // ── 12. Low Stock Alerts ──
            $lowStockProducts = Product::with(['category:id,name', 'supplier:id,name'])
                ->lowStock()
                ->orderBy('qty')
                ->take(5)
                ->get();

            // ── 13. Inventory Summary ──
            $totalUnitsInStock = (int) ($productStats->total_units ?? 0);
            $inStockHealthyCount = (int) ($productStats->in_stock_healthy ?? 0);
            $lowStockWarningCount = $lowStockCount;
            $criticallyOutOfStockCount = $outOfStockCount;

            $inventoryCostValuation = ($isManager || $isAdmin)
                ? (float) ($productStats->total_cost ?? 0.00)
                : null;

            $inventoryRetailValuation = (float) ($productStats->total_retail ?? 0.00);

            $inventoryPotentialProfit = ($isManager || $isAdmin && $inventoryCostValuation !== null)
                ? max(0.00, $inventoryRetailValuation - $inventoryCostValuation)
                : null;

            return [
                'todaySalesTotal' => $todaySalesTotal,
                'todaySalesCount' => $todaySalesCount,
                'todayTrend' => $todayTrend,
                'todayTrendUp' => $todayTrendUp,
                'monthlyRevenue' => $monthlyRevenue,
                'monthlyTrend' => $monthlyTrend,
                'monthlyTrendUp' => $monthlyTrendUp,
                'totalProducts' => $totalProducts,
                'activeProductsCount' => $activeProductsCount,
                'activeCategoriesCount' => $activeCategoriesCount,
                'lowStockCount' => $lowStockCount,
                'outOfStockCount' => $outOfStockCount,
                'totalCustomers' => $totalCustomers,
                'vipCustomersCount' => $vipCustomersCount,
                'periodTransactionsCount' => $periodTransactionsCount,
                'periodRevenue' => $periodRevenue,
                'averageOrderValue' => $averageOrderValue,
                'chartData' => [
                    'daily' => [
                        'labels' => $dailyChartLabels,
                        'data' => $dailyChartData,
                    ],
                    'weekly' => [
                        'labels' => $weeklyChartLabels,
                        'data' => $weeklyChartData,
                    ],
                    'monthly' => [
                        'labels' => $monthlyChartLabels,
                        'data' => $monthlyChartData,
                    ],
                ],
                'paymentMap' => $paymentMap,
                'paymentTotalSum' => $paymentTotalSum,
                'bestSellers' => $bestSellers,
                'recentSales' => $recentSales,
                'lowStockProducts' => $lowStockProducts,
                'totalUnitsInStock' => $totalUnitsInStock,
                'inventoryCostValuation' => $inventoryCostValuation,
                'inventoryRetailValuation' => $inventoryRetailValuation,
                'inventoryPotentialProfit' => $inventoryPotentialProfit,
                'inStockHealthyCount' => $inStockHealthyCount,
                'lowStockWarningCount' => $lowStockWarningCount,
                'criticallyOutOfStockCount' => $criticallyOutOfStockCount,
            ];
        });

        return view('dashboard', array_merge([
            'user' => $user,
            'isCashier' => $isCashier,
            'isAdmin' => $isAdmin,
            'isManager' => $isManager,
            'period' => $period,
            'periodLabel' => $periodLabel,
            'startDate' => $startDate->toDateString(),
            'endDate' => $endDate->toDateString(),
        ], $metrics));
    }

    /**
     * Progressive API: KPI Stats
     */
    public function statsApi(Request $request): JsonResponse
    {
        $user = Auth::user();
        [$period, $startDate, $endDate, $periodLabel, $today, $yesterday] = $this->resolveDateRange($request);
        $completedBase = $this->getCompletedBase($user);

        $v = (int) Cache::get('dashboard_metrics_version', 1);
        $cacheKey = "dash_stats_v{$v}_{$user->id}_{$user->role}_{$period}_{$startDate->toDateString()}_{$endDate->toDateString()}";

        $data = Cache::remember($cacheKey, 600, function () use ($completedBase, $today, $yesterday, $startDate, $endDate) {
            $todayRow = (clone $completedBase)->whereDate('created_at', $today)
                ->selectRaw('COUNT(*) as count, COALESCE(SUM(final_total), 0) as total')
                ->first();
            $todaySalesTotal = (float) ($todayRow->total ?? 0.00);
            $todaySalesCount = (int) ($todayRow->count ?? 0);

            $yesterdaySalesTotal = (float) (clone $completedBase)->whereDate('created_at', $yesterday)->sum('final_total');
            $todayTrend = null;
            $todayTrendUp = true;
            if ($yesterdaySalesTotal > 0) {
                $diff = $todaySalesTotal - $yesterdaySalesTotal;
                $percent = round(($diff / $yesterdaySalesTotal) * 100, 1);
                $todayTrend = ($percent >= 0 ? '+' : '') . $percent . '% vs yesterday';
                $todayTrendUp = $percent >= 0;
            } elseif ($todaySalesTotal > 0 && $yesterdaySalesTotal == 0) {
                $todayTrend = '+$' . number_format($todaySalesTotal, 2) . ' vs yesterday';
                $todayTrendUp = true;
            }

            $thisMonthStart = Carbon::now()->startOfMonth();
            $thisMonthEnd = Carbon::now()->endOfMonth();
            $lastMonthStart = Carbon::now()->subMonth()->startOfMonth();
            $lastMonthEnd = Carbon::now()->subMonth()->endOfMonth();

            $monthlyRevenue = (float) (clone $completedBase)->whereBetween('created_at', [$thisMonthStart, $thisMonthEnd])->sum('final_total');
            $lastMonthRevenue = (float) (clone $completedBase)->whereBetween('created_at', [$lastMonthStart, $lastMonthEnd])->sum('final_total');

            $monthlyTrend = null;
            $monthlyTrendUp = true;
            if ($lastMonthRevenue > 0) {
                $diffMonth = $monthlyRevenue - $lastMonthRevenue;
                $percentMonth = round(($diffMonth / $lastMonthRevenue) * 100, 1);
                $monthlyTrend = ($percentMonth >= 0 ? '+' : '') . $percentMonth . '% vs last month';
                $monthlyTrendUp = $percentMonth >= 0;
            } elseif ($monthlyRevenue > 0 && $lastMonthRevenue == 0) {
                $monthlyTrend = 'Initial active cycle';
                $monthlyTrendUp = true;
            }

            $productStats = Product::selectRaw("
                COUNT(*) as total,
                COUNT(CASE WHEN status = 'active' THEN 1 END) as active,
                COUNT(CASE WHEN qty <= low_stock_threshold AND qty > 0 THEN 1 END) as low_stock,
                COUNT(CASE WHEN qty <= 0 THEN 1 END) as out_of_stock
            ")->first();

            $custStats = Customer::selectRaw("
                COUNT(*) as total,
                COUNT(CASE WHEN membership_level IN ('Platinum', 'Gold', 'Silver') THEN 1 END) as vip
            ")->first();

            $periodRow = (clone $completedBase)->whereBetween('created_at', [$startDate, $endDate])
                ->selectRaw('COUNT(*) as count, COALESCE(SUM(final_total), 0) as total')
                ->first();
            $periodTransactionsCount = (int) ($periodRow->count ?? 0);
            $periodRevenue = (float) ($periodRow->total ?? 0.00);
            $averageOrderValue = $periodTransactionsCount > 0 ? round($periodRevenue / $periodTransactionsCount, 2) : 0.00;

            return [
                'todaySalesTotal' => $todaySalesTotal,
                'todaySalesCount' => $todaySalesCount,
                'todayTrend' => $todayTrend,
                'todayTrendUp' => $todayTrendUp,
                'monthlyRevenue' => $monthlyRevenue,
                'monthlyTrend' => $monthlyTrend,
                'monthlyTrendUp' => $monthlyTrendUp,
                'totalProducts' => (int) ($productStats->total ?? 0),
                'activeProductsCount' => (int) ($productStats->active ?? 0),
                'lowStockCount' => (int) ($productStats->low_stock ?? 0),
                'outOfStockCount' => (int) ($productStats->out_of_stock ?? 0),
                'totalCustomers' => (int) ($custStats->total ?? 0),
                'vipCustomersCount' => (int) ($custStats->vip ?? 0),
                'periodTransactionsCount' => $periodTransactionsCount,
                'periodRevenue' => $periodRevenue,
                'averageOrderValue' => $averageOrderValue,
            ];
        });

        return response()->json([
            'success' => true,
            'period' => $period,
            'period_label' => $periodLabel,
            'data' => $data,
        ]);
    }

    /**
     * Progressive API: Revenue Charts & Payment Breakdown
     */
    public function chartsApi(Request $request): JsonResponse
    {
        $user = Auth::user();
        [$period, $startDate, $endDate, $periodLabel] = $this->resolveDateRange($request);
        $completedBase = $this->getCompletedBase($user);

        $v = (int) Cache::get('dashboard_metrics_version', 1);
        $cacheKey = "dash_charts_v{$v}_{$user->id}_{$user->role}_{$period}_{$startDate->toDateString()}_{$endDate->toDateString()}";

        $data = Cache::remember($cacheKey, 600, function () use ($completedBase, $startDate, $endDate) {
            $dailyRecords = (clone $completedBase)
                ->whereBetween('created_at', [$startDate, $endDate])
                ->selectRaw('DATE(created_at) as sale_date, SUM(final_total) as total')
                ->groupBy('sale_date')
                ->pluck('total', 'sale_date');

            $dailyChartLabels = [];
            $dailyChartData = [];
            $cursor = $startDate->copy();
            while ($cursor->lte($endDate)) {
                $key = $cursor->format('Y-m-d');
                $dailyChartLabels[] = $cursor->format('M j');
                $dailyChartData[] = (float) ($dailyRecords[$key] ?? 0.00);
                $cursor->addDay();
            }

            $eightWeeksAgo = Carbon::now()->subWeeks(7)->startOfWeek();
            $isSqlite = DB::getDriverName() === 'sqlite';
            $weekSelect = $isSqlite
                ? "strftime('%Y-%m-%d', created_at) as week_start, SUM(final_total) as total"
                : "DATE_TRUNC('week', created_at)::date as week_start, SUM(final_total) as total";

            $weeklyRecords = (clone $completedBase)
                ->where('created_at', '>=', $eightWeeksAgo)
                ->selectRaw($weekSelect)
                ->groupBy('week_start')
                ->pluck('total', 'week_start');

            $weeklyChartLabels = [];
            $weeklyChartData = [];
            for ($w = 7; $w >= 0; $w--) {
                $wStart = Carbon::now()->subWeeks($w)->startOfWeek();
                $wEnd = Carbon::now()->subWeeks($w)->endOfWeek();
                $key = $wStart->format('Y-m-d');
                $weeklyChartLabels[] = $wStart->format('M j') . ' - ' . $wEnd->format('M j');
                $weeklyChartData[] = round((float) ($weeklyRecords[$key] ?? 0.00), 2);
            }

            $sixMonthsAgo = Carbon::now()->subMonths(5)->startOfMonth();
            $monthSelect = $isSqlite
                ? "strftime('%Y-%m-01', created_at) as month_start, SUM(final_total) as total"
                : "DATE_TRUNC('month', created_at)::date as month_start, SUM(final_total) as total";

            $monthlyRecords = (clone $completedBase)
                ->where('created_at', '>=', $sixMonthsAgo)
                ->selectRaw($monthSelect)
                ->groupBy('month_start')
                ->pluck('total', 'month_start');

            $monthlyChartLabels = [];
            $monthlyChartData = [];
            for ($m = 5; $m >= 0; $m--) {
                $mDate = Carbon::now()->subMonths($m);
                $key = $mDate->copy()->startOfMonth()->format('Y-m-d');
                $monthlyChartLabels[] = $mDate->format('M Y');
                $monthlyChartData[] = round((float) ($monthlyRecords[$key] ?? 0.00), 2);
            }

            $paymentRows = (clone $completedBase)
                ->whereBetween('created_at', [$startDate, $endDate])
                ->selectRaw('payment_type, SUM(final_total) as total, COUNT(*) as count')
                ->groupBy('payment_type')
                ->get();

            $paymentMap = [
                'cash' => ['label' => 'Cash', 'total' => 0.00, 'count' => 0, 'color' => '#71856B'],
                'card' => ['label' => 'Card', 'total' => 0.00, 'count' => 0, 'color' => '#557288'],
                'qr'   => ['label' => 'QR / QRIS', 'total' => 0.00, 'count' => 0, 'color' => '#D4973B'],
            ];

            $paymentTotalSum = 0.00;
            foreach ($paymentRows as $row) {
                $type = strtolower($row->payment_type);
                $canonical = in_array($type, ['qris', 'qr'], true) ? 'qr' : (in_array($type, ['card', 'credit_card', 'debit_card'], true) ? 'card' : ($type === 'cash' ? 'cash' : $type));
                if (!isset($paymentMap[$canonical])) {
                    $paymentMap[$canonical] = ['label' => ucfirst($type), 'total' => 0.00, 'count' => 0, 'color' => '#8C7355'];
                }
                $amount = (float) $row->total;
                $paymentMap[$canonical]['total'] += $amount;
                $paymentMap[$canonical]['count'] += (int) $row->count;
                $paymentTotalSum += $amount;
            }

            foreach ($paymentMap as $k => $val) {
                $paymentMap[$k]['percentage'] = $paymentTotalSum > 0 ? round(($val['total'] / $paymentTotalSum) * 100, 1) : 0.0;
            }

            return [
                'chartData' => [
                    'daily' => ['labels' => $dailyChartLabels, 'data' => $dailyChartData],
                    'weekly' => ['labels' => $weeklyChartLabels, 'data' => $weeklyChartData],
                    'monthly' => ['labels' => $monthlyChartLabels, 'data' => $monthlyChartData],
                ],
                'paymentMap' => $paymentMap,
                'paymentTotalSum' => $paymentTotalSum,
            ];
        });

        return response()->json([
            'success' => true,
            'period' => $period,
            'data' => $data,
        ]);
    }

    /**
     * Progressive API: Recent Transactions
     */
    public function recentSalesApi(Request $request): JsonResponse
    {
        $user = Auth::user();
        $isCashier = $user && $user->role === 'cashier';

        $recentSales = Sale::completedRevenue()
            ->with(['user:id,name', 'customer:id,name,phone'])
            ->when($isCashier, fn($q) => $q->where('user_id', $user->id))
            ->latest()
            ->take(8)
            ->get()
            ->map(fn($s) => [
                'id' => $s->id,
                'invoice_number' => $s->invoice_number,
                'customer_name' => $s->customer ? $s->customer->name : 'Walk-in Guest',
                'cashier_name' => $s->user ? $s->user->name : 'System',
                'final_total' => (float) $s->final_total,
                'final_total_formatted' => '$' . number_format($s->final_total, 2),
                'payment_type' => strtoupper($s->payment_type),
                'status' => $s->status,
                'created_at' => $s->created_at->format('M j, Y h:i A'),
                'created_at_human' => $s->created_at->diffForHumans(),
            ]);

        return response()->json([
            'success' => true,
            'data' => $recentSales,
        ]);
    }

    /**
     * Progressive API: Best Sellers
     */
    public function bestSellersApi(Request $request): JsonResponse
    {
        $user = Auth::user();
        $isCashier = $user && $user->role === 'cashier';

        $bestSellers = SaleDetail::select(
                'product_id',
                DB::raw('SUM(qty) as total_units_sold'),
                DB::raw('SUM(subtotal) as total_revenue')
            )
            ->whereHas('sale', function ($query) use ($isCashier, $user) {
                $query->completedRevenue();
                if ($isCashier) {
                    $query->where('user_id', $user->id);
                }
            })
            ->groupBy('product_id')
            ->orderByDesc('total_units_sold')
            ->take(5)
            ->with(['product:id,name,barcode,image,category_id', 'product.category:id,name'])
            ->get()
            ->map(fn($item) => [
                'product_id' => $item->product_id,
                'product_name' => $item->product ? $item->product->name : 'Formula',
                'category_name' => $item->product && $item->product->category ? $item->product->category->name : 'Clinical Skincare',
                'image_url' => $item->product ? $item->product->image_url : null,
                'total_units_sold' => (int) $item->total_units_sold,
                'total_revenue' => (float) $item->total_revenue,
                'total_revenue_formatted' => '$' . number_format($item->total_revenue, 2),
            ]);

        return response()->json([
            'success' => true,
            'data' => $bestSellers,
        ]);
    }

    /**
     * Progressive API: Low Stock Alerts & Inventory Valuations
     */
    public function inventoryAlertsApi(Request $request): JsonResponse
    {
        $user = Auth::user();
        $isAdmin = $user && $user->isAdmin();
        $isManager = $user && $user->isManager();

        $lowStockProducts = Product::with(['category:id,name', 'supplier:id,name'])
            ->lowStock()
            ->orderBy('qty')
            ->take(5)
            ->get()
            ->map(fn($p) => [
                'id' => $p->id,
                'name' => $p->name,
                'barcode' => $p->barcode,
                'qty' => $p->qty,
                'low_stock_threshold' => $p->low_stock_threshold,
                'category_name' => $p->category ? $p->category->name : 'Skincare',
                'supplier_name' => $p->supplier ? $p->supplier->name : 'Dispensary Supplier',
                'status_label' => $p->qty <= 0 ? 'Out of Stock' : 'Low Stock',
            ]);

        $productStats = Product::selectRaw("
            COALESCE(SUM(qty), 0) as total_units,
            COALESCE(SUM(qty * cost_price), 0) as total_cost,
            COALESCE(SUM(qty * sale_price), 0) as total_retail
        ")->first();

        $costVal = ($isAdmin || $isManager) ? (float) ($productStats->total_cost ?? 0.00) : null;
        $retailVal = (float) ($productStats->total_retail ?? 0.00);

        return response()->json([
            'success' => true,
            'data' => [
                'low_stock_products' => $lowStockProducts,
                'valuations' => [
                    'total_units' => (int) ($productStats->total_units ?? 0),
                    'cost_valuation' => $costVal,
                    'cost_valuation_formatted' => $costVal !== null ? '$' . number_format($costVal, 2) : null,
                    'retail_valuation' => $retailVal,
                    'retail_valuation_formatted' => '$' . number_format($retailVal, 2),
                    'potential_profit' => $costVal !== null ? max(0, $retailVal - $costVal) : null,
                    'potential_profit_formatted' => $costVal !== null ? '$' . number_format(max(0, $retailVal - $costVal), 2) : null,
                ],
            ],
        ]);
    }
}
