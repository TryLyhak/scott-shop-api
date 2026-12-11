<?php

namespace Tests;

use App\Models\Address;
use App\Models\Category;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\DeliveryZoneSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    // Every test starts from empty tables, so tests never affect each other
    use RefreshDatabase;

    // SAFETY GUARD: tests wipe the database, so refuse to run on anything but a test database.
    // This runs before any table is touched.
    protected function refreshApplication(): void
    {
        parent::refreshApplication();

        $connection = $this->app['config']->get('database.default');
        $database = (string) $this->app['config']->get("database.connections.{$connection}.database");

        if (! str_ends_with($database, '_test')) {
            throw new RuntimeException(
                "Refusing to run tests on the database '{$database}'. A test database name must end with _test."
            );
        }
    }

    protected function setUp(): void
    {
        parent::setUp();

        // No test may call a real website (PayWay...): every HTTP call must be faked with Http::fake()
        Http::preventStrayRequests();

        // Every test starts with the roles, permissions and delivery zones the shop needs
        $this->seed(RolePermissionSeeder::class);
        $this->seed(DeliveryZoneSeeder::class);
    }

    // A customer who has the "customer" role (like a real registration)
    protected function makeCustomer(array $attributes = []): User
    {
        $user = User::factory()->create($attributes);
        $user->roles()->attach(Role::where('name', 'customer')->value('id'));

        // fresh() loads the values the database filled in itself (for example is_active)
        return $user->fresh();
    }

    // A staff member with one role, for example 'order_staff' or 'super_admin'
    protected function makeStaff(string $role): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::where('name', $role)->value('id'));

        return $user->fresh();
    }

    // An active product with stock, unless the test says otherwise
    protected function makeProduct(array $attributes = []): Product
    {
        static $counter = 0;
        $counter++;

        $category = Category::firstOrCreate(['slug' => 'test-category'], ['name' => 'Test Category']);

        $product = Product::create(array_merge([
            'category_id' => $category->id,
            'name' => "Test Product {$counter}",
            'slug' => "test-product-{$counter}",
            'price' => 10,
            'stock_quantity' => 100,
            'status' => 'active',
        ], $attributes));

        return $product->fresh();
    }

    // A delivery address (in Phnom Penh unless the test says otherwise)
    protected function makeAddress(User $user, array $attributes = []): Address
    {
        $address = $user->addresses()->create(array_merge([
            'label' => 'Home',
            'recipient_name' => $user->name,
            'phone' => '012 345 678',
            'province' => 'Phnom Penh',
            'district' => 'Chamkar Mon',
            'address_line' => 'No. 12, Street 51',
            'is_default' => true,
        ], $attributes));

        return $address->fresh();
    }

    // Put a product in a customer's cart, directly in the database
    protected function putInCart(User $user, Product $product, int $quantity = 1): void
    {
        $cart = $user->cart()->firstOrCreate();
        $cart->items()->updateOrCreate(['product_id' => $product->id], ['quantity' => $quantity]);
    }

    // Place a real order through the checkout endpoint (cash on delivery unless told otherwise)
    protected function placeOrder(User $customer, Product $product, int $quantity = 1, array $overrides = []): Order
    {
        $address = $customer->addresses()->first() ?? $this->makeAddress($customer);
        $this->putInCart($customer, $product, $quantity);

        Sanctum::actingAs($customer);

        $response = $this->postJson('/api/v1/checkout', array_merge([
            'address_id' => $address->id,
            'payment_method' => 'cod',
            'idempotency_key' => Str::random(24),
        ], $overrides))->assertCreated();

        // Forget the login again: a helper must not leave the test silently signed in as this customer
        $this->app['auth']->forgetGuards();

        return Order::findOrFail($response->json('data.id'));
    }

    // Places many orders in a row, for tests that need a long history.
    // The checkout limit (10 a minute) is switched off here only, so the test can create them quickly.
    protected function placeManyOrders(User $customer, Product $product, int $count): Order
    {
        $this->withoutMiddleware(ThrottleRequests::class);

        $last = null;
        for ($i = 0; $i < $count; $i++) {
            $last = $this->placeOrder($customer, $product, 1);
        }

        $this->withMiddleware(ThrottleRequests::class);

        return $last;
    }

    // The body of a payment confirmation for one payment (a new transaction number each time)
    protected function confirmationPayload(Payment $payment, array $overrides = []): array
    {
        return array_merge([
            'merchant_reference' => $payment->merchant_reference,
            'provider_reference' => 'SBX-'.Str::upper(Str::random(10)),
            'amount' => (float) $payment->amount,
            'status' => 'paid',
        ], $overrides);
    }

    // Sends a confirmation to the sandbox route, signed the way a bank callback would be.
    // Options: 'signature' => a text to send instead (null = send none),
    //          'send'      => a different body than the one that was signed
    protected function sendConfirmation(array $payload, array $options = []): TestResponse
    {
        $signedText = json_encode($payload);
        $sentText = $options['send'] ?? $signedText;

        $signature = array_key_exists('signature', $options)
            ? $options['signature']
            : hash_hmac('sha256', $signedText, (string) config('payments.sandbox_secret'));

        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        if ($signature !== null) {
            $server['HTTP_X_SIGNATURE'] = $signature;
        }

        return $this->call('POST', '/api/v1/payments/sandbox/confirm', [], [], [], $server, $sentText);
    }
}
