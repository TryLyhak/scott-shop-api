<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Category;
use App\Models\StockMovement;
use App\Services\ProductService;
use Tests\TestCase;

/**
 * The service the admin product pages use (through the controllers), called directly:
 * a command has no signed-in staff member, so the actor can be null.
 */
class ProductServiceTest extends TestCase
{
    public function test_it_creates_a_product_like_the_admin_does_without_a_signed_in_staff_member(): void
    {
        $category = Category::create(['name' => 'Phones', 'slug' => 'phones']);

        $product = app(ProductService::class)->create(null, [
            'category_id' => $category->id,
            'name' => 'Service Phone',
            'price' => 100,
            'stock_quantity' => 4,
        ]);

        $this->assertSame('service-phone', $product->slug);
        $this->assertSame('draft', $product->status);
        $this->assertSame(4, StockMovement::where('product_id', $product->id)->sole()->quantity_after);

        $log = AuditLog::where('action', 'product.created')->sole();
        $this->assertNull($log->user_id);
        $this->assertSame('Created the product Service Phone (draft).', $log->description);
        $this->assertNull(StockMovement::where('product_id', $product->id)->sole()->user_id);
    }

    public function test_it_replaces_the_specs_and_writes_one_audit_line_only_when_they_changed(): void
    {
        $category = Category::create(['name' => 'Phones', 'slug' => 'phones']);
        $service = app(ProductService::class);
        $product = $service->create(null, ['category_id' => $category->id, 'name' => 'Spec Phone', 'price' => 10]);
        $specs = [['name' => 'Screen', 'name_km' => 'អេក្រង់', 'value' => '6.1 inch', 'value_km' => '6.1 អ៊ីញ']];

        $this->assertSame($specs, $service->saveSpecs(null, $product, $specs));
        $this->assertSame($specs, $service->saveSpecs(null, $product, $specs)); // the same list again

        $this->assertSame(1, AuditLog::where('action', 'product.specs_updated')->count());
        $this->assertSame($specs, $service->specRows($product));
    }

    public function test_it_changes_a_product_like_the_admin_edit_does(): void
    {
        $category = Category::create(['name' => 'Shirts', 'slug' => 'shirts']);
        $service = app(ProductService::class);
        $product = $service->create(null, ['category_id' => $category->id, 'name' => 'Plain Shirt', 'price' => 10]);

        $service->update(null, $product, ['has_variants' => true]);
        $service->update(null, $product, ['status' => 'active']);
        $service->update(null, $product, ['status' => 'active']); // nothing changes: no line

        $this->assertTrue($product->fresh()->has_variants);
        $this->assertSame('Updated the product Plain Shirt: has_variants.', AuditLog::where('action', 'product.updated')->sole()->description);
        $this->assertEquals(['from' => 'draft', 'to' => 'active'], AuditLog::where('action', 'product.published')->sole()->metadata);
    }
}
