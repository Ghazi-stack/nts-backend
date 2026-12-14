<?php

namespace App\Http\Controllers\api\Admin;

use App\Models\Order;
use App\Models\Product;
use App\Models\Customer;
use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use App\Http\Resources\OrderResource;
use App\Http\Resources\ProductResource;
use App\Http\Resources\CustomerResource;

class GlobalSearchController extends Controller
{
    /** Most results returned per section (products, orders, customers). */
    private const RESULT_LIMIT = 10;

    public function search(Request $request)
    {
        $storeId = current_store_id();
        if (!$storeId) {
            return response()->json(['error' => 'Store not selected or token invalid.'], 400);
        }
    
        $request->validate([
            'query' => 'required|string|min:2',
        ]);
    
        $query = $request->input('query');

        // Quick search (BigCommerce style): only the newest matches per section.
        // Unlimited results made broad queries such as "pro" time out (502).
        $limit = self::RESULT_LIMIT;
    
        // 🔍 Search Products
        $productQuery = Product::where('store_id', $storeId)
            ->where(function ($q) use ($query) {
                $q->where('name', 'like', "%{$query}%")
                  ->orWhere('sku', 'like', "%{$query}%")
                  ->orWhere('slug', 'like', "%{$query}%");
            });
        $productTotal = (clone $productQuery)->count();
        $products = $productQuery
            ->with(['brand', 'categories']) // Optional: only if relations exist
            ->orderByDesc('id')
            ->limit($limit)
            ->get();

        // 🔍 Search Customers
        $customerQuery = Customer::where('store_id', $storeId)
            ->where(function ($q) use ($query) {
                $q->where('first_name', 'like', "%{$query}%")
                  ->orWhere('last_name', 'like', "%{$query}%")
                  ->orWhere('email', 'like', "%{$query}%")
                  ->orWhere('phone', 'like', "%{$query}%");
            });
        $customerTotal = (clone $customerQuery)->count();
        $customers = $customerQuery
            ->orderByDesc('id')
            ->limit($limit)
            ->get();

        // 🔍 Search Orders — left join with customers to search by customer info too
        // (left join keeps guest orders, which have no customer record).
        $orderQuery = Order::select('orders.*')
            ->leftJoin('customers', 'orders.customer_id', '=', 'customers.id')
            ->where('orders.store_id', $storeId)
            ->where(function ($q) use ($query) {
                $q->where('customers.first_name', 'like', "%{$query}%")
                  ->orWhere('customers.last_name', 'like', "%{$query}%")
                  ->orWhere('customers.phone', 'like', "%{$query}%")
                  ->orWhere('customers.email', 'like', "%{$query}%")
                  ->orWhere('orders.email', 'like', "%{$query}%")
                  ->orWhere('orders.order_number', 'like', "%{$query}%")
                  ->orWhere('orders.status', 'like', "%{$query}%");
            });
        $orderTotal = (clone $orderQuery)->count('orders.id');
        $orders = $orderQuery
            ->orderByDesc('orders.id')
            ->limit($limit)
            ->get();

        $navigation = $this->searchNavigation((string) $query);

        return response()->json([
            'status' => true,
            'message' => 'Global search results.',
            'data' => [
                'products'  => ProductResource::collection($products),
                'orders'    => OrderResource::collection($orders),
                'customers' => CustomerResource::collection($customers),
                'navigation' => $navigation,
                // Full match counts per section ("Products (156)"); the lists above hold at most RESULT_LIMIT items.
                'totals' => [
                    'products' => $productTotal,
                    'orders' => $orderTotal,
                    'customers' => $customerTotal,
                    'navigation' => count($navigation),
                ],
            ]
        ]);
    }

    /**
     * Admin pages (e.g. Settings → Users) whose title or keywords match the
     * query, so the dashboard search can jump straight to that page.
     * Title-prefix matches come first, then other title matches, then keywords.
     */
    private function searchNavigation(string $query): array
    {
        $needle = mb_strtolower(trim($query));
        if ($needle === '') {
            return [];
        }

        $matches = [];
        foreach ((array) config('admin_navigation', []) as $entry) {
            $title = mb_strtolower((string) ($entry['title'] ?? ''));
            $keywords = array_map(fn ($keyword) => mb_strtolower((string) $keyword), (array) ($entry['keywords'] ?? []));

            if (str_starts_with($title, $needle)) {
                $rank = 0;
            } elseif (str_contains($title, $needle)) {
                $rank = 1;
            } else {
                $rank = null;
                foreach ($keywords as $keyword) {
                    if (str_contains($keyword, $needle)) {
                        $rank = 2;
                        break;
                    }
                }
            }

            if ($rank === null) {
                continue;
            }

            $matches[] = [
                'rank' => $rank,
                'item' => [
                    'title' => $entry['title'] ?? '',
                    'section' => $entry['section'] ?? '',
                    'group' => $entry['group'] ?? '',
                    'description' => $entry['description'] ?? '',
                    'path' => $entry['path'] ?? '',
                    'type' => 'page',
                ],
            ];
        }

        usort($matches, fn ($a, $b) => $a['rank'] <=> $b['rank']);

        return array_values(array_map(fn ($match) => $match['item'], $matches));
    }

}
