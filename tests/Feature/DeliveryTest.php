<?php

namespace Tests\Feature;

use App\Models\DeliveryZone;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DeliveryTest extends TestCase
{
    public function test_the_public_zone_list_shows_the_active_zones_with_their_provinces(): void
    {
        $zones = collect($this->getJson('/api/v1/delivery/zones')->assertOk()->json('data'));

        $this->assertCount(2, $zones);
        $this->assertSame(['Phnom Penh'], $zones->firstWhere('name', 'Phnom Penh')['provinces']);
        $this->assertCount(24, $zones->firstWhere('name', 'Provinces')['provinces']);
    }

    public function test_the_quote_is_worked_out_from_the_saved_cart(): void
    {
        $customer = $this->makeCustomer();
        $address = $this->makeAddress($customer);
        $this->putInCart($customer, $this->makeProduct(['price' => 12]), 1);

        Sanctum::actingAs($customer);

        $response = $this->getJson("/api/v1/delivery/quote?address_id={$address->id}")
            ->assertOk()
            ->assertJsonPath('data.delivery.zone', 'Phnom Penh')
            ->assertJsonPath('data.delivery.is_free', false);

        $this->assertEquals(12, $response->json('data.subtotal'));
        $this->assertEquals(1.5, $response->json('data.delivery.fee'));
        $this->assertEquals(38, $response->json('data.delivery.amount_to_free_delivery'));
        $this->assertEquals(13.5, $response->json('data.total'));
    }

    public function test_the_quote_matches_what_the_checkout_charges(): void
    {
        $customer = $this->makeCustomer();
        $address = $this->makeAddress($customer, ['province' => 'Siem Reap']);
        $this->putInCart($customer, $this->makeProduct(['price' => 14]), 2);

        Sanctum::actingAs($customer);

        $quoted = $this->getJson("/api/v1/delivery/quote?address_id={$address->id}")->assertOk()->json('data.total');

        $charged = $this->postJson('/api/v1/checkout', [
            'address_id'      => $address->id,
            'payment_method'  => 'cod',
            'expected_total'  => $quoted,
            'idempotency_key' => Str::random(24),
        ])->assertCreated()->json('data.total');

        $this->assertEquals(31, $quoted);   // 2 x 14 plus 3 delivery
        $this->assertEquals($quoted, $charged);
    }

    public function test_a_quote_needs_one_of_the_customers_own_addresses(): void
    {
        $customer = $this->makeCustomer();
        $stranger = $this->makeCustomer();
        $strangersAddress = $this->makeAddress($stranger);

        Sanctum::actingAs($customer);

        $this->getJson("/api/v1/delivery/quote?address_id={$strangersAddress->id}")->assertNotFound();
        $this->getJson('/api/v1/delivery/quote')->assertUnprocessable();
    }

    public function test_no_quote_is_given_for_a_switched_off_zone(): void
    {
        DeliveryZone::where('name', 'Provinces')->update(['is_active' => false]);

        $customer = $this->makeCustomer();
        $address = $this->makeAddress($customer, ['province' => 'Siem Reap']);
        $this->putInCart($customer, $this->makeProduct(), 1);

        Sanctum::actingAs($customer);

        $this->getJson("/api/v1/delivery/quote?address_id={$address->id}")
            ->assertUnprocessable()
            ->assertJson(['message' => 'We do not deliver to this province yet.']);
    }

    public function test_a_fee_changed_by_the_super_admin_applies_to_new_quotes(): void
    {
        $zone = DeliveryZone::where('name', 'Phnom Penh')->firstOrFail();

        Sanctum::actingAs($this->makeStaff('super_admin'));
        $this->patchJson("/api/v1/admin/delivery-zones/{$zone->id}", ['fee' => 2])->assertOk();

        $customer = $this->makeCustomer();
        $address = $this->makeAddress($customer);
        $this->putInCart($customer, $this->makeProduct(['price' => 12]), 1);

        Sanctum::actingAs($customer);

        $response = $this->getJson("/api/v1/delivery/quote?address_id={$address->id}")->assertOk();

        $this->assertEquals(2, $response->json('data.delivery.fee'));
        $this->assertEquals(14, $response->json('data.total'));
    }

    public function test_a_negative_fee_is_refused(): void
    {
        $zone = DeliveryZone::where('name', 'Phnom Penh')->firstOrFail();

        Sanctum::actingAs($this->makeStaff('super_admin'));

        $this->patchJson("/api/v1/admin/delivery-zones/{$zone->id}", ['fee' => -1])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('fee');

        $this->assertEquals(1.5, $zone->fresh()->fee);
    }
}
