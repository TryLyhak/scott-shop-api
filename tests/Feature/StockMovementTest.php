<?php

namespace Tests\Feature;

use App\Models\AttributeValue;
use App\Models\Order;
use App\Models\Product;
use App\Models\Role;
use App\Models\StockMovement;
use App\Services\OrderService;
use Database\Seeders\AttributeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class StockMovementTest extends TestCase
{
    use RefreshDatabase;

    private function variantProduct(int $stock = 10): array
    {
        $this->seed(AttributeSeeder::class);
        $product = $this->makeProduct(['has_variants' => true, 'price' => 20]);
        $variant = $product->variants()->create(['sku' => 'VAR-'.Str::random(6), 'stock_quantity' => $stock]);
        $medium = AttributeValue::query()
            ->where('value', 'M')
            ->whereHas('attribute', fn ($query) => $query->where('slug', 'size'))
            ->value('id');
        $variant->values()->sync([$medium]);

        return [$product, $variant->fresh()];
    }

    private function adjust(Product $product, array $data): TestResponse
    {
        return $this->postJson("/api/v1/admin/products/{$product->id}/stock-adjustments", $data);
    }

    private function movements(string $reason): Collection
    {
        return StockMovement::where('reason', $reason)->get();
    }

    // ---- Orders write the history ----

    public function test_placing_an_order_records_the_stock_taken(): void
    {
        $product = $this->makeProduct(['stock_quantity' => 10]);
        $order = $this->placeOrder($this->makeCustomer(), $product, 3);

        $movement = $this->movements('order_placed')->sole();
        $this->assertSame($product->id, $movement->product_id);
        $this->assertSame($order->id, $movement->order_id);
        $this->assertSame(-3, $movement->change);
        $this->assertSame(10, $movement->quantity_before);
        $this->assertSame(7, $movement->quantity_after);
        $this->assertNull($movement->user_id); // an order did it, not a staff member
        $this->assertSame(7, $product->fresh()->stock_quantity);
    }

    public function test_an_option_line_records_the_option_and_its_name(): void
    {
        [$product, $variant] = $this->variantProduct(5);
        $customer = $this->makeCustomer();
        $customer->cart()->firstOrCreate()->items()->create([
            'product_id' => $product->id, 'variant_id' => $variant->id, 'quantity' => 2,
        ]);
        Sanctum::actingAs($customer);
        $this->postJson('/api/v1/checkout', $this->withExpectedTotal($customer, [
            'address_id' => $this->makeAddress($customer)->id,
            'payment_method' => 'cod',
            'idempotency_key' => Str::random(24),
        ]))->assertCreated();

        $movement = $this->movements('order_placed')->sole();
        $this->assertSame($variant->id, $movement->variant_id);
        $this->assertSame('M', $movement->variant_label);
        $this->assertSame(5, $movement->quantity_before);
        $this->assertSame(3, $movement->quantity_after);
        $this->assertSame(3, $variant->fresh()->stock_quantity);
    }

    public function test_the_same_checkout_sent_twice_takes_the_stock_once(): void
    {
        $product = $this->makeProduct(['stock_quantity' => 10]);
        $customer = $this->makeCustomer();
        $address = $this->makeAddress($customer);
        $this->putInCart($customer, $product, 2);
        Sanctum::actingAs($customer);
        $body = ['address_id' => $address->id, 'payment_method' => 'cod', 'expected_total' => 21.5, 'idempotency_key' => 'same-key-123456789012'];

        $this->postJson('/api/v1/checkout', $body)->assertCreated();
        $this->postJson('/api/v1/checkout', $body)->assertOk(); // the first order again

        $this->assertSame(1, Order::count());
        $this->assertCount(1, $this->movements('order_placed'));
        $this->assertSame(8, $product->fresh()->stock_quantity);
    }

    public function test_cancelling_puts_the_stock_back_once_even_when_tried_twice(): void
    {
        $product = $this->makeProduct(['stock_quantity' => 10]);
        $customer = $this->makeCustomer();
        $order = $this->placeOrder($customer, $product, 4);

        Sanctum::actingAs($customer);
        $this->postJson("/api/v1/orders/{$order->id}/cancel")->assertOk();
        $this->postJson("/api/v1/orders/{$order->id}/cancel")->assertUnprocessable();

        // Staff and the expiry job cannot cancel it again either
        Sanctum::actingAs($this->makeStaff('super_admin'));
        $this->patchJson("/api/v1/admin/orders/{$order->id}/status", ['status' => 'cancelled'])->assertUnprocessable();
        $this->assertFalse(app(OrderService::class)->expireUnpaid($order->id));

        $back = $this->movements('order_cancelled')->sole();
        $this->assertSame(4, $back->change);
        $this->assertSame(6, $back->quantity_before);
        $this->assertSame(10, $back->quantity_after);
        $this->assertSame($order->id, $back->order_id);
        $this->assertSame(10, $product->fresh()->stock_quantity);
    }

    public function test_a_staff_cancel_names_the_staff_member(): void
    {
        $product = $this->makeProduct(['stock_quantity' => 10]);
        $order = $this->placeOrder($this->makeCustomer(), $product, 1);
        $staff = $this->makeStaff('super_admin');

        Sanctum::actingAs($staff);
        $this->patchJson("/api/v1/admin/orders/{$order->id}/status", ['status' => 'cancelled'])->assertOk();

        $this->assertSame($staff->id, $this->movements('order_cancelled')->sole()->user_id);
    }

    public function test_an_expired_online_order_records_order_expired_once(): void
    {
        $product = $this->makeProduct(['stock_quantity' => 10]);
        $order = $this->placeOrder($this->makeCustomer(), $product, 2, ['payment_method' => 'khqr']);
        $order->update(['payment_expires_at' => now()->subMinute()]);

        $this->assertTrue(app(OrderService::class)->expireUnpaid($order->id));
        $this->assertFalse(app(OrderService::class)->expireUnpaid($order->id)); // the job runs again

        $this->assertCount(1, $this->movements('order_expired'));
        $this->assertCount(0, $this->movements('order_cancelled'));
        $this->assertSame(10, $product->fresh()->stock_quantity);
    }

    // ---- Starting stock ----

    public function test_a_new_product_and_a_new_option_record_their_starting_stock(): void
    {
        $this->seed(AttributeSeeder::class);
        $staff = $this->makeStaff('product_manager');
        Sanctum::actingAs($staff);

        $productId = $this->postJson('/api/v1/admin/products', [
            'category_id' => $this->makeProduct()->category_id,
            'name' => 'Stock Start Mug',
            'price' => 5,
            'stock_quantity' => 12,
        ])->assertCreated()->json('data.id');

        $start = $this->movements('product_created')->sole();
        $this->assertSame($productId, $start->product_id);
        $this->assertSame(0, $start->quantity_before);
        $this->assertSame(12, $start->quantity_after);
        $this->assertSame($staff->id, $start->user_id);

        [$withOptions] = $this->variantProduct();
        $small = AttributeValue::query()->where('value', 'S')
            ->whereHas('attribute', fn ($query) => $query->where('slug', 'size'))->value('id');
        $this->postJson("/api/v1/admin/products/{$withOptions->id}/variants", [
            'sku' => 'START-S',
            'stock_quantity' => 7,
            'attribute_value_ids' => [$small],
        ])->assertCreated();

        $optionStart = $this->movements('variant_created')->sole();
        $this->assertSame('S', $optionStart->variant_label);
        $this->assertSame(7, $optionStart->quantity_after);
    }

    public function test_stock_can_no_longer_be_edited_in_the_product_or_option_form(): void
    {
        [$withOptions, $variant] = $this->variantProduct();
        $product = $this->makeProduct(['stock_quantity' => 10]);
        Sanctum::actingAs($this->makeStaff('super_admin'));

        $this->patchJson("/api/v1/admin/products/{$product->id}", ['stock_quantity' => 50])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('stock_quantity');
        $this->patchJson("/api/v1/admin/products/{$withOptions->id}/variants/{$variant->id}", ['stock_quantity' => 50])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('stock_quantity');

        $this->assertSame(10, $product->fresh()->stock_quantity);
        $this->assertSame(10, $variant->fresh()->stock_quantity);
        $this->assertSame(0, StockMovement::count());
    }

    // ---- Adjust stock by hand ----

    public function test_staff_adjust_a_product_with_a_reason_and_it_is_audited(): void
    {
        $product = $this->makeProduct(['stock_quantity' => 10]);
        $staff = $this->makeStaff('product_manager');
        Sanctum::actingAs($staff);

        $this->adjust($product, ['change' => 15, 'expected_quantity' => 10, 'reason' => 'Delivery from the supplier'])
            ->assertCreated()
            ->assertJsonPath('data.quantity_before', 10)
            ->assertJsonPath('data.quantity_after', 25)
            ->assertJsonPath('data.reason', 'manual_adjust')
            ->assertJsonPath('data.note', 'Delivery from the supplier')
            ->assertJsonPath('data.staff.id', $staff->id);

        $this->assertSame(25, $product->fresh()->stock_quantity);
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $staff->id,
            'action' => 'stock.adjusted',
            'subject_type' => 'product',
            'subject_id' => $product->id,
        ]);
    }

    public function test_staff_adjust_an_option(): void
    {
        [$product, $variant] = $this->variantProduct(10);
        Sanctum::actingAs($this->makeStaff('store_manager'));

        $this->adjust($product, ['variant_id' => $variant->id, 'change' => -2, 'expected_quantity' => 10, 'reason' => 'Two broken'])
            ->assertCreated()
            ->assertJsonPath('data.variant_label', 'M');

        $this->assertSame(8, $variant->fresh()->stock_quantity);
    }

    public function test_an_adjustment_is_refused_when_it_does_not_fit_the_product(): void
    {
        [$withOptions, $variant] = $this->variantProduct();
        [$otherProduct, $otherVariant] = $this->variantProduct();
        $plain = $this->makeProduct(['stock_quantity' => 3]);
        Sanctum::actingAs($this->makeStaff('super_admin'));
        $reason = ['reason' => 'Count correction'];

        // An option is required, must belong to the product, and a plain product has none
        $this->adjust($withOptions, ['change' => 1, 'expected_quantity' => 10] + $reason)->assertJsonValidationErrors('variant_id');
        $this->adjust($withOptions, ['variant_id' => $otherVariant->id, 'change' => 1, 'expected_quantity' => 10] + $reason)->assertJsonValidationErrors('variant_id');
        $this->adjust($plain, ['variant_id' => $variant->id, 'change' => 1, 'expected_quantity' => 3] + $reason)->assertJsonValidationErrors('variant_id');

        // Below zero, zero, and no reason
        $this->adjust($plain, ['change' => -4, 'expected_quantity' => 3] + $reason)->assertJsonValidationErrors('change');
        $this->adjust($plain, ['change' => 0, 'expected_quantity' => 3] + $reason)->assertJsonValidationErrors('change');
        $this->adjust($plain, ['change' => 1, 'expected_quantity' => 3])->assertJsonValidationErrors('reason');

        $this->assertSame(3, $plain->fresh()->stock_quantity);
        $this->assertSame(10, $variant->fresh()->stock_quantity);
        $this->assertSame(0, StockMovement::count());
    }

    public function test_the_same_adjustment_sent_twice_changes_the_stock_once(): void
    {
        $product = $this->makeProduct(['stock_quantity' => 10]);
        Sanctum::actingAs($this->makeStaff('super_admin'));
        $body = ['change' => 5, 'expected_quantity' => 10, 'reason' => 'Delivery'];

        $this->adjust($product, $body)->assertCreated();
        // A double click: the stock is no longer 10, so nothing happens
        $this->adjust($product, $body)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('expected_quantity');

        $this->assertSame(15, $product->fresh()->stock_quantity);
        $this->assertCount(1, $this->movements('manual_adjust'));
    }

    public function test_two_staff_working_from_the_same_old_number_cannot_overwrite_each_other(): void
    {
        $product = $this->makeProduct(['stock_quantity' => 10]);
        // Both opened the dialog when the stock was 10
        Sanctum::actingAs($this->makeStaff('super_admin'));
        $this->adjust($product, ['change' => -3, 'expected_quantity' => 10, 'reason' => 'Damaged'])->assertCreated();

        // Meanwhile a customer orders 2
        $this->placeOrder($this->makeCustomer(), $product, 2);

        Sanctum::actingAs($this->makeStaff('store_manager'));
        $this->adjust($product, ['change' => 20, 'expected_quantity' => 10, 'reason' => 'Delivery'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('expected_quantity');

        // With the number they see now (5), it works
        $this->adjust($product, ['change' => 20, 'expected_quantity' => 5, 'reason' => 'Delivery'])->assertCreated();

        $this->assertSame(25, $product->fresh()->stock_quantity);
        // Every change is in the history, and each "after" is the next "before"
        $chain = StockMovement::where('product_id', $product->id)->orderBy('id')->get();
        $this->assertSame([[10, 7], [7, 5], [5, 25]], $chain->map(fn ($row) => [$row->quantity_before, $row->quantity_after])->all());
    }

    public function test_the_adjustment_locks_the_row_and_reads_the_newest_stock(): void
    {
        $product = $this->makeProduct(['stock_quantity' => 10]);
        Sanctum::actingAs($this->makeStaff('super_admin'));

        // The stock changed in the database after the request's product was loaded
        DB::table('products')->where('id', $product->id)->update(['stock_quantity' => 4]);

        $this->adjust($product, ['change' => 1, 'expected_quantity' => 4, 'reason' => 'Recount'])
            ->assertCreated()
            ->assertJsonPath('data.quantity_before', 4)
            ->assertJsonPath('data.quantity_after', 5);
    }

    // ---- Permissions ----

    public function test_only_staff_with_the_right_permission_see_or_change_stock(): void
    {
        $product = $this->makeProduct(['stock_quantity' => 10]);
        $body = ['change' => 1, 'expected_quantity' => 10, 'reason' => 'Test'];

        Sanctum::actingAs($this->makeStaff('order_staff')); // no inventory permissions
        $this->getJson('/api/v1/admin/stock-movements')->assertForbidden();
        $this->adjust($product, $body)->assertForbidden();

        Sanctum::actingAs($this->makeCustomer());
        $this->adjust($product, $body)->assertForbidden();

        $this->assertSame(10, $product->fresh()->stock_quantity);
    }

    public function test_the_default_roles_with_inventory_adjust(): void
    {
        foreach (['super_admin' => true, 'store_manager' => true, 'product_manager' => true, 'order_staff' => false, 'customer_support' => false] as $role => $allowed) {
            $this->assertSame($allowed, $this->makeStaff($role)->hasPermission('inventory.adjust'), $role);
        }
    }

    public function test_the_permission_migration_only_adds_and_keeps_other_role_changes(): void
    {
        // An existing database: the permission is not there yet, and an admin removed
        // "inventory.update" from the product manager in the Roles screen
        DB::table('permissions')->where('name', 'inventory.adjust')->delete();
        $productManager = Role::where('name', 'product_manager')->first();
        $productManager->permissions()->detach(DB::table('permissions')->where('name', 'inventory.update')->value('id'));

        $migration = require database_path('migrations/2026_12_12_174946_add_inventory_adjust_permission.php');
        $migration->up();
        $migration->up(); // running it twice is harmless

        $this->assertSame(1, DB::table('permissions')->where('name', 'inventory.adjust')->count());
        $this->assertTrue($this->makeStaff('product_manager')->hasPermission('inventory.adjust'));
        $this->assertTrue($this->makeStaff('store_manager')->hasPermission('inventory.adjust'));
        $this->assertFalse($this->makeStaff('order_staff')->hasPermission('inventory.adjust'));
        // The admin's own change stays
        $this->assertFalse($this->makeStaff('product_manager')->hasPermission('inventory.update'));
    }

    // ---- The history list ----

    public function test_the_history_list_filters_and_uses_phnom_penh_days(): void
    {
        $product = $this->makeProduct(['stock_quantity' => 10, 'name' => 'Filter Lamp']);
        $other = $this->makeProduct(['stock_quantity' => 10, 'name' => 'Other Cup']);
        $order = $this->placeOrder($this->makeCustomer(), $product, 1);
        Sanctum::actingAs($this->makeStaff('product_manager'));
        $this->adjust($other, ['change' => 2, 'expected_quantity' => 10, 'reason' => 'Delivery'])->assertCreated();

        // 2026-12-12 17:30 UTC is already 13 December 00:30 in Phnom Penh
        StockMovement::where('reason', 'manual_adjust')->update(['created_at' => Carbon::parse('2026-12-12 17:30:00', 'UTC')]);
        StockMovement::where('reason', 'order_placed')->update(['created_at' => Carbon::parse('2026-12-12 16:30:00', 'UTC')]);

        $this->getJson('/api/v1/admin/stock-movements?date_from=2026-12-13&date_to=2026-12-13')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.reason', 'manual_adjust');
        $this->getJson('/api/v1/admin/stock-movements?date_to=2026-12-12')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.reason', 'order_placed');

        $this->getJson('/api/v1/admin/stock-movements?search=Filter')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.product.name', 'Filter Lamp');
        $this->getJson('/api/v1/admin/stock-movements?reason=order_placed')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.order.order_number', $order->order_number);
        $this->getJson('/api/v1/admin/stock-movements?order='.$order->order_number)
            ->assertOk()->assertJsonCount(1, 'data');
        $this->getJson("/api/v1/admin/stock-movements?product_id={$other->id}")
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.note', 'Delivery');

        $this->getJson('/api/v1/admin/stock-movements?reason=nonsense')->assertJsonValidationErrors('reason');
        $this->getJson('/api/v1/admin/stock-movements?date_from=13-12-2026')->assertJsonValidationErrors('date_from');
    }
}
