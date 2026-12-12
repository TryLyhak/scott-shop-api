<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use Illuminate\Http\JsonResponse;

class DashboardController extends Controller
{
    // Orders with these statuses do not count as sales
    private const NOT_SOLD = ['cancelled', 'returned'];

    // GET /api/v1/admin/dashboard  (needs reports.view)
    public function index(): JsonResponse
    {
        // Sales: the value of every order that was not cancelled or returned
        $sales = (float) Order::whereNotIn('status', self::NOT_SOLD)->sum('total');

        // Revenue: only the money that was actually received
        $revenue = (float) Order::whereNotIn('status', self::NOT_SOLD)
            ->where('payment_status', 'paid')
            ->sum('total');

        // Active products that need restocking: a simple product at or under its warning level,
        // or a product with options where any active option is (same rule as the products list)
        $lowStock = Product::where('status', 'active')->lowStock();

        // The 5 lowest lines: simple products and single options ("Asus G16 (M / Black)")
        $lowSimple = Product::where('status', 'active')
            ->where('has_variants', false)
            ->whereColumn('stock_quantity', '<=', 'low_stock_threshold')
            ->orderBy('stock_quantity')
            ->limit(5)
            ->get(['id', 'name', 'sku', 'stock_quantity', 'low_stock_threshold'])
            ->map(fn (Product $product) => [
                'id' => $product->id,
                'name' => $product->name,
                'sku' => $product->sku,
                'stock_quantity' => $product->stock_quantity,
                'low_stock_threshold' => $product->low_stock_threshold,
            ]);

        $lowOptions = ProductVariant::query()
            ->with(['product:id,name,low_stock_threshold', 'values'])
            ->where('is_active', true)
            ->whereHas('product', fn ($product) => $product->where('status', 'active')->where('has_variants', true))
            ->whereRaw('product_variants.stock_quantity <= (SELECT p.low_stock_threshold FROM products p WHERE p.id = product_variants.product_id)')
            ->orderBy('stock_quantity')
            ->limit(5)
            ->get()
            ->map(fn (ProductVariant $variant) => [
                'id' => $variant->product_id, // opens the product in admin
                'name' => $variant->product->name.' ('.$variant->label().')',
                'sku' => $variant->sku,
                'stock_quantity' => $variant->stock_quantity,
                'low_stock_threshold' => $variant->product->low_stock_threshold,
            ]);

        $lowStockItems = $lowSimple->concat($lowOptions)
            ->sortBy('stock_quantity')
            ->take(5)
            ->values();

        $recentOrders = Order::with('user:id,name')
            ->orderByDesc('id')
            ->limit(5)
            ->get()
            ->map(fn ($order) => [
                'id' => $order->id,
                'order_number' => $order->order_number,
                'customer' => $order->user?->name,
                'status' => $order->status,
                'payment_status' => $order->payment_status,
                'total' => (float) $order->total,
                'created_at' => $order->created_at,
            ])
            ->values();

        // The best sellers by units, from the frozen order lines
        $bestSellers = OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->whereNotIn('orders.status', self::NOT_SOLD)
            ->groupBy('order_items.product_id')
            ->selectRaw('order_items.product_id, MAX(order_items.product_name) as name, SUM(order_items.quantity) as units, SUM(order_items.line_total) as revenue')
            ->orderByDesc('units')
            ->orderBy('order_items.product_id')
            ->limit(5)
            ->get()
            ->map(fn ($row) => [
                'product_id' => (int) $row->product_id,
                'name' => $row->name,
                'units' => (int) $row->units,
                'revenue' => round((float) $row->revenue, 2),
            ])
            ->values();

        return response()->json([
            'data' => [
                'sales' => round($sales, 2),
                'revenue' => round($revenue, 2),
                'orders_total' => Order::count(),
                'orders_pending' => Order::where('status', 'pending')->count(),
                'customers_total' => User::whereHas('roles', fn ($query) => $query->where('name', 'customer'))->count(),
                'products_active' => Product::where('status', 'active')->count(),
                'products_total' => Product::count(),
                'low_stock_count' => (clone $lowStock)->count(),
                'low_stock_items' => $lowStockItems,
                'recent_orders' => $recentOrders,
                'best_sellers' => $bestSellers,
                'last_7_days' => $this->lastSevenDays(),
                'generated_at' => now(),
            ],
        ]);
    }

    // Sales and order counts for each of the last 7 days, today included.
    // The days are Phnom Penh days (midnight to midnight local time), not UTC days.
    // Days without orders are filled with zeros, so the chart always has 7 bars.
    private function lastSevenDays(): array
    {
        $localNow = now(config('shop.timezone'));
        // Local midnight 6 days ago, turned back into UTC to compare with created_at
        $start = $localNow->copy()->subDays(6)->startOfDay()->utc();
        // "+07:00": a plain offset works without MySQL's time zone tables (no daylight saving here)
        $offset = $localNow->format('P');

        $rows = Order::whereNotIn('status', self::NOT_SOLD)
            ->where('created_at', '>=', $start)
            ->selectRaw("DATE(CONVERT_TZ(created_at, '+00:00', ?)) as day, COUNT(*) as orders, SUM(total) as sales", [$offset])
            ->groupBy('day')
            ->get()
            ->keyBy('day');

        $days = [];
        for ($i = 6; $i >= 0; $i--) {
            $date = $localNow->copy()->subDays($i)->toDateString();
            $row = $rows->get($date);

            $days[] = [
                'date' => $date,
                'orders' => (int) ($row->orders ?? 0),
                'sales' => round((float) ($row->sales ?? 0), 2),
            ];
        }

        return $days;
    }
}
