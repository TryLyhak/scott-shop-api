<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminCategoryTest extends TestCase
{
    // A staff member with a role that holds exactly these permissions
    private function makeStaffWith(array $permissions): User
    {
        $role = Role::create(['name' => 'custom-'.Str::random(6), 'display_name' => 'Custom']);
        $role->permissions()->attach(Permission::whereIn('name', $permissions)->pluck('id'));

        $user = User::factory()->create();
        $user->roles()->attach($role);

        return $user->fresh();
    }

    private function top(string $name, array $extra = []): Category
    {
        return Category::create(array_merge(['name' => $name, 'slug' => Str::slug($name), 'sort_order' => 0], $extra));
    }

    private function sub(Category $parent, string $name, array $extra = []): Category
    {
        return Category::create(array_merge(
            ['name' => $name, 'slug' => Str::slug($name), 'parent_id' => $parent->id, 'sort_order' => 0],
            $extra
        ));
    }

    public function test_staff_see_every_category_with_counts(): void
    {
        $electronics = $this->top('Electronics');
        $phones = $this->sub($electronics, 'Phones', ['is_active' => false]);
        $this->makeProduct(['category_id' => $phones->id]);

        Sanctum::actingAs($this->makeStaff('product_manager'));

        $response = $this->getJson('/api/v1/admin/categories')->assertOk();

        $tops = collect($response->json('data'));
        $found = $tops->firstWhere('slug', 'electronics');

        $this->assertNotNull($found);
        $this->assertSame(0, $found['products_count']);
        $this->assertCount(1, $found['children']);

        // The switched-off sub-category is shown to staff, with its product count
        $this->assertSame('phones', $found['children'][0]['slug']);
        $this->assertFalse($found['children'][0]['is_active']);
        $this->assertSame(1, $found['children'][0]['products_count']);
    }

    public function test_only_roles_with_category_permissions_can_use_the_routes(): void
    {
        $this->getJson('/api/v1/admin/categories')->assertUnauthorized();

        foreach ([$this->makeCustomer(), $this->makeStaff('order_staff'), $this->makeStaff('customer_support')] as $user) {
            Sanctum::actingAs($user);

            $this->getJson('/api/v1/admin/categories')->assertForbidden();
            $this->postJson('/api/v1/admin/categories', ['name' => 'Nope'])->assertForbidden();
        }

        $this->assertDatabaseCount('categories', 0);

        Sanctum::actingAs($this->makeStaff('product_manager'));
        $this->getJson('/api/v1/admin/categories')->assertOk();
    }

    public function test_a_top_level_category_is_created_with_a_slug_and_placed_last(): void
    {
        Sanctum::actingAs($this->makeStaff('product_manager'));

        $this->postJson('/api/v1/admin/categories', ['name' => "Men's Clothing", 'name_km' => 'សម្លៀកបំពាក់បុរស'])
            ->assertCreated()
            ->assertJsonPath('data.slug', 'mens-clothing')
            ->assertJsonPath('data.name_km', 'សម្លៀកបំពាក់បុរស')
            ->assertJsonPath('data.parent_id', null)
            ->assertJsonPath('data.is_active', true)
            ->assertJsonPath('data.sort_order', 0)
            ->assertJsonPath('data.products_count', 0);

        $this->postJson('/api/v1/admin/categories', ['name' => 'Jewelry'])
            ->assertCreated()
            ->assertJsonPath('data.sort_order', 1);

        $this->assertSame('សម្លៀកបំពាក់បុរស', Category::where('slug', 'mens-clothing')->value('name_km'));
    }

    public function test_a_sub_category_is_created_under_a_top_level_category(): void
    {
        $electronics = $this->top('Electronics');
        $this->sub($electronics, 'Laptops', ['sort_order' => 4]);

        Sanctum::actingAs($this->makeStaff('product_manager'));

        // It goes after the last sub-category of the same parent
        $this->postJson('/api/v1/admin/categories', ['name' => 'Phones', 'parent_id' => $electronics->id])
            ->assertCreated()
            ->assertJsonPath('data.parent_id', $electronics->id)
            ->assertJsonPath('data.sort_order', 5);
    }

    public function test_two_categories_with_the_same_name_get_different_slugs(): void
    {
        Sanctum::actingAs($this->makeStaff('product_manager'));

        $this->postJson('/api/v1/admin/categories', ['name' => 'Phones'])->assertCreated()->assertJsonPath('data.slug', 'phones');
        $this->postJson('/api/v1/admin/categories', ['name' => 'Phones'])->assertCreated()->assertJsonPath('data.slug', 'phones-2');
        $this->postJson('/api/v1/admin/categories', ['name' => 'Phones'])->assertCreated()->assertJsonPath('data.slug', 'phones-3');
    }

    public function test_creating_a_category_is_validated(): void
    {
        $this->top('Phones');

        Sanctum::actingAs($this->makeStaff('product_manager'));

        $this->postJson('/api/v1/admin/categories', [])
            ->assertUnprocessable()->assertJsonValidationErrors('name');

        $this->postJson('/api/v1/admin/categories', ['name' => 'Other', 'slug' => 'phones'])
            ->assertUnprocessable()->assertJsonValidationErrors('slug');

        $this->postJson('/api/v1/admin/categories', ['name' => 'Other', 'slug' => 'my slug!'])
            ->assertUnprocessable()->assertJsonValidationErrors('slug');

        $this->postJson('/api/v1/admin/categories', ['name' => 'Other', 'parent_id' => 99999])
            ->assertUnprocessable()->assertJsonValidationErrors('parent_id');

        $this->postJson('/api/v1/admin/categories', ['name' => 'Other', 'sort_order' => -1])
            ->assertUnprocessable()->assertJsonValidationErrors('sort_order');

        $this->postJson('/api/v1/admin/categories', ['name' => 'Other', 'is_active' => 'banana'])
            ->assertUnprocessable()->assertJsonValidationErrors('is_active');

        // Nothing but the first category exists
        $this->assertDatabaseCount('categories', 1);
    }

    public function test_a_sub_category_cannot_be_a_parent(): void
    {
        $top = $this->top('Electronics');
        $sub = $this->sub($top, 'Phones');

        Sanctum::actingAs($this->makeStaff('product_manager'));

        // Two levels only
        $this->postJson('/api/v1/admin/categories', ['name' => 'Smartphones', 'parent_id' => $sub->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('parent_id');

        $this->assertDatabaseCount('categories', 2);
    }

    public function test_a_category_can_be_edited_with_only_the_changed_fields(): void
    {
        $category = $this->top('Phones', ['sort_order' => 3, 'description' => 'Old text']);

        Sanctum::actingAs($this->makeStaff('product_manager'));

        // Renaming keeps the slug, so old links keep working
        $this->patchJson("/api/v1/admin/categories/{$category->id}", ['name' => 'Mobile Phones', 'name_km' => 'ទូរស័ព្ទ'])
            ->assertOk()
            ->assertJsonPath('data.name', 'Mobile Phones')
            ->assertJsonPath('data.slug', 'phones')
            ->assertJsonPath('data.sort_order', 3);

        // Switching off, and clearing the description
        $this->patchJson("/api/v1/admin/categories/{$category->id}", ['is_active' => false, 'description' => null])
            ->assertOk()
            ->assertJsonPath('data.is_active', false)
            ->assertJsonPath('data.description', null)
            ->assertJsonPath('data.name', 'Mobile Phones');

        $fresh = $category->fresh();
        $this->assertSame('ទូរស័ព្ទ', $fresh->name_km);
        $this->assertFalse((bool) $fresh->is_active);
    }

    public function test_a_slug_must_stay_unique_when_editing(): void
    {
        $phones = $this->top('Phones');
        $this->top('Laptops');

        Sanctum::actingAs($this->makeStaff('product_manager'));

        // A category may keep its own slug
        $this->patchJson("/api/v1/admin/categories/{$phones->id}", ['slug' => 'phones', 'name' => 'Phones 2'])->assertOk();

        // But not take another one's
        $this->patchJson("/api/v1/admin/categories/{$phones->id}", ['slug' => 'laptops'])
            ->assertUnprocessable()->assertJsonValidationErrors('slug');

        // And a sent slug cannot be empty
        $this->patchJson("/api/v1/admin/categories/{$phones->id}", ['slug' => ''])
            ->assertUnprocessable()->assertJsonValidationErrors('slug');

        $this->assertSame('phones', $phones->fresh()->slug);
    }

    public function test_the_parent_rules_apply_when_editing(): void
    {
        $a = $this->top('A');
        $b = $this->top('B');
        $aChild = $this->sub($a, 'A child');

        Sanctum::actingAs($this->makeStaff('product_manager'));

        // Not its own parent
        $this->patchJson("/api/v1/admin/categories/{$a->id}", ['parent_id' => $a->id])
            ->assertUnprocessable()->assertJsonValidationErrors('parent_id');

        // A category with sub-categories cannot become a sub-category
        $this->patchJson("/api/v1/admin/categories/{$a->id}", ['parent_id' => $b->id])
            ->assertUnprocessable()->assertJsonValidationErrors('parent_id');
        $this->assertNull($a->fresh()->parent_id);

        // Not under a sub-category
        $this->patchJson("/api/v1/admin/categories/{$b->id}", ['parent_id' => $aChild->id])
            ->assertUnprocessable()->assertJsonValidationErrors('parent_id');

        // A category without sub-categories can move under another one
        $this->patchJson("/api/v1/admin/categories/{$b->id}", ['parent_id' => $a->id])->assertOk();
        $this->assertSame($a->id, $b->fresh()->parent_id);

        // And a sub-category can become a top-level category
        $this->patchJson("/api/v1/admin/categories/{$aChild->id}", ['parent_id' => null])->assertOk();
        $this->assertNull($aChild->fresh()->parent_id);
    }

    public function test_a_category_without_products_or_sub_categories_can_be_deleted(): void
    {
        $category = $this->top('Temporary');

        Sanctum::actingAs($this->makeStaff('product_manager'));

        $this->deleteJson("/api/v1/admin/categories/{$category->id}")
            ->assertOk()
            ->assertJson(['message' => 'Category deleted successfully']);

        $this->assertDatabaseMissing('categories', ['id' => $category->id]);
    }

    public function test_a_category_with_products_cannot_be_deleted(): void
    {
        $category = $this->top('Phones');
        $product = $this->makeProduct(['category_id' => $category->id]);

        Sanctum::actingAs($this->makeStaff('product_manager'));

        $this->deleteJson("/api/v1/admin/categories/{$category->id}")
            ->assertStatus(409)
            ->assertJsonFragment(['message' => 'This category has 1 product(s). Move them to another category first, or switch the category off instead.']);

        $this->assertDatabaseHas('categories', ['id' => $category->id]);
        $this->assertDatabaseHas('products', ['id' => $product->id]);
    }

    public function test_a_category_with_sub_categories_cannot_be_deleted(): void
    {
        $parent = $this->top('Electronics');
        $this->sub($parent, 'Phones');

        Sanctum::actingAs($this->makeStaff('product_manager'));

        $this->deleteJson("/api/v1/admin/categories/{$parent->id}")
            ->assertStatus(409)
            ->assertJson(['message' => 'This category has sub-categories. Move or delete them first.']);

        $this->assertDatabaseCount('categories', 2);
    }

    public function test_a_missing_category_gives_a_404(): void
    {
        Sanctum::actingAs($this->makeStaff('product_manager'));

        $this->patchJson('/api/v1/admin/categories/99999', ['name' => 'X'])->assertNotFound();
        $this->deleteJson('/api/v1/admin/categories/99999')->assertNotFound();
    }

    public function test_each_action_needs_its_own_permission(): void
    {
        $category = $this->top('Phones');

        // Can look, but not change
        Sanctum::actingAs($this->makeStaffWith(['categories.view']));
        $this->getJson('/api/v1/admin/categories')->assertOk();
        $this->postJson('/api/v1/admin/categories', ['name' => 'New'])->assertForbidden();
        $this->patchJson("/api/v1/admin/categories/{$category->id}", ['name' => 'Renamed'])->assertForbidden();
        $this->deleteJson("/api/v1/admin/categories/{$category->id}")->assertForbidden();

        // Can edit, but not delete
        Sanctum::actingAs($this->makeStaffWith(['categories.view', 'categories.update']));
        $this->patchJson("/api/v1/admin/categories/{$category->id}", ['name' => 'Renamed'])->assertOk();
        $this->deleteJson("/api/v1/admin/categories/{$category->id}")->assertForbidden();

        $this->assertDatabaseHas('categories', ['id' => $category->id, 'name' => 'Renamed']);
    }

    public function test_a_switched_off_category_leaves_the_menu_and_hides_its_products_until_it_is_back(): void
    {
        $fashion = $this->top('Fashion');
        $product = $this->makeProduct(['category_id' => $fashion->id]);

        // At first the category is in the shop menu
        $this->getJson('/api/v1/categories')->assertOk()->assertJsonFragment(['slug' => 'fashion']);

        Sanctum::actingAs($this->makeStaff('product_manager'));
        $this->patchJson("/api/v1/admin/categories/{$fashion->id}", ['is_active' => false])->assertOk();

        // The menu no longer shows it...
        $this->getJson('/api/v1/categories')->assertOk()->assertJsonMissing(['slug' => 'fashion']);

        // ...and its products leave the shop too (Batch 5 rule)...
        $this->getJson('/api/v1/products')->assertOk()->assertJsonMissing(['slug' => $product->slug]);

        // ...until the category is switched on again: nothing was deleted
        $this->patchJson("/api/v1/admin/categories/{$fashion->id}", ['is_active' => true])->assertOk();
        $this->getJson('/api/v1/products')->assertOk()->assertJsonFragment(['slug' => $product->slug]);
    }
}
