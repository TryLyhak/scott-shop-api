<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\DeliveryZone;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AuditTest extends TestCase
{
    public function test_only_the_super_admin_can_read_the_audit_trail(): void
    {
        $this->getJson('/api/v1/admin/audit-logs')->assertUnauthorized();

        $others = [
            $this->makeCustomer(),
            $this->makeStaff('store_manager'),
            $this->makeStaff('product_manager'),
            $this->makeStaff('order_staff'),
            $this->makeStaff('customer_support'),
        ];

        foreach ($others as $user) {
            Sanctum::actingAs($user);
            $this->getJson('/api/v1/admin/audit-logs')->assertForbidden();
        }

        Sanctum::actingAs($this->makeStaff('super_admin'));
        $this->getJson('/api/v1/admin/audit-logs')->assertOk();
    }

    public function test_deactivating_and_activating_a_customer_is_recorded_once_each(): void
    {
        $customer = $this->makeCustomer(['email' => 'alice@test.com']);
        $admin = $this->makeStaff('super_admin');

        Sanctum::actingAs($admin);

        $this->patchJson("/api/v1/admin/customers/{$customer->id}/status", ['is_active' => false])->assertOk();

        $log = AuditLog::where('action', 'customer.deactivated')->firstOrFail();
        $this->assertSame($admin->id, $log->user_id);
        $this->assertSame('user', $log->subject_type);
        $this->assertSame($customer->id, $log->subject_id);
        $this->assertStringContainsString('alice@test.com', $log->description);
        $this->assertNotNull($log->ip_address);
        $this->assertNotNull($log->fresh()->created_at);

        // Repeating it adds nothing
        $this->patchJson("/api/v1/admin/customers/{$customer->id}/status", ['is_active' => false])->assertOk();
        $this->assertSame(1, AuditLog::where('action', 'customer.deactivated')->count());

        $this->patchJson("/api/v1/admin/customers/{$customer->id}/status", ['is_active' => true])->assertOk();
        $this->assertSame(1, AuditLog::where('action', 'customer.activated')->count());
    }

    public function test_a_delivery_fee_change_is_recorded_with_old_and_new_values(): void
    {
        $zone = DeliveryZone::where('name', 'Phnom Penh')->firstOrFail();
        $admin = $this->makeStaff('super_admin');

        Sanctum::actingAs($admin);

        $this->patchJson("/api/v1/admin/delivery-zones/{$zone->id}", ['fee' => 2])->assertOk();

        $log = AuditLog::where('action', 'delivery_zone.updated')->firstOrFail();
        $this->assertSame($admin->id, $log->user_id);
        $this->assertSame('delivery_zone', $log->subject_type);
        $this->assertSame($zone->id, $log->subject_id);
        $this->assertEquals(1.5, $log->metadata['changes']['fee']['from']);
        $this->assertEquals(2, $log->metadata['changes']['fee']['to']);

        // The same fee again changes nothing and adds no entry
        $this->patchJson("/api/v1/admin/delivery-zones/{$zone->id}", ['fee' => 2])->assertOk();
        $this->assertSame(1, AuditLog::where('action', 'delivery_zone.updated')->count());

        // Switching the zone off is recorded too
        $this->patchJson("/api/v1/admin/delivery-zones/{$zone->id}", ['is_active' => false])->assertOk();
        $this->assertSame(2, AuditLog::where('action', 'delivery_zone.updated')->count());
    }

    public function test_deleting_a_product_is_recorded_but_a_refused_delete_is_not(): void
    {
        $unused = $this->makeProduct(['name' => 'Old Lamp', 'sku' => 'LAMP-1']);
        $sold = $this->makeProduct();
        $this->placeOrder($this->makeCustomer(), $sold, 1);

        $admin = $this->makeStaff('super_admin');
        Sanctum::actingAs($admin);

        // A product that was ordered cannot be deleted, and leaves no entry
        $this->deleteJson("/api/v1/admin/products/{$sold->id}")->assertStatus(409);
        $this->assertSame(0, AuditLog::where('action', 'product.deleted')->count());

        $this->deleteJson("/api/v1/admin/products/{$unused->id}")->assertOk();

        $log = AuditLog::where('action', 'product.deleted')->firstOrFail();
        $this->assertSame($admin->id, $log->user_id);
        $this->assertStringContainsString('Old Lamp', $log->description);
        $this->assertSame($unused->id, $log->metadata['product_id']);
        $this->assertSame('LAMP-1', $log->metadata['sku']);
        $this->assertNull($log->subject_id);
    }

    public function test_refused_and_failed_actions_leave_no_entry(): void
    {
        $customer = $this->makeCustomer();

        // A role without the permission is refused
        Sanctum::actingAs($this->makeStaff('customer_support'));
        $this->patchJson("/api/v1/admin/customers/{$customer->id}/status", ['is_active' => false])->assertForbidden();

        // An invalid request is refused
        Sanctum::actingAs($this->makeStaff('super_admin'));
        $this->patchJson("/api/v1/admin/customers/{$customer->id}/status", ['is_active' => 'banana'])->assertUnprocessable();

        $this->assertDatabaseCount('audit_logs', 0);
        $this->assertTrue((bool) $customer->fresh()->is_active);
    }

    public function test_a_line_written_by_a_command_is_shown_as_the_system_not_as_a_deleted_account(): void
    {
        $admin = $this->makeStaff('super_admin');
        $gone = $this->makeStaff('product_manager');
        $audit = app(AuditLogger::class);

        // A command marks its own lines (no staff member is signed in while it runs)
        AuditLogger::asSystem(fn () => $audit->record(null, 'catalog.reset', 'Reset the catalog.', null, ['added' => 27]));
        $audit->record(null, 'system.timestamps_fixed', 'Fixed the times.'); // older system lines
        $audit->record($gone, 'product.created', 'Created the product X (draft).');
        $gone->delete(); // the account of this line no longer exists (its user_id becomes empty)

        Sanctum::actingAs($admin);
        $rows = collect($this->getJson('/api/v1/admin/audit-logs')->assertOk()->json('data'))->keyBy('action');

        $this->assertNull($rows['catalog.reset']['actor']);
        $this->assertTrue($rows['catalog.reset']['by_system']);
        $this->assertSame(['added' => 27], $rows['catalog.reset']['metadata'], 'the mark is not shown in the details');
        $this->assertTrue($rows['system.timestamps_fixed']['by_system']);
        $this->assertNull($rows['product.created']['actor']);
        $this->assertFalse($rows['product.created']['by_system'], 'a deleted account stays "Deleted account"');

        // Outside asSystem() nothing is marked
        $audit->record(null, 'catalog.other', 'Not a command.');
        $this->assertNull(AuditLog::where('action', 'catalog.other')->sole()->metadata);
    }

    public function test_the_trail_can_be_filtered_and_shows_who_did_it(): void
    {
        $admin = $this->makeStaff('super_admin');
        $other = $this->makeStaff('super_admin');

        $first = AuditLog::create(['user_id' => $admin->id, 'action' => 'customer.deactivated', 'description' => 'Deactivated the customer account alice@test.com']);
        $second = AuditLog::create(['user_id' => $other->id, 'action' => 'staff.created', 'description' => 'Created the staff account bob@test.com']);
        $old = AuditLog::create(['user_id' => $admin->id, 'action' => 'delivery_zone.updated', 'description' => 'Changed the delivery zone Phnom Penh: fee']);

        // Entries cannot be changed through the model, so the date is set directly in the database
        DB::table('audit_logs')->where('id', $old->id)->update(['created_at' => now()->subDays(10)->toDateTimeString()]);

        Sanctum::actingAs($admin);

        $ids = fn (string $query) => collect($this->getJson("/api/v1/admin/audit-logs?{$query}")->assertOk()->json('data'))
            ->pluck('id')->all();

        // Newest first
        $this->assertSame([$second->id, $first->id, $old->id], $ids(''));

        $this->assertSame([$second->id], $ids('action=staff.created'));
        $this->assertSame([$second->id], $ids('user_id='.$other->id));
        $this->assertSame([$first->id], $ids('search=alice'));

        $fiveDaysAgo = now()->subDays(5)->toDateString();
        $this->assertSame([$second->id, $first->id], $ids('date_from='.$fiveDaysAgo));
        $this->assertSame([$old->id], $ids('date_to='.$fiveDaysAgo));

        // Who did it
        $this->getJson('/api/v1/admin/audit-logs')
            ->assertJsonPath('data.0.actor.email', $other->email)
            ->assertJsonPath('data.0.actor.name', $other->name);

        $this->getJson('/api/v1/admin/audit-logs?per_page=2')
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.total', 3);

        $this->getJson('/api/v1/admin/audit-logs?per_page=500')->assertUnprocessable();
        $this->getJson("/api/v1/admin/audit-logs?date_from={$fiveDaysAgo}&date_to=2000-01-01")->assertUnprocessable();
    }

    // Review finding Q1: the date filter uses Phnom Penh days (UTC+7), not UTC days
    public function test_the_date_filter_uses_phnom_penh_days(): void
    {
        $admin = $this->makeStaff('super_admin');
        $early = AuditLog::create(['user_id' => $admin->id, 'action' => 'staff.created', 'description' => 'Early']);
        $late = AuditLog::create(['user_id' => $admin->id, 'action' => 'staff.created', 'description' => 'Late']);

        // 06:00 on the 12th and 01:00 on the 13th in Phnom Penh (entries are changed directly in the database)
        DB::table('audit_logs')->where('id', $early->id)->update(['created_at' => '2026-12-11 23:00:00']);
        DB::table('audit_logs')->where('id', $late->id)->update(['created_at' => '2026-12-12 18:00:00']);

        Sanctum::actingAs($admin);

        $ids = fn (string $query) => collect($this->getJson("/api/v1/admin/audit-logs?{$query}")->assertOk()->json('data'))
            ->pluck('id')->all();

        $this->assertSame([$early->id], $ids('date_from=2026-12-12&date_to=2026-12-12'));
        $this->assertSame([$late->id], $ids('date_from=2026-12-13&date_to=2026-12-13'));
        $this->assertSame([], $ids('date_to=2026-12-11'));
    }

    public function test_an_audit_entry_can_never_be_changed_or_deleted(): void
    {
        $log = AuditLog::create(['action' => 'test.entry', 'description' => 'Original']);

        $this->assertFalse($log->update(['description' => 'Changed']));
        $this->assertFalse($log->delete());

        $this->assertDatabaseHas('audit_logs', ['id' => $log->id, 'description' => 'Original']);
    }
}
