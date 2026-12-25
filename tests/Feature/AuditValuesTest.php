<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Coupon;
use App\Models\FlashSale;
use App\Models\ProductAttribute;
use App\Models\User;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

// W1: coupon and flash sale edits keep the OLD and NEW values (not only the field names).
// W2: attribute and attribute value changes write an audit entry.
// (MySQL stores metadata as JSON and may reorder keys, so arrays are compared with assertEquals.)
class AuditValuesTest extends TestCase
{
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-12-10 12:00:00', 'UTC'));
        $this->admin = $this->makeStaff('super_admin');
        Sanctum::actingAs($this->admin);
    }

    // The newest entry for an action, checked to be by the admin
    private function entry(string $action): AuditLog
    {
        $log = AuditLog::where('action', $action)->latest('id')->first();

        $this->assertNotNull($log, "No audit entry for {$action}");
        $this->assertSame($this->admin->id, $log->user_id);

        return $log;
    }

    // ---- W1: coupons ----

    public function test_a_coupon_edit_keeps_the_old_and_new_values(): void
    {
        $coupon = Coupon::create([
            'code' => 'SAVE10', 'type' => 'percent', 'value' => 10,
            'usage_limit' => 100, 'is_active' => true, 'description' => 'Old text',
        ]);

        // The admin form sends every field (only the changed ones are recorded)
        $this->patchJson("/api/v1/admin/coupons/{$coupon->id}", [
            'type' => 'percent',
            'value' => 15,
            'usage_limit' => 50,
            'is_active' => false,
            'description' => 'A longer text that is only named, never copied.',
        ])->assertOk();

        $metadata = $this->entry('coupon.updated')->metadata;
        $changes = $metadata['changes'];

        $this->assertEquals(['from' => 10.0, 'to' => 15.0], $changes['value']);
        $this->assertEquals(['from' => 100, 'to' => 50], $changes['usage_limit']);
        $this->assertEquals(['from' => true, 'to' => false], $changes['is_active']);
        // A free text is named only (it can be long), never copied
        $this->assertContains('description', $metadata['fields']);
        $this->assertArrayNotHasKey('description', $changes);
        // Fields that did not change are not listed
        $this->assertArrayNotHasKey('discount_type', $changes);
        $this->assertArrayNotHasKey('updated_at', $changes);
    }

    public function test_a_coupon_type_change_is_recorded_as_discount_type(): void
    {
        // "type" is already the audit page's label for report exports ("Report"),
        // so the coupon's fixed/percent is recorded as discount_type
        $coupon = Coupon::create(['code' => 'TYPE5', 'type' => 'fixed', 'value' => 5, 'is_active' => true]);

        $this->patchJson("/api/v1/admin/coupons/{$coupon->id}", ['type' => 'percent', 'value' => 5])->assertOk();

        $metadata = $this->entry('coupon.updated')->metadata;
        $this->assertEquals(['from' => 'fixed', 'to' => 'percent'], $metadata['changes']['discount_type']);
        $this->assertArrayNotHasKey('type', $metadata['changes']);
    }

    public function test_a_coupon_edit_that_changes_nothing_writes_no_entry(): void
    {
        $coupon = Coupon::create(['code' => 'SAME5', 'type' => 'fixed', 'value' => 5, 'is_active' => true]);

        $this->patchJson("/api/v1/admin/coupons/{$coupon->id}", ['type' => 'fixed', 'value' => 5])->assertOk();

        $this->assertSame(0, AuditLog::where('action', 'coupon.updated')->count());
    }

    // ---- W1: flash sales ----

    public function test_a_new_flash_sale_records_each_product_with_its_discount(): void
    {
        $phone = $this->makeProduct();
        $case = $this->makeProduct();

        $this->postJson('/api/v1/admin/flash-sales', [
            'name' => 'Weekend Sale',
            'starts_at' => '2026-12-12T00:00:00Z',
            'ends_at' => '2026-12-13T00:00:00Z',
            'products' => [
                ['product_id' => $phone->id, 'discount_type' => 'percent', 'discount_value' => 25],
                ['product_id' => $case->id, 'discount_type' => 'fixed', 'discount_value' => 3],
            ],
        ])->assertCreated();

        $this->assertEquals([
            ['product_id' => $phone->id, 'discount_type' => 'percent', 'discount_value' => 25.0],
            ['product_id' => $case->id, 'discount_type' => 'fixed', 'discount_value' => 3.0],
        ], $this->entry('flash_sale.created')->metadata['products']);
    }

    public function test_a_flash_sale_edit_keeps_old_and_new_dates_and_discounts(): void
    {
        $phone = $this->makeProduct();
        $case = $this->makeProduct();
        $sale = FlashSale::create([
            'name' => '12.12 Sale',
            'starts_at' => Carbon::parse('2026-12-12 00:00', 'UTC'),
            'ends_at' => Carbon::parse('2026-12-13 00:00', 'UTC'),
            'is_active' => true,
        ]);
        $sale->items()->create(['product_id' => $phone->id, 'discount_type' => 'percent', 'discount_value' => 20]);

        $this->patchJson("/api/v1/admin/flash-sales/{$sale->id}", [
            'ends_at' => '2026-12-14T00:00:00Z',
            'products' => [
                ['product_id' => $phone->id, 'discount_type' => 'percent', 'discount_value' => 30],
                ['product_id' => $case->id, 'discount_type' => 'fixed', 'discount_value' => 2],
            ],
        ])->assertOk();

        $metadata = $this->entry('flash_sale.updated')->metadata;
        $changes = $metadata['changes'];
        $this->assertEqualsCanonicalizing(['ends_at', 'products'], $metadata['fields']);

        $this->assertEquals([
            'from' => '2026-12-13T00:00:00+00:00',
            'to' => '2026-12-14T00:00:00+00:00',
        ], $changes['ends_at']);
        $this->assertEquals([
            'from' => [
                ['product_id' => $phone->id, 'discount_type' => 'percent', 'discount_value' => 20.0],
            ],
            'to' => [
                ['product_id' => $phone->id, 'discount_type' => 'percent', 'discount_value' => 30.0],
                ['product_id' => $case->id, 'discount_type' => 'fixed', 'discount_value' => 2.0],
            ],
        ], $metadata['products']);
        $this->assertArrayNotHasKey('products', $changes);
        $this->assertArrayNotHasKey('starts_at', $changes);
        $this->assertArrayNotHasKey('name', $changes);
    }

    // ---- W2: attributes and their values ----

    public function test_attribute_create_edit_and_delete_are_recorded(): void
    {
        $id = $this->postJson('/api/v1/admin/attributes', ['name' => 'Material'])
            ->assertCreated()->json('data.id');

        $created = $this->entry('attribute.created');
        $this->assertSame($id, $created->subject_id);
        $this->assertSame('Material', $created->metadata['name']);

        $this->patchJson("/api/v1/admin/attributes/{$id}", ['name' => 'Fabric', 'name_km' => 'ក្រណាត់'])->assertOk();
        $this->assertEquals([
            'name' => ['from' => 'Material', 'to' => 'Fabric'],
            'name_km' => ['from' => null, 'to' => 'ក្រណាត់'],
        ], $this->entry('attribute.updated')->metadata['changes']);

        $this->deleteJson("/api/v1/admin/attributes/{$id}")->assertOk();
        $deleted = $this->entry('attribute.deleted');
        $this->assertSame($id, $deleted->subject_id);
        $this->assertSame('Fabric', $deleted->metadata['name']);
    }

    public function test_attribute_value_create_edit_and_delete_are_recorded(): void
    {
        $size = ProductAttribute::create(['name' => 'Size', 'slug' => 'size-audit']);

        $id = $this->postJson("/api/v1/admin/attributes/{$size->id}/values", ['value' => 'XL'])
            ->assertCreated()->json('data.id');

        $created = $this->entry('attribute_value.created');
        $this->assertSame($id, $created->subject_id);
        $this->assertEquals(['attribute' => 'Size', 'value' => 'XL'], $created->metadata);

        $this->patchJson("/api/v1/admin/attributes/{$size->id}/values/{$id}", ['value' => 'XXL'])->assertOk();
        $this->assertEquals(
            ['value' => ['from' => 'XL', 'to' => 'XXL']],
            $this->entry('attribute_value.updated')->metadata['changes'],
        );

        $this->deleteJson("/api/v1/admin/attributes/{$size->id}/values/{$id}")->assertOk();
        $this->assertEquals(['attribute' => 'Size', 'value' => 'XXL'], $this->entry('attribute_value.deleted')->metadata);
    }

    public function test_a_refused_attribute_delete_writes_no_entry(): void
    {
        $size = ProductAttribute::create(['name' => 'Size', 'slug' => 'size-used']);
        $value = $size->values()->create(['value' => 'M']);
        $product = $this->makeProduct(['has_variants' => true, 'stock_quantity' => 0]);
        $variant = $product->variants()->create(['sku' => 'USED-M', 'stock_quantity' => 1, 'is_active' => true]);
        $variant->values()->attach($value->id);

        $this->deleteJson("/api/v1/admin/attributes/{$size->id}")->assertStatus(409);
        $this->deleteJson("/api/v1/admin/attributes/{$size->id}/values/{$value->id}")->assertStatus(409);

        $this->assertSame(0, AuditLog::whereIn('action', ['attribute.deleted', 'attribute_value.deleted'])->count());
    }
}
