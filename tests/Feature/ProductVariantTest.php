<?php

namespace Tests\Feature;

use App\Models\AttributeValue;
use App\Models\Product;
use App\Models\ProductAttribute;
use App\Models\ProductVariant;
use Database\Seeders\AttributeSeeder;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProductVariantTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Size (S, M, L, XL), Color (Black, White, Red, Blue) and Storage (64GB, 128GB, 256GB)
        $this->seed(AttributeSeeder::class);
    }

    // The id of a seeded value, e.g. valueId('size', 'M')
    private function valueId(string $attributeSlug, string $value): int
    {
        return AttributeValue::query()
            ->where('value', $value)
            ->whereHas('attribute', fn ($query) => $query->where('slug', $attributeSlug))
            ->value('id');
    }

    private function variantProduct(array $attributes = []): Product
    {
        return $this->makeProduct(array_merge(['has_variants' => true, 'price' => 20], $attributes));
    }

    // A variant created directly in the database
    private function makeVariant(Product $product, array $valueIds, array $attributes = []): ProductVariant
    {
        static $counter = 0;
        $counter++;

        $variant = $product->variants()->create(array_merge([
            'sku' => "VAR-{$counter}",
            'stock_quantity' => 10,
        ], $attributes));
        $variant->values()->sync($valueIds);

        return $variant->fresh();
    }

    private function variantUrl(Product $product, ?ProductVariant $variant = null): string
    {
        return "/api/v1/admin/products/{$product->id}/variants".($variant ? "/{$variant->id}" : '');
    }

    // ---- Permissions ----

    public function test_only_staff_with_products_update_can_use_the_variant_and_attribute_routes(): void
    {
        $product = $this->variantProduct();
        $variant = $this->makeVariant($product, [$this->valueId('size', 'M')]);
        $size = ProductAttribute::where('slug', 'size')->first();

        $routes = [
            ['get', $this->variantUrl($product)],
            ['post', $this->variantUrl($product)],
            ['patch', $this->variantUrl($product, $variant)],
            ['delete', $this->variantUrl($product, $variant)],
            ['get', '/api/v1/admin/attributes'],
            ['post', '/api/v1/admin/attributes'],
            ['patch', "/api/v1/admin/attributes/{$size->id}"],
            ['delete', "/api/v1/admin/attributes/{$size->id}"],
            ['post', "/api/v1/admin/attributes/{$size->id}/values"],
        ];

        foreach ($routes as [$method, $url]) {
            $this->json($method, $url)->assertUnauthorized();
        }

        foreach ([$this->makeCustomer(), $this->makeStaff('order_staff'), $this->makeStaff('customer_support')] as $user) {
            Sanctum::actingAs($user);

            foreach ($routes as [$method, $url]) {
                $this->json($method, $url, ['sku' => 'NOPE', 'name' => 'Nope', 'value' => 'Nope'])->assertForbidden();
            }
        }

        $this->assertDatabaseCount('product_variants', 1);
        $this->assertDatabaseMissing('attributes', ['name' => 'Nope']);

        Sanctum::actingAs($this->makeStaff('product_manager'));
        $this->getJson($this->variantUrl($product))->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/admin/attributes')->assertOk()->assertJsonCount(3, 'data');
    }

    // ---- Attribute library ----

    public function test_staff_create_an_attribute_with_values(): void
    {
        Sanctum::actingAs($this->makeStaff('product_manager'));

        $id = $this->postJson('/api/v1/admin/attributes', ['name' => 'Screen Size', 'name_km' => 'ទំហំអេក្រង់'])
            ->assertCreated()
            ->assertJsonPath('data.slug', 'screen-size')
            ->assertJsonPath('data.values', [])
            ->json('data.id');

        $this->postJson("/api/v1/admin/attributes/{$id}/values", ['value' => '6.1"'])
            ->assertCreated()
            ->assertJsonPath('data.attribute_id', $id);

        // The same value twice in one attribute is refused
        $this->postJson("/api/v1/admin/attributes/{$id}/values", ['value' => '6.1"'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('value');

        // ...but the same text in another attribute is fine
        $color = ProductAttribute::where('slug', 'color')->first();
        $this->postJson("/api/v1/admin/attributes/{$color->id}/values", ['value' => '6.1"'])->assertCreated();

        // A duplicate slug is refused
        $this->postJson('/api/v1/admin/attributes', ['name' => 'Size again', 'slug' => 'size'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('slug');
    }

    public function test_a_value_cannot_be_reached_through_another_attribute(): void
    {
        Sanctum::actingAs($this->makeStaff('product_manager'));

        $color = ProductAttribute::where('slug', 'color')->first();
        $sizeM = $this->valueId('size', 'M');

        $this->patchJson("/api/v1/admin/attributes/{$color->id}/values/{$sizeM}", ['value' => 'Hacked'])->assertNotFound();
        $this->assertDatabaseHas('attribute_values', ['id' => $sizeM, 'value' => 'M']);
    }

    public function test_a_value_in_use_cannot_be_deleted(): void
    {
        $product = $this->variantProduct();
        $this->makeVariant($product, [$this->valueId('size', 'M')]);
        $size = ProductAttribute::where('slug', 'size')->first();

        Sanctum::actingAs($this->makeStaff('product_manager'));

        $this->deleteJson("/api/v1/admin/attributes/{$size->id}/values/{$this->valueId('size', 'M')}")->assertConflict();
        $this->deleteJson("/api/v1/admin/attributes/{$size->id}")->assertConflict();
        $this->assertDatabaseHas('attribute_values', ['value' => 'M']);

        // An unused value can be deleted
        $this->deleteJson("/api/v1/admin/attributes/{$size->id}/values/{$this->valueId('size', 'XL')}")->assertOk();
        $this->assertDatabaseMissing('attribute_values', ['value' => 'XL']);

        // An unused attribute is deleted with its values
        $storage = ProductAttribute::where('slug', 'storage')->first();
        $this->deleteJson("/api/v1/admin/attributes/{$storage->id}")->assertOk();
        $this->assertDatabaseMissing('attribute_values', ['attribute_id' => $storage->id]);
    }

    // ---- Creating variants ----

    public function test_staff_create_a_variant(): void
    {
        $product = $this->variantProduct();

        Sanctum::actingAs($this->makeStaff('product_manager'));

        $this->postJson($this->variantUrl($product), [
            'sku' => 'TS-M-RED',
            'price' => 25,
            'sale_price' => 22.5,
            'stock_quantity' => 7,
            'attribute_value_ids' => [$this->valueId('color', 'Red'), $this->valueId('size', 'M')],
        ])
            ->assertCreated()
            ->assertJsonPath('data.sku', 'TS-M-RED')
            ->assertJsonPath('data.current_price', 22.5)
            ->assertJsonPath('data.on_sale', true)
            ->assertJsonPath('data.stock_quantity', 7)
            ->assertJsonPath('data.is_active', true)
            ->assertJsonPath('data.options.0.attribute', 'Size')
            ->assertJsonPath('data.options.0.value', 'M')
            ->assertJsonPath('data.options.1.attribute', 'Color')
            ->assertJsonPath('data.options.1.value', 'Red');

        $this->assertDatabaseHas('product_variants', ['product_id' => $product->id, 'sku' => 'TS-M-RED']);
        $this->assertDatabaseCount('product_variant_values', 2);
    }

    public function test_a_variant_without_a_price_uses_the_product_price(): void
    {
        $product = $this->variantProduct(['price' => 20]);

        Sanctum::actingAs($this->makeStaff('product_manager'));

        $this->postJson($this->variantUrl($product), [
            'sku' => 'TS-S',
            'attribute_value_ids' => [$this->valueId('size', 'S')],
        ])
            ->assertCreated()
            ->assertJsonPath('data.price', null)
            ->assertJsonPath('data.effective_price', 20)
            ->assertJsonPath('data.current_price', 20)
            ->assertJsonPath('data.stock_quantity', 0);
    }

    public function test_variants_can_only_be_added_when_the_product_has_variants_switched_on(): void
    {
        $product = $this->makeProduct();

        Sanctum::actingAs($this->makeStaff('product_manager'));

        $this->postJson($this->variantUrl($product), [
            'sku' => 'TS-S',
            'attribute_value_ids' => [$this->valueId('size', 'S')],
        ])->assertUnprocessable()->assertJsonValidationErrors('has_variants');

        $this->assertDatabaseCount('product_variants', 0);
    }

    public function test_variant_fields_are_validated(): void
    {
        $product = $this->variantProduct(['price' => 20]);
        $this->makeVariant($product, [$this->valueId('size', 'S')], ['sku' => 'TAKEN']);

        Sanctum::actingAs($this->makeStaff('product_manager'));

        $this->postJson($this->variantUrl($product), [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['sku', 'attribute_value_ids']);

        $this->postJson($this->variantUrl($product), [
            'sku' => 'TAKEN',
            'price' => -1,
            'sale_price' => -1,
            'stock_quantity' => -5,
            'attribute_value_ids' => [999999],
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['sku', 'price', 'sale_price', 'stock_quantity', 'attribute_value_ids.0']);

        // The sale price must be below the product price when the variant has no price of its own
        $this->postJson($this->variantUrl($product), [
            'sku' => 'TS-M',
            'sale_price' => 20,
            'attribute_value_ids' => [$this->valueId('size', 'M')],
        ])->assertUnprocessable()->assertJsonValidationErrors('sale_price');

        // ...and below the variant's own price when it has one
        $this->postJson($this->variantUrl($product), [
            'sku' => 'TS-M',
            'price' => 30,
            'sale_price' => 30,
            'attribute_value_ids' => [$this->valueId('size', 'M')],
        ])->assertUnprocessable()->assertJsonValidationErrors('sale_price');

        $this->assertDatabaseCount('product_variants', 1);
    }

    public function test_a_variant_takes_only_one_value_per_attribute(): void
    {
        $product = $this->variantProduct();

        Sanctum::actingAs($this->makeStaff('product_manager'));

        $this->postJson($this->variantUrl($product), [
            'sku' => 'TS-SM',
            'attribute_value_ids' => [$this->valueId('size', 'S'), $this->valueId('size', 'M')],
        ])->assertUnprocessable()->assertJsonValidationErrors('attribute_value_ids');

        $this->assertDatabaseCount('product_variants', 0);
    }

    public function test_the_same_combination_cannot_exist_twice(): void
    {
        $product = $this->variantProduct();
        $this->makeVariant($product, [$this->valueId('size', 'M'), $this->valueId('color', 'Red')], ['sku' => 'FIRST']);

        Sanctum::actingAs($this->makeStaff('product_manager'));

        // Same values in another order
        $this->postJson($this->variantUrl($product), [
            'sku' => 'SECOND',
            'attribute_value_ids' => [$this->valueId('color', 'Red'), $this->valueId('size', 'M')],
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('attribute_value_ids')
            ->assertJsonPath('errors.attribute_value_ids.0', 'A variant with this combination already exists (SKU FIRST).');

        // The same combination on another product is fine
        $other = $this->variantProduct();
        $this->postJson($this->variantUrl($other), [
            'sku' => 'OTHER',
            'attribute_value_ids' => [$this->valueId('color', 'Red'), $this->valueId('size', 'M')],
        ])->assertCreated();
    }

    public function test_all_variants_of_a_product_use_the_same_attributes(): void
    {
        $product = $this->variantProduct();
        $this->makeVariant($product, [$this->valueId('size', 'M'), $this->valueId('color', 'Red')]);

        Sanctum::actingAs($this->makeStaff('product_manager'));

        // Fewer attributes
        $this->postJson($this->variantUrl($product), [
            'sku' => 'ONLY-SIZE',
            'attribute_value_ids' => [$this->valueId('size', 'L')],
        ])
            ->assertUnprocessable()
            ->assertJsonPath('errors.attribute_value_ids.0', 'All variants of this product must use the same attributes: Size, Color.');

        // Different attributes
        $this->postJson($this->variantUrl($product), [
            'sku' => 'SIZE-STORAGE',
            'attribute_value_ids' => [$this->valueId('size', 'L'), $this->valueId('storage', '64GB')],
        ])->assertUnprocessable()->assertJsonValidationErrors('attribute_value_ids');

        // More attributes
        $this->postJson($this->variantUrl($product), [
            'sku' => 'THREE',
            'attribute_value_ids' => [$this->valueId('size', 'L'), $this->valueId('color', 'Red'), $this->valueId('storage', '64GB')],
        ])->assertUnprocessable()->assertJsonValidationErrors('attribute_value_ids');

        // The same attributes with new values
        $this->postJson($this->variantUrl($product), [
            'sku' => 'TS-L-BLUE',
            'attribute_value_ids' => [$this->valueId('size', 'L'), $this->valueId('color', 'Blue')],
        ])->assertCreated();

        $this->assertDatabaseCount('product_variants', 2);
    }

    // ---- Updating variants ----

    public function test_staff_update_a_variant(): void
    {
        $product = $this->variantProduct(['price' => 20]);
        $variant = $this->makeVariant($product, [$this->valueId('size', 'M')], ['sku' => 'OLD']);

        Sanctum::actingAs($this->makeStaff('product_manager'));

        // A variant without its own price follows the product, so it cannot have its own sale price
        $this->patchJson($this->variantUrl($product, $variant), ['sale_price' => 15])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('sale_price');

        // Sending its own SKU and combination again is not a "duplicate"
        $this->patchJson($this->variantUrl($product, $variant), [
            'sku' => 'OLD',
            'is_active' => false,
            'price' => 20,
            'sale_price' => 15,
            'attribute_value_ids' => [$this->valueId('size', 'M')],
        ])
            ->assertOk()
            ->assertJsonPath('data.stock_quantity', 10) // unchanged: stock is not edited here
            ->assertJsonPath('data.is_active', false)
            ->assertJsonPath('data.current_price', 15);

        // A sale price at or above the saved price is refused
        $this->patchJson($this->variantUrl($product, $variant), ['sale_price' => 25])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('sale_price');

        $this->patchJson($this->variantUrl($product, $variant), ['stock_quantity' => -1])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('stock_quantity');
    }

    public function test_an_update_cannot_create_a_duplicate_or_mixed_combination(): void
    {
        $product = $this->variantProduct();
        $this->makeVariant($product, [$this->valueId('size', 'M')], ['sku' => 'M']);
        $large = $this->makeVariant($product, [$this->valueId('size', 'L')], ['sku' => 'L']);

        Sanctum::actingAs($this->makeStaff('product_manager'));

        $this->patchJson($this->variantUrl($product, $large), ['attribute_value_ids' => [$this->valueId('size', 'M')]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('attribute_value_ids');

        $this->patchJson($this->variantUrl($product, $large), ['attribute_value_ids' => [$this->valueId('color', 'Red')]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('attribute_value_ids');

        $this->patchJson($this->variantUrl($product, $large), ['sku' => 'M'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('sku');

        $this->patchJson($this->variantUrl($product, $large), ['attribute_value_ids' => [$this->valueId('size', 'XL')]])
            ->assertOk()
            ->assertJsonPath('data.options.0.value', 'XL');
    }

    public function test_a_variant_cannot_be_reached_through_another_product(): void
    {
        $product = $this->variantProduct();
        $other = $this->variantProduct();
        $variant = $this->makeVariant($product, [$this->valueId('size', 'M')]);

        Sanctum::actingAs($this->makeStaff('product_manager'));

        $this->patchJson($this->variantUrl($other, $variant), ['is_active' => false])->assertNotFound();
        $this->deleteJson($this->variantUrl($other, $variant))->assertNotFound();

        $this->assertDatabaseHas('product_variants', ['id' => $variant->id, 'stock_quantity' => 10]);
    }

    // ---- Deleting variants ----

    public function test_deleting_a_variant_is_recorded_in_the_audit_trail(): void
    {
        $product = $this->variantProduct();
        $medium = $this->makeVariant($product, [$this->valueId('size', 'M')], ['sku' => 'TS-M']);
        $this->makeVariant($product, [$this->valueId('size', 'L')]);
        $staff = $this->makeStaff('product_manager');

        Sanctum::actingAs($staff);

        $this->deleteJson($this->variantUrl($product, $medium))
            ->assertOk()
            ->assertJsonPath('has_variants', true);

        $this->assertDatabaseMissing('product_variants', ['id' => $medium->id]);
        $this->assertDatabaseMissing('product_variant_values', ['variant_id' => $medium->id]);
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $staff->id,
            'action' => 'product_variant.deleted',
            'subject_type' => 'product',
            'subject_id' => $product->id,
        ]);
        $this->assertTrue($product->fresh()->has_variants);
    }

    public function test_deleting_the_last_variant_turns_the_product_back_into_a_simple_product(): void
    {
        $product = $this->variantProduct();
        $variant = $this->makeVariant($product, [$this->valueId('size', 'M')]);

        Sanctum::actingAs($this->makeStaff('product_manager'));

        $this->deleteJson($this->variantUrl($product, $variant))
            ->assertOk()
            ->assertJsonPath('has_variants', false);

        $this->assertFalse($product->fresh()->has_variants);
        $this->assertDatabaseCount('audit_logs', 1);
    }

    // Review finding B7: the product kept its old stock from before it had options, and that
    // stock came back to life when the last option was deleted
    public function test_deleting_the_last_option_sets_the_product_stock_to_zero_with_stock_history(): void
    {
        $product = $this->variantProduct(['stock_quantity' => 7]);
        $variant = $this->makeVariant($product, [$this->valueId('size', 'M')], ['stock_quantity' => 4]);
        $staff = $this->makeStaff('product_manager');

        Sanctum::actingAs($staff);

        $this->deleteJson($this->variantUrl($product, $variant))->assertOk()->assertJsonPath('has_variants', false);

        $this->assertSame(0, $product->fresh()->stock_quantity);
        // The option's 4 left the stock with it (the option row is gone, its name stays in the history)
        $this->assertDatabaseHas('stock_movements', [
            'product_id' => $product->id,
            'variant_id' => null,
            'variant_label' => 'M',
            'change' => -4,
            'quantity_before' => 4,
            'quantity_after' => 0,
            'reason' => 'variant_deleted',
            'user_id' => $staff->id,
        ]);
        // And the product's old 7 went to 0
        $this->assertDatabaseHas('stock_movements', [
            'product_id' => $product->id,
            'variant_label' => null,
            'change' => -7,
            'quantity_before' => 7,
            'quantity_after' => 0,
            'reason' => 'variant_deleted',
        ]);
    }

    public function test_deleting_an_option_with_stock_is_recorded_in_the_stock_history(): void
    {
        $product = $this->variantProduct(['stock_quantity' => 0]);
        $medium = $this->makeVariant($product, [$this->valueId('size', 'M')], ['stock_quantity' => 3]);
        $empty = $this->makeVariant($product, [$this->valueId('size', 'L')], ['stock_quantity' => 0]);
        $this->makeVariant($product, [$this->valueId('size', 'XL')]);

        Sanctum::actingAs($this->makeStaff('product_manager'));

        $this->deleteJson($this->variantUrl($product, $medium))->assertOk()->assertJsonPath('has_variants', true);
        $this->deleteJson($this->variantUrl($product, $empty))->assertOk();

        // One history row for the option that had stock; none for the empty one or the product (already 0)
        $this->assertDatabaseCount('stock_movements', 1);
        $this->assertDatabaseHas('stock_movements', ['variant_label' => 'M', 'change' => -3, 'reason' => 'variant_deleted']);
    }

    public function test_variants_cannot_be_switched_off_while_the_product_still_has_variants(): void
    {
        $product = $this->variantProduct();
        $this->makeVariant($product, [$this->valueId('size', 'M')]);
        $simple = $this->makeProduct();

        Sanctum::actingAs($this->makeStaff('product_manager'));

        $this->patchJson("/api/v1/admin/products/{$product->id}", ['has_variants' => false])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('has_variants');

        $this->assertTrue($product->fresh()->has_variants);

        // Switching variants on (before adding any) is allowed
        $this->patchJson("/api/v1/admin/products/{$simple->id}", ['has_variants' => true])
            ->assertOk()
            ->assertJsonPath('data.has_variants', true);
    }

    // ---- Public output ----

    public function test_a_product_without_variants_looks_the_same_as_before(): void
    {
        $product = $this->makeProduct(['stock_quantity' => 3, 'low_stock_threshold' => 5]);

        $this->getJson("/api/v1/products/{$product->slug}")
            ->assertOk()
            ->assertJsonPath('data.has_variants', false)
            ->assertJsonPath('data.stock_status', 'low_stock')
            ->assertJsonMissingPath('data.variants')
            ->assertJsonMissingPath('data.options');
    }

    public function test_the_public_product_shows_variants_and_options(): void
    {
        $product = $this->variantProduct(['price' => 20, 'stock_quantity' => 0]);
        $this->makeVariant($product, [$this->valueId('size', 'M'), $this->valueId('color', 'Red')], [
            'sku' => 'TS-M-RED',
            // Its own price, so its own sale price counts
            'price' => 20,
            'sale_price' => 18,
            'stock_quantity' => 12,
        ]);
        $this->makeVariant($product, [$this->valueId('size', 'L'), $this->valueId('color', 'Red')], [
            'sku' => 'TS-L-RED',
            'price' => 24,
            'stock_quantity' => 0,
        ]);
        // An inactive variant: shown as out of stock, and its values are not offered as options
        $this->makeVariant($product, [$this->valueId('size', 'XL'), $this->valueId('color', 'Blue')], [
            'sku' => 'TS-XL-BLUE',
            'stock_quantity' => 50,
            'is_active' => false,
        ]);

        $response = $this->getJson("/api/v1/products/{$product->slug}")
            ->assertOk()
            ->assertJsonPath('data.has_variants', true)
            // The product's own stock is 0, but an active variant has stock
            ->assertJsonPath('data.stock_status', 'in_stock')
            ->assertJsonCount(3, 'data.variants')
            ->assertJsonPath('data.variants.0.sku', 'TS-M-RED')
            ->assertJsonPath('data.variants.0.price', 20)
            ->assertJsonPath('data.variants.0.current_price', 18)
            ->assertJsonPath('data.variants.0.on_sale', true)
            ->assertJsonPath('data.variants.0.stock_status', 'in_stock')
            ->assertJsonPath('data.variants.0.options.0.attribute', 'Size')
            ->assertJsonPath('data.variants.0.options.0.value', 'M')
            ->assertJsonPath('data.variants.0.options.1.attribute', 'Color')
            ->assertJsonPath('data.variants.0.options.1.value_km', 'ក្រហម')
            ->assertJsonPath('data.variants.1.price', 24)
            ->assertJsonPath('data.variants.1.on_sale', false)
            ->assertJsonPath('data.variants.1.stock_status', 'out_of_stock')
            ->assertJsonPath('data.variants.2.is_active', false)
            ->assertJsonPath('data.variants.2.stock_status', 'out_of_stock')
            ->assertJsonPath('data.options.0.slug', 'size')
            ->assertJsonPath('data.options.0.values.*.value', ['M', 'L'])
            ->assertJsonPath('data.options.1.slug', 'color')
            ->assertJsonPath('data.options.1.values.*.value', ['Red']);

        // Never the exact stock or other internal data
        foreach ($response->json('data.variants') as $variant) {
            $this->assertSame(
                ['id', 'sku', 'price', 'sale_price', 'current_price', 'on_sale', 'flash_sale', 'stock_status', 'is_active', 'options'],
                array_keys($variant)
            );
        }
    }

    public function test_a_product_whose_active_variants_have_no_stock_is_out_of_stock(): void
    {
        $product = $this->variantProduct(['stock_quantity' => 100]);
        $this->makeVariant($product, [$this->valueId('size', 'M')], ['stock_quantity' => 0]);
        $this->makeVariant($product, [$this->valueId('size', 'L')], ['stock_quantity' => 9, 'is_active' => false]);

        $this->getJson("/api/v1/products/{$product->slug}")
            ->assertOk()
            ->assertJsonPath('data.stock_status', 'out_of_stock');

        // The product list shows the same
        $this->getJson('/api/v1/products')
            ->assertOk()
            ->assertJsonPath('data.0.stock_status', 'out_of_stock')
            ->assertJsonCount(2, 'data.0.variants');
    }
}
