<?php

namespace Tests\Feature;

use App\Models\AttributeValue;
use App\Models\AuditLog;
use App\Models\Category;
use App\Models\User;
use Database\Seeders\AttributeSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

// Every admin change writes an audit entry: products, options, images, categories and orders.
// (MySQL stores metadata as JSON and may reorder keys, so arrays are compared with assertEquals.)
// Entries keep short values only: never a password, a full request or a long text.
class AuditCoverageTest extends TestCase
{
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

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

    public function test_product_create_edit_publish_and_archive_are_recorded(): void
    {
        $category = Category::create(['name' => 'Phones', 'slug' => 'phones']);

        $productId = $this->postJson('/api/v1/admin/products', [
            'category_id' => $category->id,
            'name' => 'Test Phone',
            'price' => 100,
        ])->assertCreated()->json('data.id');

        $created = $this->entry('product.created');
        $this->assertSame($productId, $created->subject_id);
        $this->assertSame('draft', $created->metadata['status']);

        // An edit: the price keeps old and new values, the description is only named
        $this->patchJson("/api/v1/admin/products/{$productId}", [
            'price' => 120,
            'description' => 'A very long secret-free text that must not be copied into the audit trail.',
        ])->assertOk();

        $updated = $this->entry('product.updated');
        $this->assertEqualsCanonicalizing(['price', 'description'], $updated->metadata['fields']);
        $this->assertEquals(100, $updated->metadata['changes']['price']['from']);
        $this->assertEquals(120, $updated->metadata['changes']['price']['to']);
        $this->assertArrayNotHasKey('description', $updated->metadata['changes']);
        $this->assertStringNotContainsString('very long', json_encode($updated->metadata));

        // Publish, then archive: each one its own entry
        $this->patchJson("/api/v1/admin/products/{$productId}", ['status' => 'active'])->assertOk();
        $this->assertEquals(['from' => 'draft', 'to' => 'active'], $this->entry('product.published')->metadata);

        $this->patchJson("/api/v1/admin/products/{$productId}", ['status' => 'archived'])->assertOk();
        $this->assertEquals(['from' => 'active', 'to' => 'archived'], $this->entry('product.archived')->metadata);

        // Saving without a real change adds nothing
        $before = AuditLog::count();
        $this->patchJson("/api/v1/admin/products/{$productId}", ['price' => 120])->assertOk();
        $this->assertSame($before, AuditLog::count());
    }

    public function test_variant_create_and_update_are_recorded(): void
    {
        $this->seed(AttributeSeeder::class);
        $product = $this->makeProduct(['has_variants' => true, 'price' => 20]);
        $medium = AttributeValue::where('value', 'M')->value('id');

        $variantId = $this->postJson("/api/v1/admin/products/{$product->id}/variants", [
            'sku' => 'TS-M',
            'stock_quantity' => 5,
            'attribute_value_ids' => [$medium],
        ])->assertCreated()->json('data.id');

        $created = $this->entry('product_variant.created');
        $this->assertSame($variantId, $created->metadata['variant_id']);
        $this->assertSame('M', $created->metadata['options']);

        // (stock is no longer edited here: it changes through "Adjust stock")
        $this->patchJson("/api/v1/admin/products/{$product->id}/variants/{$variantId}", ['is_active' => false])->assertOk();

        $updated = $this->entry('product_variant.updated');
        $this->assertSame(['is_active'], $updated->metadata['fields']);
        $this->assertEquals(['from' => true, 'to' => false], $updated->metadata['changes']['is_active']);
    }

    public function test_image_upload_main_image_and_delete_are_recorded(): void
    {
        Storage::fake('public');
        $product = $this->makeProduct();

        $images = $this->postJson("/api/v1/admin/products/{$product->id}/images", [
            'images' => [UploadedFile::fake()->image('a.jpg'), UploadedFile::fake()->image('b.png')],
        ])->assertCreated()->json('data');

        $uploaded = $this->entry('product_image.uploaded');
        $this->assertCount(2, $uploaded->metadata['image_ids']);
        $this->assertSame($product->id, $uploaded->subject_id);

        $second = $images[1]['id'];
        $this->patchJson("/api/v1/admin/products/{$product->id}/images/{$second}/main")->assertOk();
        $this->assertSame($second, $this->entry('product_image.main_set')->metadata['image_id']);

        $this->deleteJson("/api/v1/admin/products/{$product->id}/images/{$second}")->assertOk();
        $this->assertTrue($this->entry('product_image.deleted')->metadata['was_main']);
    }

    public function test_category_create_update_and_delete_are_recorded(): void
    {
        $id = $this->postJson('/api/v1/admin/categories', ['name' => 'Garden'])->assertCreated()->json('data.id');
        $this->assertSame($id, $this->entry('category.created')->subject_id);

        $this->patchJson("/api/v1/admin/categories/{$id}", ['name' => 'Garden & Patio'])->assertOk();
        $this->assertEquals(
            ['from' => 'Garden', 'to' => 'Garden & Patio'],
            $this->entry('category.updated')->metadata['changes']['name'],
        );

        $this->deleteJson("/api/v1/admin/categories/{$id}")->assertOk();
        $deleted = $this->entry('category.deleted');
        $this->assertSame($id, $deleted->metadata['category_id']);
        $this->assertNull($deleted->subject_id);

        // A refused delete (the category has products) is not recorded
        $used = Category::create(['name' => 'Used', 'slug' => 'used']);
        $this->makeProduct(['category_id' => $used->id]);
        $this->deleteJson("/api/v1/admin/categories/{$used->id}")->assertStatus(409);
        $this->assertSame(1, AuditLog::where('action', 'category.deleted')->count());
    }

    public function test_order_status_changes_and_cash_are_recorded(): void
    {
        $order = $this->placeOrder($this->makeCustomer(), $this->makeProduct(['price' => 20]));
        Sanctum::actingAs($this->admin);

        foreach (['confirmed', 'processing', 'ready_to_ship', 'shipped'] as $status) {
            $this->patchJson("/api/v1/admin/orders/{$order->id}/status", ['status' => $status, 'note' => 'QA'])->assertOk();
        }

        $this->assertSame(4, AuditLog::where('action', 'order.status_changed')->count());
        $last = $this->entry('order.status_changed');
        $this->assertSame($order->id, $last->subject_id);
        $this->assertSame('ready_to_ship', $last->metadata['from']);
        $this->assertSame('shipped', $last->metadata['to']);
        $this->assertSame($order->order_number, $last->metadata['order_number']);

        $this->postJson("/api/v1/admin/orders/{$order->id}/payments/cod", ['amount' => (float) $order->fresh()->total])->assertOk();
        $cash = $this->entry('order.cod_recorded');
        $this->assertEquals((float) $order->fresh()->total, $cash->metadata['amount']);

        // A staff cancel of another order is recorded too
        $other = $this->placeOrder($this->makeCustomer(), $this->makeProduct());
        Sanctum::actingAs($this->admin);
        $this->patchJson("/api/v1/admin/orders/{$other->id}/status", ['status' => 'cancelled'])->assertOk();
        $this->assertSame('cancelled', $this->entry('order.status_changed')->metadata['to']);
    }

    public function test_the_area_filter_groups_products_options_and_images(): void
    {
        foreach (['product.created', 'product_variant.updated', 'product_image.uploaded', 'coupon.created'] as $action) {
            AuditLog::create(['user_id' => $this->admin->id, 'action' => $action, 'description' => $action]);
        }

        $actions = collect($this->getJson('/api/v1/admin/audit-logs?area=product')->assertOk()->json('data'))->pluck('action');
        $this->assertEqualsCanonicalizing(['product.created', 'product_variant.updated', 'product_image.uploaded'], $actions->all());

        $this->getJson('/api/v1/admin/audit-logs?area=coupon')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/admin/audit-logs?area=nonsense')->assertUnprocessable();
    }

    public function test_banner_changes_have_their_own_area(): void
    {
        foreach (['banner.created', 'banner.reordered', 'product.created'] as $action) {
            AuditLog::create(['user_id' => $this->admin->id, 'action' => $action, 'description' => $action]);
        }

        $actions = collect($this->getJson('/api/v1/admin/audit-logs?area=banner')->assertOk()->json('data'))->pluck('action');
        $this->assertEqualsCanonicalizing(['banner.created', 'banner.reordered'], $actions->all());
    }

    // A new kind of entry must belong to an area, or staff can never filter for it.
    // Reads every audit call in app/ (the action is the 2nd argument of record()).
    public function test_every_recorded_action_belongs_to_an_area(): void
    {
        $prefixes = collect(AuditLog::AREAS)->flatten();
        $actions = collect();
        foreach (File::allFiles(app_path()) as $file) {
            preg_match_all("/->record\(\s*[^,()]+(?:\([^()]*\))?,\s*['\"]([a-z_]+\.[a-z_{}$]+)['\"]/", $file->getContents(), $matches);
            $actions->push(...$matches[1]);
        }

        $this->assertGreaterThan(40, $actions->unique()->count(), 'The search for audit calls found too few: check the pattern.');
        foreach ($actions->unique() as $action) {
            $this->assertTrue(
                $prefixes->contains(fn (string $prefix) => str_starts_with($action, $prefix)),
                "The audit action {$action} has no area in AuditLog::AREAS.",
            );
        }
    }

    public function test_old_entries_show_the_staff_name_instead_of_staff_number(): void
    {
        $agent = $this->makeStaff('customer_support');
        $agent->update(['name' => 'Dara Support']);
        AuditLog::create([
            'user_id' => $this->admin->id,
            'action' => 'chat.assigned',
            'description' => "Assigned the chat with qa1@example.com to staff #{$agent->id}.",
        ]);

        $this->getJson('/api/v1/admin/audit-logs?area=chat')
            ->assertOk()
            ->assertJsonPath('data.0.description', 'Assigned the chat with qa1@example.com to Dara Support.');
    }
}
