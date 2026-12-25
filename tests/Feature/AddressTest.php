<?php

namespace Tests\Feature;

use App\Models\Address;
use App\Models\User;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

// Q3: a customer's saved addresses: create, edit, delete, the default rules,
// and nobody can read or change another customer's address (404).
class AddressTest extends TestCase
{
    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->customer = $this->makeCustomer();
        Sanctum::actingAs($this->customer);
    }

    private function body(array $overrides = []): array
    {
        return array_merge([
            'label' => 'Home',
            'recipient_name' => 'Dara',
            'phone' => '+855 12 345 678',
            'province' => 'Phnom Penh',
            'district' => 'Chamkar Mon',
            'address_line' => 'House 12, Street 310',
        ], $overrides);
    }

    private function create(array $overrides = []): int
    {
        return $this->postJson('/api/v1/addresses', $this->body($overrides))->assertCreated()->json('data.id');
    }

    /** @return list<int> the ids of the default addresses of the customer */
    private function defaults(): array
    {
        return $this->customer->addresses()->where('is_default', true)->pluck('id')->all();
    }

    public function test_a_guest_cannot_use_addresses(): void
    {
        $this->app['auth']->forgetGuards();

        $this->getJson('/api/v1/addresses')->assertUnauthorized();
        $this->postJson('/api/v1/addresses', $this->body())->assertUnauthorized();
    }

    public function test_creating_saves_the_fields_and_the_first_address_becomes_the_default(): void
    {
        $this->postJson('/api/v1/addresses', $this->body())
            ->assertCreated()
            ->assertJsonPath('data.label', 'Home')
            ->assertJsonPath('data.phone', '+855 12 345 678')
            ->assertJsonPath('data.is_default', true);

        // A second address is not the default unless asked
        $second = $this->create(['label' => 'Office']);
        $this->assertNotContains($second, $this->defaults());
        $this->assertCount(1, $this->defaults());
    }

    public function test_a_new_default_address_replaces_the_old_default(): void
    {
        $first = $this->create();
        $second = $this->create(['label' => 'Office', 'is_default' => true]);

        $this->assertSame([$second], $this->defaults());

        // The list shows the default first
        $this->getJson('/api/v1/addresses')
            ->assertOk()
            ->assertJsonPath('data.0.id', $second)
            ->assertJsonPath('data.1.id', $first);
    }

    public function test_the_required_fields_and_the_province_are_checked(): void
    {
        $this->postJson('/api/v1/addresses', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['label', 'recipient_name', 'phone', 'province', 'address_line']);

        $this->postJson('/api/v1/addresses', $this->body(['province' => 'Atlantis', 'phone' => 'abc']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['province', 'phone']);
    }

    public function test_a_customer_can_save_at_most_ten_addresses(): void
    {
        for ($i = 1; $i <= 10; $i++) {
            $this->create(['label' => "Place {$i}"]);
        }

        $this->postJson('/api/v1/addresses', $this->body(['label' => 'One too many']))->assertUnprocessable();
        $this->assertSame(10, $this->customer->addresses()->count());
    }

    public function test_editing_changes_only_the_fields_sent(): void
    {
        $id = $this->create();

        $this->patchJson("/api/v1/addresses/{$id}", ['address_line' => 'House 99, Street 51'])
            ->assertOk()
            ->assertJsonPath('data.address_line', 'House 99, Street 51')
            ->assertJsonPath('data.label', 'Home');
    }

    public function test_the_default_cannot_be_switched_off_without_choosing_another(): void
    {
        $first = $this->create();
        $second = $this->create(['label' => 'Office']);

        // "Not default" on the only default is ignored: a customer always has one default
        $this->patchJson("/api/v1/addresses/{$first}", ['is_default' => false])->assertOk();
        $this->assertSame([$first], $this->defaults());

        // Choosing another one moves the default
        $this->patchJson("/api/v1/addresses/{$second}/default")->assertOk()->assertJsonPath('data.0.id', $second);
        $this->assertSame([$second], $this->defaults());

        // An edit can also make an address the default
        $this->patchJson("/api/v1/addresses/{$first}", ['is_default' => true])->assertOk();
        $this->assertSame([$first], $this->defaults());
    }

    public function test_deleting_the_default_makes_the_newest_remaining_address_the_default(): void
    {
        $first = $this->create();
        $second = $this->create(['label' => 'Office']);
        $third = $this->create(['label' => 'Shop']);

        $this->deleteJson("/api/v1/addresses/{$first}")->assertOk();

        $this->assertDatabaseMissing('addresses', ['id' => $first]);
        $this->assertSame([$third], $this->defaults());

        // Deleting an address that is not the default leaves the default alone
        $this->deleteJson("/api/v1/addresses/{$second}")->assertOk();
        $this->assertSame([$third], $this->defaults());
    }

    public function test_another_customers_address_gives_a_404_and_stays_unchanged(): void
    {
        $other = $this->makeCustomer();
        $theirs = $this->makeAddress($other, ['label' => 'Their home', 'is_default' => true]);

        $this->patchJson("/api/v1/addresses/{$theirs->id}", ['label' => 'Mine now'])->assertNotFound();
        $this->patchJson("/api/v1/addresses/{$theirs->id}/default")->assertNotFound();
        $this->deleteJson("/api/v1/addresses/{$theirs->id}")->assertNotFound();

        // Their address is not in my list, and nothing changed
        $this->getJson('/api/v1/addresses')->assertOk()->assertJsonCount(0, 'data');
        $fresh = Address::findOrFail($theirs->id);
        $this->assertSame('Their home', $fresh->label);
        $this->assertTrue((bool) $fresh->is_default);
    }
}
