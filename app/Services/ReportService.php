<?php

namespace App\Services;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductVariant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;

/**
 * The admin reports. Each report is a list of rows with the same columns, so the
 * screen and the CSV export use exactly the same numbers.
 *
 * Days are Phnom Penh days (config shop.timezone): "2026-12-17" means from local midnight
 * to the next local midnight, turned into UTC limits because the database stores UTC.
 * Money is added up by MySQL on DECIMAL columns (exact), then sent with 2 decimals.
 */
class ReportService
{
    public const TYPES = ['sales', 'orders', 'products', 'inventory', 'customers'];

    // Inventory is a picture of the stock NOW: it has no date range
    public const DATED_TYPES = ['sales', 'orders', 'products', 'customers'];

    // The longest date range one report may cover (366 days, a leap year included)
    public const MAX_DAYS = 366;

    // Orders with these statuses are not sales (same rule as the dashboard)
    private const NOT_SOLD = ['cancelled', 'returned'];

    /**
     * The columns of each report: key => kind. The kind tells the screen and the CSV how
     * to write the value: text, int, money (2 decimals), date (a Phnom Penh day) or
     * datetime (sent in UTC; written in Phnom Penh time in the CSV).
     */
    public const COLUMNS = [
        'sales' => [
            'date' => 'date', 'orders' => 'int', 'items' => 'int', 'subtotal' => 'money',
            'discounts' => 'money', 'delivery_fees' => 'money', 'sales' => 'money', 'paid' => 'money',
        ],
        'orders' => [
            'status' => 'text', 'orders' => 'int', 'total' => 'money',
        ],
        'products' => [
            'product_id' => 'int', 'product_name' => 'text', 'sku' => 'text',
            'orders' => 'int', 'units' => 'int', 'revenue' => 'money',
        ],
        'inventory' => [
            'product_id' => 'int', 'product_name' => 'text', 'option' => 'text', 'sku' => 'text',
            'status' => 'text', 'stock' => 'int', 'low_stock_threshold' => 'int', 'stock_state' => 'text',
            'unit_price' => 'money', 'stock_value' => 'money',
        ],
        'customers' => [
            'customer_id' => 'int', 'customer_name' => 'text', 'orders' => 'int',
            'total_spent' => 'money', 'last_order_at' => 'datetime',
        ],
    ];

    // The column titles in the CSV file (the screen translates the keys itself)
    public const CSV_TITLES = [
        'date' => 'Date', 'orders' => 'Orders', 'items' => 'Items sold', 'subtotal' => 'Subtotal',
        'discounts' => 'Discounts', 'delivery_fees' => 'Delivery fees', 'sales' => 'Sales',
        'paid' => 'Paid', 'status' => 'Status', 'total' => 'Total', 'product_id' => 'Product ID',
        'product_name' => 'Product', 'sku' => 'SKU', 'units' => 'Units sold',
        'revenue' => 'Revenue (before order discounts)', 'option' => 'Option', 'stock' => 'Stock',
        'low_stock_threshold' => 'Low stock level', 'stock_state' => 'Stock state',
        'unit_price' => 'Unit price (selling price)', 'stock_value' => 'Stock value (at selling price)',
        'customer_id' => 'Customer ID', 'customer_name' => 'Customer', 'total_spent' => 'Total spent',
        'last_order_at' => 'Last order (Phnom Penh time)',
    ];

    /**
     * Builds one report. $from and $to are Phnom Penh days (YYYY-MM-DD), both included;
     * the inventory report ignores them.
     *
     * @return array{rows: LazyCollection<int, array<string, mixed>>, summary: array<string, int|float>}
     */
    public function build(string $type, string $from, string $to): array
    {
        [$start, $end] = $this->utcLimits($from, $to);

        return match ($type) {
            'sales' => $this->sales($from, $to, $start, $end),
            'orders' => $this->orders($start, $end),
            'products' => $this->products($start, $end),
            'inventory' => $this->inventory(),
            'customers' => $this->customers($start, $end),
        };
    }

    /**
     * The default range: the last 30 Phnom Penh days, today included.
     *
     * @return array{0: string, 1: string}
     */
    public static function defaultRange(): array
    {
        $today = CarbonImmutable::now(config('shop.timezone'));

        return [$today->subDays(29)->toDateString(), $today->toDateString()];
    }

    /**
     * Local midnight of $from, and local midnight AFTER $to, both in UTC.
     * A row counts when start <= created_at < end.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function utcLimits(string $from, string $to): array
    {
        $zone = config('shop.timezone');

        return [
            CarbonImmutable::parse($from, $zone)->startOfDay()->utc(),
            CarbonImmutable::parse($to, $zone)->addDay()->startOfDay()->utc(),
        ];
    }

    // "+07:00": MySQL turns UTC times into Phnom Penh days with it (no daylight saving there)
    private function localOffset(): string
    {
        return CarbonImmutable::now(config('shop.timezone'))->format('P');
    }

    // A DECIMAL sum from MySQL, as money with 2 decimals (through whole cents)
    private function money(mixed $value): float
    {
        return (int) round((float) $value * 100) / 100;
    }

    // Sales per Phnom Penh day; every day of the range has a row, zeros included
    private function sales(string $from, string $to, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $offset = $this->localOffset();

        $orders = Order::query()
            ->whereNotIn('status', self::NOT_SOLD)
            ->where('created_at', '>=', $start)
            ->where('created_at', '<', $end)
            ->selectRaw("DATE(CONVERT_TZ(created_at, '+00:00', ?)) as day", [$offset])
            ->selectRaw('COUNT(*) as orders, SUM(subtotal) as subtotal, SUM(discount_total + loyalty_discount) as discounts')
            ->selectRaw('SUM(delivery_fee) as delivery_fees, SUM(total) as sales')
            ->selectRaw("SUM(CASE WHEN payment_status = 'paid' THEN total ELSE 0 END) as paid")
            ->groupBy('day')
            ->get()
            ->keyBy('day');

        $items = OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->whereNotIn('orders.status', self::NOT_SOLD)
            ->where('orders.created_at', '>=', $start)
            ->where('orders.created_at', '<', $end)
            ->selectRaw("DATE(CONVERT_TZ(orders.created_at, '+00:00', ?)) as day, SUM(order_items.quantity) as items", [$offset])
            ->groupBy('day')
            ->pluck('items', 'day');

        $rows = [];
        for ($day = CarbonImmutable::parse($from); $day->lte(CarbonImmutable::parse($to)); $day = $day->addDay()) {
            $date = $day->toDateString();
            $row = $orders->get($date);

            $rows[] = [
                'date' => $date,
                'orders' => (int) ($row->orders ?? 0),
                'items' => (int) ($items[$date] ?? 0),
                'subtotal' => $this->money($row->subtotal ?? 0),
                'discounts' => $this->money($row->discounts ?? 0),
                'delivery_fees' => $this->money($row->delivery_fees ?? 0),
                'sales' => $this->money($row->sales ?? 0),
                'paid' => $this->money($row->paid ?? 0),
            ];
        }

        return ['rows' => LazyCollection::make($rows), 'summary' => $this->totals($rows, ['orders', 'items', 'subtotal', 'discounts', 'delivery_fees', 'sales', 'paid'])];
    }

    // Orders placed in the range, by status (every status has a row)
    private function orders(CarbonImmutable $start, CarbonImmutable $end): array
    {
        $byStatus = Order::query()
            ->where('created_at', '>=', $start)
            ->where('created_at', '<', $end)
            ->selectRaw('status, COUNT(*) as orders, SUM(total) as total')
            ->groupBy('status')
            ->get()
            ->keyBy('status');

        $rows = array_map(fn (string $status) => [
            'status' => $status,
            'orders' => (int) ($byStatus[$status]->orders ?? 0),
            'total' => $this->money($byStatus[$status]->total ?? 0),
        ], Order::STATUSES);

        return ['rows' => LazyCollection::make($rows), 'summary' => $this->totals($rows, ['orders', 'total'])];
    }

    // What each product sold in the range, from the frozen order lines (best revenue first)
    private function products(CarbonImmutable $start, CarbonImmutable $end): array
    {
        $query = OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            // The product's own SKU: an order line keeps the SKU of the option that was bought
            ->leftJoin('products', 'products.id', '=', 'order_items.product_id')
            ->whereNotIn('orders.status', self::NOT_SOLD)
            ->where('orders.created_at', '>=', $start)
            ->where('orders.created_at', '<', $end)
            ->groupBy('order_items.product_id')
            ->selectRaw('order_items.product_id, MAX(order_items.product_name) as product_name, MAX(products.sku) as sku')
            ->selectRaw('COUNT(DISTINCT order_items.order_id) as orders, SUM(order_items.quantity) as units, SUM(order_items.line_total) as revenue')
            ->orderByDesc('revenue')
            ->orderBy('order_items.product_id');

        $summary = DB::query()->fromSub($query, 'lines')
            ->selectRaw('COUNT(*) as products, SUM(units) as units, SUM(revenue) as revenue')
            ->first();

        return [
            'rows' => $query->cursor()->map(fn ($row) => [
                'product_id' => (int) $row->product_id,
                'product_name' => $row->product_name,
                'sku' => $row->sku,
                'orders' => (int) $row->orders,
                'units' => (int) $row->units,
                'revenue' => $this->money($row->revenue),
            ]),
            'summary' => [
                'products' => (int) $summary->products,
                'units' => (int) $summary->units,
                'revenue' => $this->money($summary->revenue),
            ],
        ];
    }

    /**
     * The stock right now: one row for a simple product, one row per option of a product
     * with options. The value uses the price the shop sells at now (sale price included,
     * flash sales not counted); the shop keeps no cost price.
     */
    private function inventory(): array
    {
        $rows = Product::query()
            ->with('variants.values')
            ->orderBy('name')
            ->orderBy('id')
            ->lazy(200)
            ->flatMap(function (Product $product) {
                if (! $product->has_variants) {
                    return [$this->stockRow($product, null, $product->stock_quantity, $product->current_price, $product->status)];
                }

                return $product->variants->map(function (ProductVariant $variant) use ($product) {
                    $variant->setRelation('product', $product); // the price rule reads the product

                    return $this->stockRow(
                        $product,
                        $variant,
                        $variant->stock_quantity,
                        $variant->current_price,
                        $variant->is_active ? $product->status : 'inactive',
                    );
                })->all();
            });

        // The totals in cents, so many small values add up exactly
        $summary = ['lines' => 0, 'stock_units' => 0, 'stock_value' => 0, 'low' => 0, 'out' => 0];
        foreach ($rows as $row) {
            $summary['lines']++;
            $summary['stock_units'] += max(0, $row['stock']);
            $summary['stock_value'] += (int) round($row['stock_value'] * 100);
            $summary[$row['stock_state']] = ($summary[$row['stock_state']] ?? 0) + 1;
        }
        unset($summary['ok']);
        $summary['stock_value'] /= 100;

        return ['rows' => $rows, 'summary' => $summary];
    }

    /** @return array<string, mixed> */
    private function stockRow(Product $product, ?ProductVariant $variant, int $stock, float $price, string $status): array
    {
        $priceCents = (int) round($price * 100);

        return [
            'product_id' => $product->id,
            'product_name' => $product->name,
            'option' => $variant?->label() ?? '',
            'sku' => $variant ? $variant->sku : $product->sku,
            'status' => $status,
            'stock' => $stock,
            'low_stock_threshold' => $product->low_stock_threshold,
            'stock_state' => match (true) {
                $stock <= 0 => 'out',
                $stock <= $product->low_stock_threshold => 'low',
                default => 'ok',
            },
            'unit_price' => $priceCents / 100,
            // Negative stock never counts as negative value
            'stock_value' => max(0, $stock) * $priceCents / 100,
        ];
    }

    /**
     * Customers who ordered in the range (best spenders first). Only the name and the
     * customer number: no email, phone or address, which this report does not need.
     */
    private function customers(CarbonImmutable $start, CarbonImmutable $end): array
    {
        $query = Order::query()
            ->join('users', 'users.id', '=', 'orders.user_id')
            ->whereNotIn('orders.status', self::NOT_SOLD)
            ->where('orders.created_at', '>=', $start)
            ->where('orders.created_at', '<', $end)
            ->groupBy('orders.user_id', 'users.name')
            ->selectRaw('orders.user_id as customer_id, users.name as customer_name, COUNT(*) as orders')
            ->selectRaw('SUM(orders.total) as total_spent, MAX(orders.created_at) as last_order_at')
            ->orderByDesc('total_spent')
            ->orderBy('orders.user_id');

        $summary = DB::query()->fromSub($query, 'buyers')
            ->selectRaw('COUNT(*) as customers, SUM(orders) as orders, SUM(total_spent) as total_spent')
            ->first();

        return [
            'rows' => $query->cursor()->map(fn ($row) => [
                'customer_id' => (int) $row->customer_id,
                'customer_name' => $row->customer_name,
                'orders' => (int) $row->orders,
                'total_spent' => $this->money($row->total_spent),
                'last_order_at' => CarbonImmutable::parse($row->getRawOriginal('last_order_at'), 'UTC')->toIso8601ZuluString(),
            ]),
            'summary' => [
                'customers' => (int) $summary->customers,
                'orders' => (int) $summary->orders,
                'total_spent' => $this->money($summary->total_spent),
            ],
        ];
    }

    /**
     * Adds up some columns of the rows (money through whole cents).
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<int, string>  $keys
     * @return array<string, int|float>
     */
    private function totals(array $rows, array $keys): array
    {
        $totals = [];
        foreach ($keys as $key) {
            $isMoney = in_array($key, ['subtotal', 'discounts', 'delivery_fees', 'sales', 'paid', 'total'], true);
            $sum = array_sum(array_map(fn ($row) => $isMoney ? (int) round($row[$key] * 100) : $row[$key], $rows));
            $totals[$key] = $isMoney ? $sum / 100 : $sum;
        }

        return $totals;
    }
}
