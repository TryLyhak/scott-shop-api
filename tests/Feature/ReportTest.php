<?php

namespace Tests\Feature;

use App\Models\AttributeValue;
use App\Models\AuditLog;
use App\Models\Order;
use App\Models\Permission;
use App\Models\ProductAttribute;
use App\Models\ProductVariant;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\TestCase;

class ReportTest extends TestCase
{
    // An order placed at a given UTC time (the database stores UTC)
    private function orderAt(string $utcTime, array $productAttributes = [], int $quantity = 1, ?User $customer = null): Order
    {
        $order = $this->placeOrder($customer ?? $this->makeCustomer(), $this->makeProduct($productAttributes + ['price' => 10]), $quantity);
        DB::table('orders')->where('id', $order->id)->update(['created_at' => $utcTime]);

        return $order->fresh();
    }

    private function asManager(): User
    {
        $manager = $this->makeStaff('store_manager');
        Sanctum::actingAs($manager);

        return $manager;
    }

    // A role with only reports.view: may look at reports, may not export them
    private function reportViewer(): User
    {
        $role = Role::create(['name' => 'report_viewer', 'display_name' => 'Report viewer']);
        $role->permissions()->attach(Permission::where('name', 'reports.view')->value('id'));
        $user = User::factory()->create();
        $user->roles()->attach($role->id);

        return $user->fresh();
    }

    private function csv(string $url): string
    {
        $response = $this->get($url)->assertOk();
        $this->assertInstanceOf(StreamedResponse::class, $response->baseResponse);

        return $response->streamedContent();
    }

    public function test_sales_are_counted_on_phnom_penh_days_and_skip_cancelled_orders(): void
    {
        // 16:59 UTC = 23:59 in Phnom Penh (Dec 10); 17:00 UTC = 00:00 the next day (Dec 11)
        $late = $this->orderAt('2026-12-10 16:59:00', quantity: 2);
        $nextDay = $this->orderAt('2026-12-10 17:00:00');
        $cancelled = $this->orderAt('2026-12-10 18:00:00');
        $cancelled->update(['status' => 'cancelled']);
        $nextDay->update(['payment_status' => 'paid']);

        $this->asManager();
        $data = $this->getJson('/api/v1/admin/reports/sales?date_from=2026-12-10&date_to=2026-12-11')->assertOk()->json('data');

        $this->assertSame(['2026-12-10', '2026-12-11'], array_column($data['rows'], 'date'));
        $this->assertSame(1, $data['rows'][0]['orders']);
        $this->assertSame(2, $data['rows'][0]['items']);
        $this->assertEquals($late->total, $data['rows'][0]['sales']);
        $this->assertEquals(0, $data['rows'][0]['paid']);
        $this->assertSame(1, $data['rows'][1]['orders']);
        $this->assertEquals($nextDay->total, $data['rows'][1]['paid']);
        $this->assertEquals($late->subtotal + $nextDay->subtotal, $data['summary']['subtotal']);
        $this->assertEquals($late->total + $nextDay->total, $data['summary']['sales']);
        $this->assertSame(2, $data['summary']['orders']);
    }

    public function test_every_day_of_the_range_has_a_row(): void
    {
        $this->asManager();
        $rows = $this->getJson('/api/v1/admin/reports/sales?date_from=2026-02-27&date_to=2026-03-02')->assertOk()->json('data.rows');

        $this->assertSame(['2026-02-27', '2026-02-28', '2026-03-01', '2026-03-02'], array_column($rows, 'date'));
        $this->assertSame(0, $rows[0]['orders']);
    }

    public function test_the_orders_report_lists_every_status_cancelled_included(): void
    {
        $first = $this->orderAt('2026-12-10 03:00:00');
        $this->orderAt('2026-12-10 04:00:00')->update(['status' => 'cancelled']);
        $this->orderAt('2026-12-09 16:00:00'); // Dec 9 23:00 in Phnom Penh: outside

        $this->asManager();
        $data = $this->getJson('/api/v1/admin/reports/orders?date_from=2026-12-10&date_to=2026-12-10')->assertOk()->json('data');
        $byStatus = collect($data['rows'])->keyBy('status');

        $this->assertSame(Order::STATUSES, array_column($data['rows'], 'status'));
        $this->assertSame(1, $byStatus['pending']['orders']);
        $this->assertEquals($first->total, $byStatus['pending']['total']);
        $this->assertSame(1, $byStatus['cancelled']['orders']);
        $this->assertSame(0, $byStatus['delivered']['orders']);
        $this->assertSame(2, $data['summary']['orders']);
    }

    public function test_the_products_report_uses_the_order_lines_best_revenue_first(): void
    {
        $cheap = $this->orderAt('2026-12-10 03:00:00', ['price' => 5], 1);
        $dear = $this->orderAt('2026-12-10 04:00:00', ['price' => 40], 2);
        $this->orderAt('2026-12-10 05:00:00', ['price' => 99])->update(['status' => 'returned']);

        $this->asManager();
        $data = $this->getJson('/api/v1/admin/reports/products?date_from=2026-12-10&date_to=2026-12-10')->assertOk()->json('data');

        $this->assertCount(2, $data['rows']);
        $this->assertSame($dear->items()->value('product_id'), $data['rows'][0]['product_id']);
        $this->assertSame(2, $data['rows'][0]['units']);
        $this->assertEquals(80, $data['rows'][0]['revenue']);
        $this->assertSame($cheap->items()->value('product_name'), $data['rows'][1]['product_name']);
        $this->assertNull($data['rows'][1]['sku']); // the product's own SKU (test products have none)
        $this->assertEquals(85, $data['summary']['revenue']);
        $this->assertSame(3, $data['summary']['units']);
        $this->assertFalse($data['truncated']);
    }

    public function test_inventory_values_the_stock_at_the_selling_price_with_one_row_per_option(): void
    {
        $onSale = $this->makeProduct(['price' => 10, 'sale_price' => 8, 'stock_quantity' => 3, 'low_stock_threshold' => 5]);
        $soldOut = $this->makeProduct(['price' => 4, 'stock_quantity' => 0]);
        $shirt = $this->makeProduct(['price' => 20, 'stock_quantity' => 0, 'has_variants' => true, 'low_stock_threshold' => 2]);
        $size = ProductAttribute::firstOrCreate(['slug' => 'size'], ['name' => 'Size']);
        $large = ProductVariant::create(['product_id' => $shirt->id, 'sku' => 'RPT-L', 'price' => 30, 'sale_price' => 25, 'stock_quantity' => 4, 'is_active' => true]);
        $large->values()->attach(AttributeValue::firstOrCreate(['attribute_id' => $size->id, 'value' => 'L'])->id);

        $this->asManager();
        $data = $this->getJson('/api/v1/admin/reports/inventory')->assertOk()->json('data');
        $rows = collect($data['rows'])->keyBy(fn ($row) => $row['product_id'].'/'.$row['option']);

        $this->assertNull($data['date_from']);
        $this->assertEquals(8, $rows[$onSale->id.'/']['unit_price']);
        $this->assertEquals(24, $rows[$onSale->id.'/']['stock_value']);
        $this->assertSame('low', $rows[$onSale->id.'/']['stock_state']);
        $this->assertSame('out', $rows[$soldOut->id.'/']['stock_state']);
        $this->assertSame('L', $rows[$shirt->id.'/L']['option']);
        $this->assertEquals(100, $rows[$shirt->id.'/L']['stock_value']); // 4 × the sale price 25
        $this->assertSame('ok', $rows[$shirt->id.'/L']['stock_state']);
        $this->assertFalse($rows->has($shirt->id.'/')); // the product with options has no row of its own
        $this->assertEquals(124, $data['summary']['stock_value']);
        $this->assertSame(1, $data['summary']['out']);
        $this->assertSame(7, $data['summary']['stock_units']); // 3 + 0 + 4
    }

    public function test_the_customers_report_shows_no_email_phone_or_address(): void
    {
        $buyer = $this->makeCustomer(['name' => 'Report Buyer', 'phone' => '012345678']);
        $first = $this->orderAt('2026-12-10 03:00:00', customer: $buyer);
        $second = $this->orderAt('2026-12-10 09:00:00', customer: $buyer);

        $this->asManager();
        $data = $this->getJson('/api/v1/admin/reports/customers?date_from=2026-12-10&date_to=2026-12-10')->assertOk()->json('data');

        $this->assertEquals([['customer_id' => $buyer->id, 'customer_name' => 'Report Buyer', 'orders' => 2,
            'total_spent' => (float) ($first->total + $second->total), 'last_order_at' => '2026-12-10T09:00:00Z']], $data['rows']);
        $json = json_encode($data);
        $this->assertStringNotContainsString($buyer->email, $json);
        $this->assertStringNotContainsString('012345678', $json);
        $this->assertStringNotContainsString($first->shipping_address_line, $json);
    }

    public function test_the_csv_is_streamed_with_a_bom_titles_and_phnom_penh_times(): void
    {
        $order = $this->orderAt('2026-12-10 09:00:00', customer: $this->makeCustomer(['name' => 'សុខ ដារា']));

        $this->asManager();
        $csv = $this->csv('/api/v1/admin/reports/customers/export?date_from=2026-12-10&date_to=2026-12-10');

        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $lines = explode("\n", trim(substr($csv, 3)));
        $this->assertSame('"Customer ID",Customer,Orders,"Total spent","Last order (Phnom Penh time)"', $lines[0]);
        // 09:00 UTC = 16:00 in Phnom Penh; money always with 2 decimals
        $this->assertSame("{$order->user_id},\"សុខ ដារា\",1,".number_format((float) $order->total, 2, '.', '').',"2026-12-10 16:00"', $lines[1]);
    }

    public function test_text_that_could_run_as_a_spreadsheet_formula_is_made_harmless(): void
    {
        foreach (['=HYPERLINK("http://x","Click")', '+SUM(1)', '-2+3', '@cmd', "\tTab"] as $i => $name) {
            $this->orderAt('2026-12-10 0'.$i.':00:00', ['name' => $name]);
        }

        $this->asManager();
        $csv = $this->csv('/api/v1/admin/reports/products/export?date_from=2026-12-10&date_to=2026-12-10');

        $this->assertStringContainsString('"\'=HYPERLINK(""http://x"",""Click"")"', $csv);
        $this->assertStringContainsString("'+SUM(1)", $csv);
        $this->assertStringContainsString("'-2+3", $csv);
        $this->assertStringContainsString("'@cmd", $csv);
        $this->assertStringContainsString("'\tTab", $csv);
        // No cell starts with a formula character
        foreach (str_getcsv(substr($csv, 3), "\n", '"', '') as $line) {
            foreach (str_getcsv($line, ',', '"', '') as $cell) {
                $this->assertDoesNotMatchRegularExpression('/^[=+@\t\r]/', $cell);
            }
        }
    }

    public function test_every_export_is_written_to_the_audit_trail(): void
    {
        $manager = $this->asManager();
        $this->csv('/api/v1/admin/reports/sales/export?date_from=2026-12-01&date_to=2026-12-10');
        $response = $this->get('/api/v1/admin/reports/inventory/export')->assertOk();

        $this->assertStringContainsString('scott-shop-sales-2026-12-01-to-2026-12-10.csv', $this->get('/api/v1/admin/reports/sales/export?date_from=2026-12-01&date_to=2026-12-10')->headers->get('content-disposition'));
        $this->assertStringContainsString('text/csv', $response->headers->get('content-type'));

        $logs = AuditLog::where('action', 'report.exported')->orderBy('id')->get();
        $this->assertCount(3, $logs);
        $this->assertSame($manager->id, $logs[0]->user_id);
        $this->assertEquals(['type' => 'sales', 'date_from' => '2026-12-01', 'date_to' => '2026-12-10'], $logs[0]->metadata);
        $this->assertSame('inventory', $logs[1]->metadata['type']);
        $this->assertNull($logs[1]->metadata['date_from']);
    }

    public function test_only_staff_with_the_right_permission_see_or_export_reports(): void
    {
        Sanctum::actingAs($this->makeCustomer());
        $this->getJson('/api/v1/admin/reports/sales')->assertForbidden();

        Sanctum::actingAs($this->makeStaff('order_staff'));
        $this->getJson('/api/v1/admin/reports/sales')->assertForbidden();
        $this->getJson('/api/v1/admin/reports/sales/export')->assertForbidden();

        // reports.view alone: the screen yes, the file no (and nothing is audited)
        Sanctum::actingAs($this->reportViewer());
        $this->getJson('/api/v1/admin/reports/sales')->assertOk();
        $this->getJson('/api/v1/admin/reports/sales/export')->assertForbidden();

        Sanctum::actingAs($this->makeStaff('super_admin'));
        $this->get('/api/v1/admin/reports/orders/export')->assertOk();
        $this->assertSame(1, AuditLog::where('action', 'report.exported')->count());

        $this->getJson('/api/v1/admin/reports/secrets')->assertNotFound();
    }

    public function test_the_date_range_is_checked_and_defaults_to_the_last_30_phnom_penh_days(): void
    {
        $this->asManager();

        $this->getJson('/api/v1/admin/reports/sales?date_from=2026-12-10&date_to=2026-12-09')->assertUnprocessable()->assertJsonValidationErrors('date_to');
        $this->getJson('/api/v1/admin/reports/sales?date_from=2025-12-09&date_to=2026-12-10')->assertUnprocessable()->assertJsonValidationErrors('date_to'); // 366 + 1 days
        $this->getJson('/api/v1/admin/reports/sales?date_from=2025-12-10&date_to=2026-12-10')->assertOk(); // exactly 366 days
        $this->getJson('/api/v1/admin/reports/sales?date_from=10-12-2026&date_to=2026-12-10')->assertUnprocessable();
        $this->getJson('/api/v1/admin/reports/sales?date_from=2026-12-10')->assertUnprocessable()->assertJsonValidationErrors('date_to');
        $this->getJson('/api/v1/admin/reports/sales/export?date_from=2025-01-01&date_to=2026-12-10')->assertUnprocessable();
        $this->assertSame(0, AuditLog::where('action', 'report.exported')->count());

        // 18:00 UTC on Dec 10 is already Dec 11 in Phnom Penh
        $this->travelTo(now()->setDate(2026, 12, 10)->setTime(18, 0));
        $data = $this->getJson('/api/v1/admin/reports/sales')->assertOk()->json('data');
        $this->assertSame('2026-11-12', $data['date_from']);
        $this->assertSame('2026-12-11', $data['date_to']);
        $this->assertCount(30, $data['rows']);
    }

    public function test_the_migration_gives_reports_export_to_super_admin_and_store_manager_only(): void
    {
        Permission::where('name', 'reports.export')->delete();

        $migration = require database_path('migrations/2026_12_17_090417_add_reports_export_permission.php');
        $migration->up();
        $migration->up(); // running it twice changes nothing

        $roles = Role::whereHas('permissions', fn ($query) => $query->where('name', 'reports.export'))->pluck('name')->sort()->values()->all();
        $this->assertSame(['store_manager', 'super_admin'], $roles);
        $this->assertSame(1, Permission::where('name', 'reports.export')->count());
    }
}
