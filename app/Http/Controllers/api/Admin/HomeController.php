<?php

namespace App\Http\Controllers\api\Admin;

use Exception;
use Carbon\Carbon;
use App\Models\Order;
use App\Models\Product;
use App\Models\Category;
use App\Models\Customer;
use App\Models\VisitSite;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Http\Controllers\Controller;
use App\Models\VisitorSession;

class HomeController extends Controller
{

    public function storePerformance(Request $request)
    {
        $storeId = current_store_id();
        if (!$storeId) {
            return response()->json([
                'status' => false,
                'message' => 'Store not selected.'
            ], 400);
        }

        $daysBack = $request->query('days', 7);
        // Store-local days (localization timezone); each day is queried as
        // its UTC range.
        $localization = app(\App\Services\StoreLocalization::class);
        $start = $localization->now((int) $storeId)->subDays($daysBack - 1)->startOfDay();
        $end = $localization->now((int) $storeId);
        $days = collect();

        for ($date = $start->copy(); $date->lte($end); $date->addDay()) {
            $label = $date->format('D');
            $dateStr = $date->toDateString();
            [$dayStart, $dayEnd] = $localization->utcRange($date->copy()->startOfDay(), $date->copy()->endOfDay());

            // That day's visits (the last 24 hours were counted for every day).
            $visits = VisitorSession::where('store_id', $storeId)
                ->whereBetween('created_at', [$dayStart, $dayEnd])
                ->count();

            $orders = DB::table('orders')
                ->whereNull('deleted_at') // archived orders are not counted
                ->where('store_id', $storeId)
                ->whereBetween('created_at', [$dayStart, $dayEnd])
                ->count();

            $revenue = DB::table('orders')
                ->whereNull('deleted_at') // archived orders are not counted
                ->where('store_id', $storeId)
                ->whereBetween('created_at', [$dayStart, $dayEnd])
                ->sum('total_amount');

            $conversion = $this->conversionRate((int) $storeId, $visits, $dayStart, $dayEnd);

            $days->push([
                'label' => $label,
                'date' => $dateStr,
                'dateFormatted' => \App\Support\StoreFormat::calendarDate($dateStr, (int) $storeId),
                'visits' => $visits,
                'orders' => $orders,
                'revenue' => $revenue,
                'conversion' => $conversion,
            ]);
        }

        return response()->json([
            'status' => true,
            'message' => 'Store performance data retrieved successfully',
            'range_start' => $start->toDateString(),
            'range_end' => $end->toDateString(),
            'data' => $days
        ]);
    }

    /**
     * Conversion rate (%) of a period: its storefront orders / its storefront
     * visits. Orders entered by staff had no visit and are not conversions.
     */
    private function conversionRate(int $storeId, int $visits, $from, $to): float
    {
        if ($visits <= 0) {
            return 0.0;
        }
        $orders = DB::table('orders')
            ->where('store_id', $storeId)
            ->whereNull('deleted_at')
            ->where('is_draft', 0)
            ->where(fn ($query) => $query->whereNull('channel')->orWhere('channel', '!=', 'admin-panel'))
            ->whereBetween('created_at', [$from, $to])
            ->count();

        return min(100.0, round(($orders / $visits) * 100, 2));
    }

    public function storeCount(Request $request)
    {
        $storeId = current_store_id();

        if (!$storeId) {
            return response()->json([
                'status' => false,
                'message' => 'Store not selected.'
            ], 400);
        }

        // Last 24 hours
        $cutoff = now()->subHours(24);

        $visits = VisitorSession::where('store_id', $storeId)
            ->where('created_at', '>=', $cutoff)
            ->count();

        $orders = DB::table('orders')
            ->whereNull('deleted_at') // archived orders are not counted
            ->where('store_id', $storeId)
            ->count();

        $revenue = DB::table('orders')
            ->whereNull('deleted_at') // archived orders are not counted
            ->where('store_id', $storeId)
            ->sum('total_amount');

        // Orders of the same 24 hours ("orders" above is all time).
        $conversion = $this->conversionRate((int) $storeId, $visits, $cutoff, now());

        return response()->json([
            'status' => true,
            'message' => 'Store count data retrieved successfully',
            'data' => [
                'visits' => $visits,
                'orders' => $orders,
                'revenue' => (float) $revenue,
                'conversion' => $conversion,
            ]
        ]);
    }

    public function storeCountFiltered(Request $request)
    {
        $storeId = current_store_id();

        if (!$storeId) {
            return response()->json([
                'status' => false,
                'message' => 'Store not selected.'
            ], 400);
        }

        $filter = $request->query('filter', 'today');
        // Periods are the store's (localization timezone); the UTC
        // columns are queried with converted boundaries below.
        $localization = app(\App\Services\StoreLocalization::class);
        $localNow = $localization->now((int) $storeId);

        switch ($filter) {
            case 'today':
                $startDate = $localNow->copy()->startOfDay();
                $endDate = $localNow->copy()->endOfDay();
                $previousStart = $localNow->copy()->subDay()->startOfDay();
                $previousEnd = $localNow->copy()->subDay()->endOfDay();
                break;

            case 'week_to_date':
                $startDate = $localNow->copy()->startOfWeek();
                $endDate = $localNow->copy()->endOfDay();
                $previousStart = $localNow->copy()->subWeek()->startOfWeek();
                $previousEnd = $localNow->copy()->subWeek()->endOfWeek();
                break;

            case 'month_to_date':
                $startDate = $localNow->copy()->startOfMonth();
                $endDate = $localNow->copy()->endOfDay();
                $previousStart = $localNow->copy()->subMonth()->startOfMonth();
                $previousEnd = $localNow->copy()->subMonth()->endOfMonth();
                break;

            case 'year_to_date':
                $startDate = $localNow->copy()->startOfYear();
                $endDate = $localNow->copy()->endOfDay();
                $previousStart = $localNow->copy()->subYear()->startOfYear();
                $previousEnd = $localNow->copy()->subYear()->endOfYear();
                break;

            case 'last_7_days':
                $startDate = $localNow->copy()->subDays(7)->startOfDay();
                $endDate = $localNow->copy()->endOfDay();
                $previousStart = $localNow->copy()->subDays(14)->startOfDay();
                $previousEnd = $localNow->copy()->subDays(7)->endOfDay();
                break;

            case 'last_30_days':
                $startDate = $localNow->copy()->subDays(30)->startOfDay();
                $endDate = $localNow->copy()->endOfDay();
                $previousStart = $localNow->copy()->subDays(60)->startOfDay();
                $previousEnd = $localNow->copy()->subDays(30)->endOfDay();
                break;

            case 'last_365_days':
                $startDate = $localNow->copy()->subDays(365)->startOfDay();
                $endDate = $localNow->copy()->endOfDay();
                $previousStart = $localNow->copy()->subDays(730)->startOfDay();
                $previousEnd = $localNow->copy()->subDays(365)->endOfDay();
                break;

            default:
                $startDate = $localNow->copy()->startOfDay();
                $endDate = $localNow->copy()->endOfDay();
                $previousStart = $localNow->copy()->subDay()->startOfDay();
                $previousEnd = $localNow->copy()->subDay()->endOfDay();
                break;
        }

        $displayStart = $startDate;
        $displayEnd = $endDate;
        [$startDate, $endDate] = $localization->utcRange($startDate, $endDate);
        [$previousStart, $previousEnd] = $localization->utcRange($previousStart, $previousEnd);

        // Current period
        $visits = VisitorSession::where('store_id', $storeId)
            ->whereBetween('created_at', [$startDate, $endDate])
            ->count();

        $ordersTotals = DB::table('orders')
            ->whereNull('deleted_at') // archived orders are not counted
            ->where('store_id', $storeId)
            ->where('is_draft', 0)
            ->whereBetween('created_at', [$startDate, $endDate])
            ->selectRaw('COUNT(*) AS orders_count, SUM(total_amount) AS revenue')
            ->first();
        $orders = (int) $ordersTotals->orders_count;
        $revenue = $ordersTotals->revenue ?? 0;

        $conversion = $this->conversionRate((int) $storeId, $visits, $startDate, $endDate);

        // Previous period (comparison)
        $previousVisits = VisitorSession::where('store_id', $storeId)
            ->whereBetween('created_at', [$previousStart, $previousEnd])
            ->count();

        $previousOrdersTotals = DB::table('orders')
            ->whereNull('deleted_at') // archived orders are not counted
            ->where('store_id', $storeId)
            ->where('is_draft', 0)
            ->whereBetween('created_at', [$previousStart, $previousEnd])
            ->selectRaw('COUNT(*) AS orders_count, SUM(total_amount) AS revenue')
            ->first();
        $previousOrders = (int) $previousOrdersTotals->orders_count;
        $previousRevenue = $previousOrdersTotals->revenue ?? 0;

        $previousConversion = $this->conversionRate((int) $storeId, $previousVisits, $previousStart, $previousEnd);

        return response()->json([
            'status' => true,
            'message' => 'Store count data retrieved successfully.',
            'filter' => $filter,
            // Store-local dates in the store's date format.
            'dateRange' => [
                'from' => \App\Support\StoreFormat::calendarDate($displayStart, (int) $storeId),
                'to'   => \App\Support\StoreFormat::calendarDate($displayEnd, (int) $storeId),
            ],
            'data' => [
                'visits'     => $visits,
                'orders'     => $orders,
                'revenue'    => (float) $revenue,
                'conversion' => $conversion,
            ],
            'previous' => [
                'visits'     => $previousVisits,
                'orders'     => $previousOrders,
                'revenue'    => (float) $previousRevenue,
                'conversion' => $previousConversion,
            ],
        ]);
    }
    public function track(Request $request)
    {
        // The visits_site table this wrote to exists in no central or tenant
        // schema, so every call failed with 500. Visitor analytics are
        // recorded through visitor sessions (VisitorSessionController).
        // Kept as a controlled response until all callers are confirmed
        // gone; the route can then be removed.
        return response()->json([
            'status'  => false,
            'message' => 'Visit tracking has moved to visitor sessions.',
        ], 410);

        $today = now()->toDateString();
        $storeId = current_store_id();

        if (!$storeId) {
            return response()->json([
                'status' => false,
                'message' => 'Store not selected.'
            ], 400);
        }

        $visit = VisitSite::where('store_id', $storeId)
            ->where('visit_date', $today)
            ->first();

        if ($visit) {
            $visit->increment('count');
        } else {
            VisitSite::create([
                'visit_date' => $today,
                'count' => 1,
                'store_id' => $storeId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return response()->json([
            'status' => true,
            'message' => 'Visit recorded'
        ]);
    }

    public function getStoreStats()
    {
        try {
            $storeId = current_store_id(); // 🔐 Your existing helper to fetch store ID

            $totalOrders = Order::where('store_id', $storeId)
                ->where('is_draft', '!=', 1)
                ->count();
            $totalProducts = Product::where('store_id', $storeId)->count();
            $totalCategories = Category::where('store_id', $storeId)->count();
            $totalCustomers = Customer::where('store_id', $storeId)->count();

            return response()->json([
                'status' => true,
                'message' => 'Store statistics fetched successfully.',
                'data' => [
                    'totalOrders' => $totalOrders,
                    'totalProducts' => $totalProducts,
                    'totalCategories' => $totalCategories,
                    'totalCustomers' => $totalCustomers,
                ]
            ]);
        } catch (Exception $e) {
            return response()->json([
                'status' => false,
                'message' => 'Failed to fetch stats.',
                'error' => $e->getMessage()
            ], 500);
        }
    }
}
