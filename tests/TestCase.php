<?php

namespace Tests;

use App\Models\Address;
use App\Models\Cart;
use App\Models\Category;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Services\CartService;
use App\Services\CouponService;
use App\Services\DeliveryService;
use App\Services\LoyaltyService;
use Closure;
use Database\Seeders\DeliveryZoneSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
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

    /**
     * Adds "expected_total" to a checkout request: the total the checkout page shows right now.
     * It is worked out like GET /delivery/quote, but without a request (no login, no rate limit).
     * 0 when there is no total to show (empty cart, refused coupon...): that checkout is refused anyway.
     */
    protected function withExpectedTotal(User $customer, array $data): array
    {
        $customer = $customer->fresh();
        $subtotalCents = (int) round(app(CartService::class)->summarize(Cart::where('user_id', $customer->id)->first())['subtotal'] * 100);

        try {
            $discountCents = empty($data['coupon_code'])
                ? 0
                : app(CouponService::class)->evaluate($customer, $data['coupon_code'], $subtotalCents)['discount_cents'];
            $goodsCents = $subtotalCents - $discountCents;
            $pointsCents = app(LoyaltyService::class)->evaluate($customer, $data['redeem_points'] ?? 0, $goodsCents)['discount_cents'];
        } catch (ValidationException) {
            return $data + ['expected_total' => 0];
        }

        $delivery = app(DeliveryService::class)->quote(Address::findOrFail($data['address_id'])->province, $subtotalCents);
        $feeCents = (int) round(($delivery['fee'] ?? 0) * 100);

        // "+" keeps an expected_total that the test chose itself
        return $data + ['expected_total' => ($goodsCents - $pointsCents + $feeCents) / 100];
    }

    // Place a real order through the checkout endpoint (cash on delivery unless told otherwise)
    protected function placeOrder(User $customer, Product $product, int $quantity = 1, array $overrides = []): Order
    {
        $address = $customer->addresses()->first() ?? $this->makeAddress($customer);
        $this->putInCart($customer, $product, $quantity);

        Sanctum::actingAs($customer);

        $response = $this->postJson('/api/v1/checkout', $this->withExpectedTotal($customer, array_merge([
            'address_id' => $address->id,
            'payment_method' => 'cod',
            'idempotency_key' => Str::random(24),
        ], $overrides)))->assertCreated();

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

    // ---- RACE TESTS -------------------------------------------------------------------------
    // Two requests at the same moment cannot run side by side in one PHP test. Instead a race test
    // replays the dangerous moment exactly: request B runs normally, and right after one of its
    // queries a SECOND database connection commits what request A would have done (afterOnce()).

    /**
     * Commits the test's own transaction so a second connection can see the rows, and returns that
     * second connection ("race", the same test database). All tables are wiped after the test, so
     * the next test starts from empty tables exactly like with RefreshDatabase.
     */
    protected function startRaceTest(): Connection
    {
        while (DB::transactionLevel() > 0) {
            DB::commit();
        }

        $default = config('database.default');
        config(['database.connections.race' => config("database.connections.{$default}")]);
        $race = DB::connection('race');

        if (! str_ends_with((string) $race->getDatabaseName(), '_test')) {
            throw new RuntimeException('A race test may only use a test database.');
        }

        // A write that has to wait for a lock of the test's request gives up after 1 second
        // (so a test can check that it was blocked, instead of hanging)
        $race->statement('SET SESSION innodb_lock_wait_timeout = 1');

        $this->beforeApplicationDestroyed(function () {
            DB::purge('race');
            $this->wipeAllTables();
        });

        return $race;
    }

    /**
     * Runs $write on the race connection and returns true when it had to wait for a lock
     * of the request under test (MySQL error 1205, "Lock wait timeout exceeded").
     */
    protected function raceWriteIsBlocked(Closure $write): bool
    {
        try {
            $write();

            return false;
        } catch (QueryException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) !== 1205) {
                throw $e;
            }

            return true;
        }
    }

    // Runs $then once, right after the first query whose SQL contains $sqlPart (and not $notPart)
    protected function afterOnce(string $sqlPart, Closure $then, ?string $notPart = null): void
    {
        $done = false;
        DB::listen(function (QueryExecuted $query) use (&$done, $sqlPart, $notPart, $then) {
            if ($done || $query->connectionName === 'race' || ! str_contains($query->sql, $sqlPart)) {
                return;
            }
            if ($notPart !== null && str_contains($query->sql, $notPart)) {
                return;
            }
            $done = true;
            $then();
        });
    }

    /**
     * Runs $run and returns the SQL of the queries that ran inside the LAST transaction it opened,
     * in order. (The test's own RefreshDatabase transaction is level 1, so each transaction of the
     * code starts at level 2. A transaction nested inside it, level 3+, stays in the same list.)
     *
     * @return array<int, string>
     */
    protected function queriesInsideTransaction(Closure $run): array
    {
        $transactions = [];
        Event::listen(TransactionBeginning::class, function () use (&$transactions) {
            if (DB::transactionLevel() === 2) {
                $transactions[] = [];
            }
        });
        DB::listen(function (QueryExecuted $query) use (&$transactions) {
            if ($transactions !== [] && DB::transactionLevel() >= 2 && $query->connectionName !== 'race') {
                $transactions[array_key_last($transactions)][] = $query->sql;
            }
        });

        $run();

        return $transactions === [] ? [] : $transactions[array_key_last($transactions)];
    }

    // Empties every table except "migrations" (only ever on the _test database, see refreshApplication)
    private function wipeAllTables(): void
    {
        $tables = collect(DB::select('SHOW TABLES'))->map(fn ($row) => array_values((array) $row)[0]);

        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        foreach ($tables->reject(fn ($table) => $table === 'migrations') as $table) {
            DB::table($table)->truncate();
        }
        DB::statement('SET FOREIGN_KEY_CHECKS=1');
    }
}
