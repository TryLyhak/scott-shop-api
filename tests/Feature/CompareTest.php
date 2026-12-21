<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\ProductComparison;
use App\Models\ProductSpec;
use App\Services\ComparisonService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CompareTest extends TestCase
{
    use RefreshDatabase;

    // ---- GET /products/compare (public) ----

    public function test_anyone_can_compare_up_to_4_products_with_their_specs_in_the_order_asked(): void
    {
        $lamp = $this->makeProduct(['name' => 'Lamp', 'price' => 20]);
        $mug = $this->makeProduct(['name' => 'Mug', 'stock_quantity' => 0]);
        $lamp->specs()->createMany([
            ['name' => 'Height', 'name_km' => 'កម្ពស់', 'value' => '40 cm', 'sort_order' => 1],
            ['name' => 'Bulb', 'value' => 'LED', 'sort_order' => 0],
        ]);

        $response = $this->getJson("/api/v1/products/compare?ids={$mug->id},{$lamp->id}")->assertOk();

        $this->assertSame(['Mug', 'Lamp'], array_column($response->json('data'), 'name'));
        $this->assertSame('out_of_stock', $response->json('data.0.stock_status')); // shown, with its label
        $this->assertSame([], $response->json('data.0.specs'));
        $this->assertSame([
            ['name' => 'Bulb', 'name_km' => null, 'value' => 'LED', 'value_km' => null],
            ['name' => 'Height', 'name_km' => 'កម្ពស់', 'value' => '40 cm', 'value_km' => null],
        ], $response->json('data.1.specs'));
        $this->assertEquals(20, $response->json('data.1.current_price')); // the server's price
        $this->assertSame([], $response->json('missing'));
    }

    public function test_a_5th_id_is_refused_and_hidden_products_are_left_out(): void
    {
        $ids = collect(range(1, 5))->map(fn () => $this->makeProduct()->id);

        $this->getJson('/api/v1/products/compare?ids='.$ids->implode(','))
            ->assertUnprocessable()
            ->assertJsonPath('errors.ids.0', 'You can compare up to 4 products. Remove one first.');
        $this->getJson('/api/v1/products/compare?ids=')->assertUnprocessable();
        $this->getJson('/api/v1/products/compare?ids=1,1')->assertUnprocessable();
        $this->getJson('/api/v1/products/compare?ids=abc')->assertUnprocessable();

        $draft = $this->makeProduct(['status' => 'draft']);
        $archived = $this->makeProduct(['status' => 'archived']);
        $response = $this->getJson("/api/v1/products/compare?ids={$draft->id},{$ids[0]},{$archived->id},999999")->assertOk();
        $this->assertSame([$ids[0]], array_column($response->json('data'), 'id'));
        $this->assertSame([$draft->id, $archived->id, 999999], $response->json('missing'));
    }

    public function test_the_compare_address_does_not_hide_a_product_called_compare(): void
    {
        $this->makeProduct(['name' => 'Compare kit', 'slug' => 'compare-kit']);
        $this->getJson('/api/v1/products/compare-kit')->assertOk()->assertJsonPath('data.name', 'Compare kit');
    }

    // ---- The signed-in list ----

    public function test_guests_cannot_use_the_server_list(): void
    {
        $product = $this->makeProduct();
        $this->getJson('/api/v1/compare')->assertUnauthorized();
        $this->postJson("/api/v1/compare/{$product->id}")->assertUnauthorized();
        $this->postJson('/api/v1/compare/merge', ['ids' => []])->assertUnauthorized();
        $this->deleteJson('/api/v1/compare')->assertUnauthorized();
    }

    public function test_a_customer_adds_up_to_4_products_once_each_and_never_sees_another_list(): void
    {
        $ann = $this->makeCustomer();
        $bob = $this->makeCustomer();
        $products = collect(range(1, 5))->map(fn () => $this->makeProduct());

        Sanctum::actingAs($ann);
        foreach ($products->take(4) as $product) {
            $this->postJson("/api/v1/compare/{$product->id}")->assertOk();
        }
        $this->postJson("/api/v1/compare/{$products[0]->id}")->assertOk(); // twice: harmless
        $this->postJson("/api/v1/compare/{$products[4]->id}")
            ->assertUnprocessable()
            ->assertJsonPath('message', 'You can compare up to 4 products. Remove one first.');

        $this->assertSame($products->take(4)->pluck('id')->all(), $this->getJson('/api/v1/compare')->json('data'));
        $this->assertSame(4, ProductComparison::where('user_id', $ann->id)->count());

        // Bob's list is his own, and his Clear does not touch Ann's
        Sanctum::actingAs($bob);
        $this->getJson('/api/v1/compare')->assertExactJson(['data' => []]);
        $this->postJson("/api/v1/compare/{$products[4]->id}")->assertOk()->assertExactJson(['data' => [$products[4]->id]]);
        $this->deleteJson('/api/v1/compare')->assertOk()->assertExactJson(['data' => []]);
        $this->assertSame(4, ProductComparison::where('user_id', $ann->id)->count());

        // Ann removes one and may add the 5th product now
        Sanctum::actingAs($ann);
        $this->deleteJson("/api/v1/compare/{$products[1]->id}")->assertOk()->assertJsonCount(3, 'data');
        $this->postJson("/api/v1/compare/{$products[4]->id}")->assertOk()->assertJsonCount(4, 'data');
    }

    public function test_the_limit_holds_when_adds_arrive_together_and_hidden_products_free_their_place(): void
    {
        $customer = $this->makeCustomer();
        $products = collect(range(1, 5))->map(fn () => $this->makeProduct());
        $service = app(ComparisonService::class);

        // Two requests for the same product at the same moment: one row (unique key + lock)
        $service->add($customer, $products[0]);
        $service->add($customer, $products[0]);
        $this->assertSame(1, ProductComparison::count());

        foreach ($products->slice(1, 3) as $product) {
            $service->add($customer, $product);
        }
        // A product in the list is archived: it no longer counts and is not shown
        $products[2]->update(['status' => 'archived']);
        Sanctum::actingAs($customer);
        $this->assertNotContains($products[2]->id, $this->getJson('/api/v1/compare')->json('data'));
        $this->postJson("/api/v1/compare/{$products[4]->id}")->assertOk()->assertJsonCount(4, 'data');
        $this->assertSame(4, ProductComparison::where('user_id', $customer->id)->count());

        // Hidden products cannot be added
        $this->postJson("/api/v1/compare/{$products[2]->id}")->assertNotFound();
    }

    public function test_after_sign_in_the_browser_list_is_merged_up_to_4(): void
    {
        $customer = $this->makeCustomer();
        $products = collect(range(1, 6))->map(fn () => $this->makeProduct());
        $draft = $this->makeProduct(['status' => 'draft']);
        $service = app(ComparisonService::class);
        $service->add($customer, $products[0]);
        $service->add($customer, $products[1]);

        Sanctum::actingAs($customer);
        $this->postJson('/api/v1/compare/merge', ['ids' => [$products[1]->id, $draft->id, $products[2]->id, $products[3]->id]])
            ->assertOk()
            ->assertJsonPath('data', [$products[0]->id, $products[1]->id, $products[2]->id, $products[3]->id])
            ->assertJsonPath('not_added', 0);

        // The list is full: the browser products that do not fit are counted
        $service->remove($customer, $products[3]->id);
        $this->postJson('/api/v1/compare/merge', ['ids' => [$products[4]->id, $products[5]->id]])
            ->assertOk()
            ->assertJsonCount(4, 'data')
            ->assertJsonPath('not_added', 1);

        $this->postJson('/api/v1/compare/merge', ['ids' => [1, 2, 3, 4, 5]])->assertUnprocessable();
        $this->postJson('/api/v1/compare/merge', ['ids' => [1, 1]])->assertUnprocessable();
        $this->postJson('/api/v1/compare/merge', ['ids' => []])->assertOk()->assertJsonCount(4, 'data');
    }

    // ---- The specs editor (admin) ----

    public function test_staff_with_products_update_replace_the_specs_and_it_is_audited(): void
    {
        $product = $this->makeProduct(['name' => 'Lamp']);
        $product->specs()->create(['name' => 'Old', 'value' => 'x']);

        foreach ([$this->makeCustomer(), $this->makeStaff('order_staff')] as $user) {
            Sanctum::actingAs($user);
            $this->getJson("/api/v1/admin/products/{$product->id}/specs")->assertForbidden();
            $this->putJson("/api/v1/admin/products/{$product->id}/specs", ['specs' => []])->assertForbidden();
        }

        Sanctum::actingAs($this->makeStaff('product_manager'));
        $specs = [
            ['name' => 'Screen', 'name_km' => 'អេក្រង់', 'value' => '16 inch', 'value_km' => '១៦ អ៊ីញ'],
            ['name' => 'Weight', 'name_km' => null, 'value' => '2.5 kg', 'value_km' => null],
        ];
        $this->putJson("/api/v1/admin/products/{$product->id}/specs", ['specs' => $specs])->assertOk()->assertJsonPath('data', $specs);
        $this->getJson("/api/v1/admin/products/{$product->id}/specs")->assertOk()->assertJsonPath('data', $specs);
        $this->assertSame(2, ProductSpec::count()); // the old row was replaced

        $log = AuditLog::where('action', 'product.specs_updated')->latest('id')->firstOrFail();
        $this->assertEquals(['before' => 1, 'after' => 2, 'names' => ['Screen', 'Weight']], $log->metadata);

        // Saving the same list again changes nothing and writes no new entry
        $this->putJson("/api/v1/admin/products/{$product->id}/specs", ['specs' => $specs])->assertOk();
        $this->assertSame(1, AuditLog::where('action', 'product.specs_updated')->count());
    }

    public function test_the_specs_are_checked(): void
    {
        $product = $this->makeProduct();
        Sanctum::actingAs($this->makeStaff('product_manager'));
        $put = fn (array $specs) => $this->putJson("/api/v1/admin/products/{$product->id}/specs", ['specs' => $specs]);

        $tooMany = array_map(fn (int $n) => ['name' => "Spec {$n}", 'value' => 'x'], range(1, 31));
        $put($tooMany)->assertUnprocessable()->assertJsonPath('errors.specs.0', 'A product can have at most 30 specifications.');
        $put(array_slice($tooMany, 0, 30))->assertOk()->assertJsonCount(30, 'data');

        $put([['name' => 'Screen', 'value' => 'a'], ['name' => 'screen', 'value' => 'b']])
            ->assertUnprocessable()->assertJsonValidationErrors(['specs.1.name' => 'Each specification name can be used once.']);
        $put([['name' => '', 'value' => 'a']])->assertUnprocessable()->assertJsonValidationErrors('specs.0.name');
        $put([['name' => 'A', 'value' => '']])->assertUnprocessable()->assertJsonValidationErrors('specs.0.value');
        $put([['name' => str_repeat('a', 101), 'value' => 'x']])->assertUnprocessable();

        // An empty list removes all
        $put([])->assertOk()->assertJsonPath('data', []);
        $this->assertSame(0, $product->specs()->count());
    }
}
