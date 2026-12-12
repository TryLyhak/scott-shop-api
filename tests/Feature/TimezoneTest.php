<?php

namespace Tests\Feature;

use App\Console\Commands\FixLocalTimestamps;
use App\Models\AuditLog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TimezoneTest extends TestCase
{
    // Reads a stored time exactly as MySQL gives it, and checks it is "now" in UTC
    private function assertStoredNearNowUtc(string $table, int $id): void
    {
        $raw = DB::table($table)->where('id', $id)->value('created_at');
        $stored = CarbonImmutable::parse($raw, 'UTC');

        $this->assertLessThan(
            10,
            abs($stored->diffInSeconds(CarbonImmutable::now('UTC'))),
            "{$table}.created_at is {$raw}, which is not now in UTC"
        );
    }

    public function test_the_mysql_connection_uses_utc(): void
    {
        $this->assertSame('+00:00', DB::selectOne('SELECT @@session.time_zone AS tz')->tz);
    }

    public function test_new_status_history_and_audit_rows_are_stamped_now_in_utc(): void
    {
        $customer = $this->makeCustomer();
        $order = $this->placeOrder($customer, $this->makeProduct());

        // The first history row ("Order placed")
        $this->assertStoredNearNowUtc('order_status_histories', $order->statusHistories()->value('id'));

        // A staff status change adds a second one
        Sanctum::actingAs($this->makeStaff('super_admin'));
        $this->patchJson("/api/v1/admin/orders/{$order->id}/status", ['status' => 'confirmed'])->assertOk();
        $this->assertStoredNearNowUtc('order_status_histories', $order->statusHistories()->latest('id')->value('id'));

        // An audited admin action
        $this->patchJson("/api/v1/admin/customers/{$customer->id}/status", ['is_active' => false])->assertOk();
        $this->assertStoredNearNowUtc('audit_logs', AuditLog::where('action', 'customer.deactivated')->value('id'));
    }

    public function test_the_customer_last_order_time_is_sent_in_utc(): void
    {
        $customer = $this->makeCustomer();
        $this->placeOrder($customer, $this->makeProduct());

        Sanctum::actingAs($this->makeStaff('super_admin'));
        $lastOrder = $this->getJson("/api/v1/admin/customers/{$customer->id}")->assertOk()->json('data.last_order_at');

        // "...Z" tells the browser it is UTC, so it can show Phnom Penh time
        $this->assertStringEndsWith('Z', $lastOrder);
        $this->assertLessThan(10, abs(CarbonImmutable::parse($lastOrder)->diffInSeconds(CarbonImmutable::now('UTC'))));
    }

    public function test_the_fix_command_dry_run_changes_nothing(): void
    {
        $customer = $this->makeCustomer();
        $before = DB::table('users')->where('id', $customer->id)->value('created_at');

        $this->artisan('db:fix-local-timestamps', ['--dry-run' => true])->assertSuccessful();

        $this->assertSame($before, DB::table('users')->where('id', $customer->id)->value('created_at'));
        $this->assertSame(0, AuditLog::where('action', FixLocalTimestamps::DONE_ACTION)->count());
    }

    public function test_the_fix_command_refuses_to_run_twice(): void
    {
        $customer = $this->makeCustomer();
        $before = DB::table('users')->where('id', $customer->id)->value('created_at');
        AuditLog::create(['action' => FixLocalTimestamps::DONE_ACTION, 'description' => 'Done before.']);

        $this->artisan('db:fix-local-timestamps')
            ->expectsOutputToContain('Already done')
            ->assertSuccessful();

        $this->assertSame($before, DB::table('users')->where('id', $customer->id)->value('created_at'));
    }
}
