<?php

namespace Tests\Feature;

use App\Console\Commands\CleanTestData;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Part 19: shop:clean-test-data. A dry run changes nothing; --force removes only the listed test
 * data and never the keep list, the audit log, roles, permissions, delivery zones or categories.
 */
class CleanTestDataCommandTest extends TestCase
{
    /** Tables the tests compare before and after */
    private const TABLES = [
        'users', 'role_user', 'roles', 'permissions', 'permission_role', 'delivery_zones', 'delivery_zone_provinces',
        'categories', 'products', 'product_variants', 'product_images', 'orders', 'order_items', 'payments',
        'order_status_histories', 'coupons', 'coupon_usages', 'flash_sales', 'flash_sale_products',
        'promotional_banners', 'notifications', 'personal_access_tokens', 'addresses', 'carts', 'cart_items',
        'audit_logs', 'stock_movements', 'loyalty_accounts', 'loyalty_transactions', 'reviews', 'messages',
        'conversations', 'wishlists', 'wishlist_items', 'product_comparisons', 'recently_viewed_products', 'refunds',
        'return_requests', 'payment_events', 'product_specs', 'product_variant_values', 'password_reset_tokens',
    ];

    // A user with a fixed id and one role (ids matter: the command's lists are ids)
    private function user(int $id, string $role, array $attributes = []): User
    {
        $user = User::factory()->create(['id' => $id, 'email' => "user{$id}@example.com"] + $attributes);
        $user->roles()->attach(Role::where('name', $role)->value('id'));

        return $user->fresh();
    }

    private function product(int $id, string $slug, array $attributes = []): Product
    {
        return Model::unguarded(fn () => $this->makeProduct(['id' => $id, 'slug' => $slug, 'name' => $slug] + $attributes));
    }

    private function variant(int $id, int $productId, string $sku): void
    {
        Model::unguarded(fn () => ProductVariant::create([
            'id' => $id, 'product_id' => $productId, 'sku' => $sku, 'price' => null, 'stock_quantity' => 10, 'is_active' => true,
        ]));
    }

    private function notify(User $user): void
    {
        DB::table('notifications')->insert([
            'id' => (string) Str::uuid(), 'type' => 'order.placed', 'notifiable_type' => User::class,
            'notifiable_id' => $user->id, 'data' => '{}', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    // A notification shaped like the app's own: {"key": ..., "params": {...}}
    private function notifyAbout(int $userId, string $type, array $params): void
    {
        DB::table('notifications')->insert([
            'id' => (string) Str::uuid(), 'type' => $type, 'notifiable_type' => User::class, 'notifiable_id' => $userId,
            'data' => json_encode(['key' => $type, 'params' => $params]), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** @return array<string, int> */
    private function counts(): array
    {
        return collect(self::TABLES)->mapWithKeys(fn (string $table) => [$table => DB::table($table)->count()])->all();
    }

    /**
     * A small copy of the development database: kept and test users, orders, products, options,
     * banners with picture files, flash sales, coupons, notifications and an audit entry.
     */
    private function seedShop(): void
    {
        Storage::fake('public');

        $admin = $this->user(1, 'super_admin');
        $admin->roles()->attach(Role::where('name', 'customer')->value('id')); // so the admin can check out in this test
        $scott = $this->user(9, 'customer');
        $this->user(12, 'store_manager');
        $tester = $this->user(2, 'customer');
        $this->user(5, 'order_staff');
        $this->user(16, 'customer');
        $this->user(3, 'customer', ['name' => 'Admin Scott', 'email' => 'user3@gmail.com']);
        $this->user(4, 'customer', ['name' => 'Kingsleyy', 'email' => 'user4@gmail.com']);
        $undecided = $this->user(20, 'customer'); // on neither list: must be kept

        $kept = $this->product(2, 'pixel-lite');
        $lamp = $this->product(8, 'draft-test-lamp');
        $this->product(12, 'asus-g16', ['has_variants' => true]);
        $qa = $this->product(14, 'qa-test-product');
        $this->variant(1, 12, 'TSHIRT-M-BLACK');
        $this->variant(2, 12, 'TSHIRT-L-BLACK');
        $this->variant(3, 12, 'TSHIRT-M-RED');
        $this->variant(20, 12, 'ASUS-KEEP');

        // Pictures of the test products (files on the fake disk)
        foreach ([8, 14, 2] as $productId) {
            $path = UploadedFile::fake()->image('p.png')->store("products/{$productId}", 'public');
            DB::table('product_images')->insert(['product_id' => $productId, 'path' => $path, 'is_main' => true, 'sort_order' => 0]);
        }

        // Orders: test customer, admin, Scott's customer account, and one of the undecided user (kept)
        $this->placeOrder($tester, $lamp);
        $this->placeOrder($admin, $kept);
        $this->placeOrder($scott, $qa);
        $this->placeOrder($undecided, $kept);

        // Banners 1 and 2 (QA) and 3 (kept), with picture files
        foreach ([1 => 'QA Banner Electronics', 2 => 'QA Banner Scheduled', 3 => 'Real banner'] as $id => $title) {
            $path = UploadedFile::fake()->image('b.jpg')->store("banners/{$id}", 'public');
            DB::table('promotional_banners')->insert(['id' => $id, 'title' => $title, 'image_path' => $path, 'is_active' => false]);
        }

        // Flash sales 1 and 2 (over) and 3 (kept)
        foreach ([1, 2, 3] as $id) {
            DB::table('flash_sales')->insert(['id' => $id, 'name' => "Sale {$id}", 'starts_at' => now()->subDays(3), 'ends_at' => now()->subDays(2)]);
            DB::table('flash_sale_products')->insert(['flash_sale_id' => $id, 'product_id' => 2, 'discount_type' => 'percent', 'discount_value' => 10]);
        }

        // Coupons: 1 is real, 3, 4, 5 and 7 are test coupons
        foreach ([1 => 'WELCOME10', 3 => 'SUMMER15', 4 => 'QAEXPIRED', 5 => 'QAPCT20', 7 => 'QAMIN40'] as $id => $code) {
            DB::table('coupons')->insert(['id' => $id, 'code' => $code, 'type' => 'fixed', 'value' => 1, 'is_active' => true]);
        }

        $this->notify($tester);
        $this->notify($admin);

        // Kept staff alerts: two about data that goes, three about data that stays
        $deletedPayment = DB::table('payments')->where('order_id', DB::table('orders')->where('user_id', 2)->value('id'))->value('id');
        $keptOrder = DB::table('orders')->where('user_id', 20)->value('id');
        $this->notifyAbout(12, 'staff.stock.low', ['product_id' => 14, 'product_name' => 'QA Test Product']);
        $this->notifyAbout(12, 'staff.payment.flagged', ['payment_id' => $deletedPayment, 'reason' => 'test']);
        $this->notifyAbout(12, 'staff.stock.low', ['product_id' => 2, 'product_name' => 'Pixel Lite']);
        $this->notifyAbout(12, 'staff.order.new', ['order_id' => $keptOrder, 'order_number' => 'SS-KEPT']);
        // Chat: the test customer's conversation goes, Scott's customer conversation stays
        $testChat = DB::table('conversations')->insertGetId(['customer_id' => 2, 'status' => 'open', 'created_at' => now(), 'updated_at' => now()]);
        $scottChat = DB::table('conversations')->insertGetId(['customer_id' => 9, 'status' => 'open', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('messages')->insert([
            ['conversation_id' => $testChat, 'sender_id' => 2, 'sender_role' => 'customer', 'body' => 'Test', 'created_at' => now(), 'updated_at' => now()],
            ['conversation_id' => $scottChat, 'sender_id' => 9, 'sender_role' => 'customer', 'body' => 'Hi', 'created_at' => now(), 'updated_at' => now()],
        ]);
        $this->notifyAbout(1, 'staff.chat.message', ['conversation_id' => $testChat, 'preview' => 'Test']);
        $this->notifyAbout(1, 'staff.chat.message', ['conversation_id' => $scottChat, 'preview' => 'Hi']);
        // Left over from an earlier run: these point at rows that no longer exist
        $this->notifyAbout(1, 'staff.chat.message', ['conversation_id' => 9999, 'preview' => 'Gone']);
        $this->notifyAbout(12, 'staff.order.new', ['order_id' => 99999, 'order_number' => 'SS-GONE']);
        // Points without an order (order_id is null): stays
        $this->notifyAbout(9, 'loyalty.points_changed', ['kind' => 'adjusted', 'points' => 5, 'order_id' => null]);
        $tester->createToken('test');
        $admin->createToken('admin');
        $this->makeAddress($scott);
        DB::table('audit_logs')->insert(['user_id' => 1, 'action' => 'product.updated', 'description' => 'Kept.']);
    }

    public function test_a_dry_run_lists_everything_and_changes_nothing(): void
    {
        $this->seedShop();
        $before = $this->counts();

        $this->artisan('shop:clean-test-data')
            ->expectsOutputToContain('DRY RUN')
            ->expectsOutputToContain('Users on NEITHER list')
            ->expectsOutputToContain('Dry run finished. Nothing was changed.')
            ->assertSuccessful();

        $this->assertSame($before, $this->counts());
        $this->assertCount(6, Storage::disk('public')->allFiles()); // 3 product pictures + 3 banner pictures
    }

    public function test_force_removes_only_the_listed_test_data(): void
    {
        $this->seedShop();
        $before = $this->counts();
        $keptOrder = DB::table('orders')->where('user_id', 20)->value('id');
        $deletedOrders = DB::table('orders')->where('id', '!=', $keptOrder)->pluck('id')->all();
        $deletedPayments = DB::table('payments')->whereIn('order_id', $deletedOrders)->pluck('id')->all();
        $undecidedNotifications = DB::table('notifications')->where('notifiable_id', 20)->count();
        $scottAddresses = DB::table('addresses')->where('user_id', 9)->count();
        $keptProductPicture = DB::table('product_images')->where('product_id', 2)->value('path');
        $keptBannerPicture = DB::table('promotional_banners')->where('id', 3)->value('image_path');

        $this->artisan('shop:clean-test-data', ['--force' => true])
            ->expectsConfirmation('Delete all the rows and files listed above? This cannot be undone', 'yes')
            ->assertSuccessful();

        // Users: only the delete list (with 3 and 4) is gone; the keep list and the undecided user stay
        $this->assertEqualsCanonicalizing([1, 9, 12, 20], DB::table('users')->pluck('id')->all());
        // Orders: all orders of the test users, the admin and Scott's customer account; the undecided user's order stays
        $this->assertSame([$keptOrder], DB::table('orders')->pluck('id')->all());
        $this->assertSame(1, DB::table('payments')->count());
        // Products, options, banners, flash sales, coupons
        $this->assertEqualsCanonicalizing([2, 12], DB::table('products')->pluck('id')->all());
        $this->assertSame([20], DB::table('product_variants')->pluck('id')->all());
        $this->assertSame(1, (int) DB::table('products')->where('id', 12)->value('has_variants')); // still has an option, so unchanged
        $this->assertSame([3], DB::table('promotional_banners')->pluck('id')->all());
        $this->assertSame([3], DB::table('flash_sales')->pluck('id')->all());
        $this->assertSame([1], DB::table('coupons')->pluck('id')->all());
        // Notifications: all of deleted users; kept users lose only the ones about deleted orders, payments, products
        $this->assertSame(0, DB::table('notifications')->whereIn('notifiable_id', CleanTestData::DELETE_USERS)->count());
        foreach (DB::table('notifications')->pluck('data') as $data) {
            $params = json_decode($data, true)['params'] ?? [];
            $this->assertNotContains($params['order_id'] ?? null, $deletedOrders);
            $this->assertNotContains($params['payment_id'] ?? null, $deletedPayments);
            $this->assertNotContains($params['product_id'] ?? null, [8, 14]);
        }
        $this->assertSame(0, DB::table('notifications')->where('type', 'staff.payment.flagged')->count());
        $this->assertSame(['Pixel Lite'], DB::table('notifications')->where('type', 'staff.stock.low')->pluck('data')
            ->map(fn ($data) => json_decode($data, true)['params']['product_name'])->all());
        $this->assertTrue(DB::table('notifications')->where('notifiable_id', 12)->where('type', 'staff.order.new')
            ->where('data->params->order_id', $keptOrder)->exists());
        // Only the chat alert about Scott's (kept) conversation stays, and that conversation with its message
        $keptChat = DB::table('conversations')->where('customer_id', 9)->value('id');
        $this->assertSame([$keptChat], DB::table('conversations')->pluck('id')->all());
        $this->assertSame(1, DB::table('messages')->where('conversation_id', $keptChat)->count());
        $this->assertEquals([$keptChat], DB::table('notifications')->where('type', 'staff.chat.message')->pluck('data')
            ->map(fn ($data) => json_decode($data, true)['params']['conversation_id'])->all());
        $this->assertSame(1, DB::table('notifications')->where('notifiable_id', 1)->where('data', '{}')->count());
        $this->assertFalse(DB::table('notifications')->where('data->params->order_id', 99999)->exists());
        $this->assertSame(1, DB::table('notifications')->where('notifiable_id', 9)->where('type', 'loyalty.points_changed')->whereNull('data->params->order_id')->count());
        $this->assertSame($undecidedNotifications, DB::table('notifications')->where('notifiable_id', 20)->count());
        $this->assertSame([1], DB::table('personal_access_tokens')->pluck('tokenable_id')->all());
        $this->assertSame($scottAddresses, DB::table('addresses')->where('user_id', 9)->count());
        $this->assertSame(0, DB::table('addresses')->whereIn('user_id', CleanTestData::DELETE_USERS)->count());
        // Never touched
        foreach (['roles', 'permissions', 'permission_role', 'delivery_zones', 'delivery_zone_provinces', 'categories', 'audit_logs'] as $table) {
            $this->assertSame($before[$table], DB::table($table)->count(), "{$table} must not change");
        }
        $this->assertSame(1, DB::table('audit_logs')->where('user_id', 1)->count());
        // Picture files: the test ones are gone (and their empty folders), the kept one stays
        $this->assertEqualsCanonicalizing([$keptProductPicture, $keptBannerPicture], Storage::disk('public')->allFiles());
        $this->assertFalse(Storage::disk('public')->exists('products/8'));
        $this->assertFalse(Storage::disk('public')->exists('banners/1'));
    }

    public function test_force_fixes_the_product_that_loses_its_last_option_and_the_stars_of_a_kept_product(): void
    {
        $this->seedShop();
        DB::table('product_variants')->where('id', 20)->delete(); // Asus keeps only the TSHIRT-* test options
        DB::table('reviews')->insert(['user_id' => 2, 'product_id' => 2, 'rating' => 4, 'status' => 'approved', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('products')->where('id', 2)->update(['rating_average' => 4, 'reviews_count' => 1]);
        $stock = DB::table('products')->where('id', 12)->value('stock_quantity');

        $this->artisan('shop:clean-test-data', ['--force' => true])
            ->expectsOutputToContain('star rating and review count recalculated for products: 2')
            ->expectsConfirmation('Delete all the rows and files listed above? This cannot be undone', 'yes')
            ->assertSuccessful();

        $asus = DB::table('products')->where('id', 12)->first();
        $this->assertSame(0, (int) $asus->has_variants);
        $this->assertSame($stock, $asus->stock_quantity); // stock stays as it is
        $pixel = DB::table('products')->where('id', 2)->first();
        $this->assertSame(0, (int) $pixel->reviews_count);
        $this->assertEquals(0, $pixel->rating_average);
    }

    public function test_force_keeps_the_point_history_of_kept_accounts(): void
    {
        $this->seedShop();
        $scottOrder = DB::table('orders')->where('user_id', 9)->value('id');
        $testerOrder = DB::table('orders')->where('user_id', 2)->value('id');
        $scottAccount = DB::table('loyalty_accounts')->insertGetId(['user_id' => 9, 'balance' => 100]);
        $testerAccount = DB::table('loyalty_accounts')->insertGetId(['user_id' => 2, 'balance' => 50]);
        DB::table('loyalty_transactions')->insert([
            ['account_id' => $scottAccount, 'type' => 'earned', 'points' => 100, 'balance_after' => 100, 'order_id' => $scottOrder],
            ['account_id' => $testerAccount, 'type' => 'earned', 'points' => 50, 'balance_after' => 50, 'order_id' => $testerOrder],
        ]);

        $this->artisan('shop:clean-test-data', ['--force' => true])
            ->expectsConfirmation('Delete all the rows and files listed above? This cannot be undone', 'yes')
            ->assertSuccessful();

        // Scott keeps his account, balance and history row (only its order link is cleared)
        $this->assertSame(100, DB::table('loyalty_accounts')->where('id', $scottAccount)->value('balance'));
        $kept = DB::table('loyalty_transactions')->where('account_id', $scottAccount)->first();
        $this->assertSame(100, $kept->points);
        $this->assertNull($kept->order_id);
        // The test user's account and history are gone
        $this->assertFalse(DB::table('loyalty_accounts')->where('id', $testerAccount)->exists());
        $this->assertSame(1, DB::table('loyalty_transactions')->count());
    }

    public function test_it_stops_when_a_user_to_delete_has_no_test_email(): void
    {
        $this->seedShop();
        DB::table('users')->where('id', 16)->update(['email' => 'someone@gmail.com']);
        $before = $this->counts();

        $this->artisan('shop:clean-test-data', ['--force' => true])
            ->expectsOutputToContain('User 16 does not have a test email address')
            ->assertFailed();

        $this->assertSame($before, $this->counts());
    }

    public function test_answering_no_changes_nothing(): void
    {
        $this->seedShop();
        $before = $this->counts();

        $this->artisan('shop:clean-test-data', ['--force' => true])
            ->expectsConfirmation('Delete all the rows and files listed above? This cannot be undone', 'no')
            ->assertFailed();

        $this->assertSame($before, $this->counts());
    }

    public function test_it_stops_when_an_id_points_at_something_else(): void
    {
        $this->seedShop();
        DB::table('products')->where('id', 8)->update(['slug' => 'a-real-lamp']);
        DB::table('coupons')->where('id', 4)->update(['code' => 'REALCODE']);
        $before = $this->counts();

        $this->artisan('shop:clean-test-data', ['--force' => true])
            ->expectsOutputToContain('Stopped: the data does not look like the expected test data.')
            ->expectsOutputToContain('Product 8 is "a-real-lamp"')
            ->expectsOutputToContain('Coupon 4 is REALCODE, not QAEXPIRED.')
            ->assertFailed();

        $this->assertSame($before, $this->counts());
    }

    public function test_it_stops_when_users_3_or_4_are_not_the_listed_customers(): void
    {
        $this->seedShop();
        DB::table('users')->where('id', 3)->update(['name' => 'Someone Else']);
        User::find(4)->roles()->attach(Role::where('name', 'order_staff')->value('id'));
        $before = $this->counts();

        $this->artisan('shop:clean-test-data', ['--force' => true])
            ->expectsOutputToContain('User 3 is not "Admin Scott" with only the customer role and no orders.')
            ->expectsOutputToContain('User 4 is not "Kingsleyy" with only the customer role and no orders.')
            ->assertFailed();

        $this->assertSame($before, $this->counts());
    }

    public function test_it_stops_when_a_user_to_delete_is_a_super_admin(): void
    {
        $this->seedShop();
        User::find(2)->roles()->attach(Role::where('name', 'super_admin')->value('id'));

        $this->artisan('shop:clean-test-data')
            ->expectsOutputToContain('A user to delete is a super admin: 2')
            ->assertFailed();
    }
}
