<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\ReviewService;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Removes the test data of the development database (Part 19).
 *
 * DRY RUN by default: it only counts and prints what it would delete. It deletes only with
 * --force (and a "yes" in the terminal), inside one database transaction, children first so the
 * foreign keys never block it. Picture files are removed only after the transaction succeeded.
 *
 * It never touches: the keep-list users, the audit log, roles, permissions, delivery zones and fees,
 * categories, settings, and products that are not on the list.
 */
class CleanTestData extends Command
{
    protected $signature = 'shop:clean-test-data
                            {--force : Really delete (without it, this is a dry run that changes nothing)}';

    protected $description = 'Dry run (default) or delete the test data of the development database';

    /** Never deleted: Scott's admin (1), Scott's customer account (9), the 4 qa.* staff users (12-15). */
    public const KEEP_USERS = [1, 9, 12, 13, 14, 15];

    /** Test customers and old test staff, with everything they own (Scott added 3 and 4 in Part 19). */
    public const DELETE_USERS = [2, 3, 4, 5, 6, 7, 8, 10, 11, 16];

    /**
     * Users to delete that have a real-looking email: each must still have exactly this name,
     * only the customer role and no orders. All others on the delete list need a test email.
     */
    public const DELETE_USERS_BY_NAME = [3 => 'Admin Scott', 4 => 'Kingsleyy'];

    /** All orders of these accounts go too (nothing is restored: stock stays as it is). */
    public const CLEAR_ORDERS_OF = [1, 9];

    /** QA banners (title must start with "QA Banner"). */
    public const BANNERS = [1, 2];

    /** Test flash sales (must not be running now). */
    public const FLASH_SALES = [1, 2];

    /** Test products, checked by slug before anything is deleted. */
    public const PRODUCTS = [8 => 'draft-test-lamp', 14 => 'qa-test-product'];

    /** The TSHIRT-* test options added by hand to Asus G16 (product 12). */
    public const VARIANTS = [1, 2, 3];

    public const VARIANTS_PRODUCT = 12;

    /** Test coupons, checked by their exact code before anything is deleted. */
    public const COUPONS = [3 => 'SUMMER15', 4 => 'QAEXPIRED', 5 => 'QAPCT20', 7 => 'QAMIN40'];

    public function handle(ReviewService $reviews): int
    {
        $force = (bool) $this->option('force');
        $this->line($force ? '<fg=red>DELETE MODE (--force)</>' : '<fg=green>DRY RUN: nothing will be changed</>');

        $problems = $this->safetyProblems();
        if ($problems !== []) {
            $this->error('Stopped: the data does not look like the expected test data.');
            foreach ($problems as $problem) {
                $this->line(" - {$problem}");
            }

            return self::FAILURE;
        }

        $this->printUsers();

        $steps = $this->steps();
        $files = $this->filesToDelete();
        $reviewedProducts = $this->reviewedProductsToRefresh();

        $this->newLine();
        $this->line('Rows per table, in the order they would be deleted:');
        $rows = [];
        foreach ($steps as $table => $query) {
            $rows[] = [$table, $query()->count()];
        }
        $this->table(['Table', $force ? 'Rows to delete' : 'Would delete'], $rows);

        $this->line('Afterwards (same transaction, the same way the app does it):');
        $this->line('  - product '.self::VARIANTS_PRODUCT.' becomes a simple product again if it has no options left (stock stays as it is)');
        $this->line('  - star rating and review count recalculated for products: '.($reviewedProducts === [] ? 'none' : implode(', ', $reviewedProducts)));

        $this->line('Picture files ('.count($files).'):');
        foreach ($files as $file) {
            $this->line("  - storage/app/public/{$file}");
        }

        if (! $force) {
            $this->newLine();
            $this->info('Dry run finished. Nothing was changed. Run again with --force to delete.');

            return self::SUCCESS;
        }

        if (! $this->confirm('Delete all the rows and files listed above? This cannot be undone', false)) {
            $this->warn('Cancelled. Nothing was changed.');

            return self::FAILURE;
        }

        // One transaction: if any step fails, nothing at all is deleted
        $deleted = DB::transaction(function () use ($steps, $reviews, $reviewedProducts) {
            $counts = [];
            foreach ($steps as $table => $query) {
                $counts[] = [$table, $query()->delete()];
            }

            // Like ProductVariantService::delete(): no options left means a simple product again
            DB::table('products')->where('id', self::VARIANTS_PRODUCT)->where('has_variants', true)
                ->whereNotExists(fn (Builder $q) => $q->from('product_variants')->whereColumn('product_variants.product_id', 'products.id'))
                ->update(['has_variants' => false]);

            // Kept products that lost a review show the right stars again
            foreach ($reviewedProducts as $productId) {
                $reviews->refreshProductStats($productId);
            }

            return $counts;
        });
        $this->table(['Table', 'Deleted'], $deleted);

        // Files last, only after the rows are gone for good
        $disk = Storage::disk('public');
        foreach ($files as $file) {
            $disk->delete($file);
        }
        foreach ($this->folders() as $folder) {
            if ($disk->exists($folder) && $disk->allFiles($folder) === []) {
                $disk->deleteDirectory($folder);
            }
        }
        $this->info('Done. '.count($files).' picture files removed.');

        return self::SUCCESS;
    }

    /**
     * Checks that every id still points at the test row Scott listed, so the command can never
     * delete real data on a database where the ids mean something else.
     *
     * @return list<string>
     */
    private function safetyProblems(): array
    {
        $problems = [];

        if (array_intersect(self::KEEP_USERS, self::DELETE_USERS) !== []) {
            $problems[] = 'A user is on both the keep list and the delete list.';
        }

        // Every user to delete must look like the test account Scott listed (the email is never printed)
        foreach (User::with('roles')->whereIn('id', self::DELETE_USERS)->get() as $user) {
            $expectedName = self::DELETE_USERS_BY_NAME[$user->id] ?? null;

            if ($expectedName === null && ! preg_match('/@(test\.com|example\.com)$/i', (string) $user->email)) {
                $problems[] = "User {$user->id} does not have a test email address (@test.com or @example.com).";
            }

            if ($expectedName !== null) {
                $onlyCustomer = $user->roles->pluck('name')->all() === ['customer'];
                $hasOrders = DB::table('orders')->where('user_id', $user->id)->exists();

                if ($user->name !== $expectedName || ! $onlyCustomer || $hasOrders) {
                    $problems[] = "User {$user->id} is not \"{$expectedName}\" with only the customer role and no orders.";
                }
            }
        }

        $admins = User::whereIn('id', self::DELETE_USERS)->whereHas('roles', fn ($q) => $q->where('name', 'super_admin'))->pluck('id');
        if ($admins->isNotEmpty()) {
            $problems[] = 'A user to delete is a super admin: '.$admins->join(', ');
        }

        foreach (DB::table('promotional_banners')->whereIn('id', self::BANNERS)->get() as $banner) {
            if (! str_starts_with((string) $banner->title, 'QA Banner')) {
                $problems[] = "Banner {$banner->id} is not a QA banner.";
            }
        }

        foreach (DB::table('products')->whereIn('id', array_keys(self::PRODUCTS))->get() as $product) {
            if ($product->slug !== self::PRODUCTS[$product->id]) {
                $problems[] = "Product {$product->id} is \"{$product->slug}\", not \"".self::PRODUCTS[$product->id].'".';
            }
        }

        foreach (DB::table('product_variants')->whereIn('id', self::VARIANTS)->get() as $variant) {
            if ($variant->product_id !== self::VARIANTS_PRODUCT || ! str_starts_with((string) $variant->sku, 'TSHIRT-')) {
                $problems[] = "Variant {$variant->id} is not a TSHIRT-* option of product ".self::VARIANTS_PRODUCT.'.';
            }
        }

        foreach (DB::table('coupons')->whereIn('id', array_keys(self::COUPONS))->get() as $coupon) {
            if ($coupon->code !== self::COUPONS[$coupon->id]) {
                $problems[] = "Coupon {$coupon->id} is {$coupon->code}, not ".self::COUPONS[$coupon->id].'.';
            }
        }

        $running = DB::table('flash_sales')->whereIn('id', self::FLASH_SALES)->where('starts_at', '<=', now())->where('ends_at', '>', now())->pluck('id');
        if ($running->isNotEmpty()) {
            $problems[] = 'Flash sale running right now: '.$running->join(', ');
        }

        // Kept order lines must not point at a product or flash sale that goes (the database would refuse)
        $orders = $this->orderIds();
        $blocking = DB::table('order_items')->whereNotIn('order_id', $orders)
            ->where(fn (Builder $q) => $q->whereIn('product_id', array_keys(self::PRODUCTS))->orWhereIn('flash_sale_id', self::FLASH_SALES))
            ->count();
        if ($blocking > 0) {
            $problems[] = "{$blocking} kept order lines use a product or flash sale on the delete list.";
        }

        // The audit log is never changed: a deleted user with audit entries would lose the link
        $audit = DB::table('audit_logs')->whereIn('user_id', self::DELETE_USERS)->count();
        if ($audit > 0) {
            $problems[] = "{$audit} audit log entries belong to users on the delete list.";
        }

        return $problems;
    }

    // Users to delete, users kept, and users on neither list (kept, but Scott should decide)
    private function printUsers(): void
    {
        $users = User::with('roles')->orderBy('id')->get();
        $describe = fn (User $user) => [
            $user->id,
            $user->name,
            $user->roles->pluck('name')->join(', '),
            DB::table('orders')->where('user_id', $user->id)->count(),
        ];

        $this->newLine();
        $this->line('Users that would be DELETED:');
        $this->table(['Id', 'Name', 'Roles', 'Orders'], $users->whereIn('id', self::DELETE_USERS)->map($describe)->values()->all());

        $this->line('Users that are KEPT (their orders listed in CLEAR_ORDERS_OF still go):');
        $this->table(['Id', 'Name', 'Roles', 'Orders'], $users->whereIn('id', self::KEEP_USERS)->map($describe)->values()->all());

        $undecided = $users->whereNotIn('id', [...self::KEEP_USERS, ...self::DELETE_USERS]);
        if ($undecided->isNotEmpty()) {
            $this->warn('Users on NEITHER list (kept for now, please decide):');
            $this->table(['Id', 'Name', 'Roles', 'Orders'], $undecided->map($describe)->values()->all());
        }
    }

    /** @return Collection<int, int> */
    private function orderIds(): Collection
    {
        return DB::table('orders')->whereIn('user_id', [...self::DELETE_USERS, ...self::CLEAR_ORDERS_OF])->pluck('id');
    }

    /**
     * One query per table, children before parents. Each returns the rows to count (dry run) or
     * delete (--force). The id lists are read once, before anything is deleted.
     *
     * @return array<string, callable(): Builder>
     */
    private function steps(): array
    {
        $orders = $this->orderIds()->all();
        $users = self::DELETE_USERS;
        $products = array_keys(self::PRODUCTS);
        $payments = DB::table('payments')->whereIn('order_id', $orders)->pluck('id')->all();
        $accounts = DB::table('loyalty_accounts')->whereIn('user_id', $users)->pluck('id')->all();
        $conversations = DB::table('conversations')->whereIn('customer_id', $users)->pluck('id')->all();
        $carts = DB::table('carts')->whereIn('user_id', $users)->pluck('id')->all();
        $wishlists = DB::table('wishlists')->whereIn('user_id', $users)->pluck('id')->all();
        $emails = DB::table('users')->whereIn('id', $users)->pluck('email')->all();
        $variants = DB::table('product_variants')
            ->where(fn (Builder $q) => $q->whereIn('id', self::VARIANTS)->orWhereIn('product_id', $products))
            ->pluck('id')->all();
        $userType = User::class;

        $table = fn (string $name) => DB::table($name);

        // A notification "points at" a row through params.<key>: true when that row is deleted now
        // or does not exist any more (for example removed by an earlier run of this command).
        // The JSON value is compared as text on both sides: MySQL refuses to compare the text 'null'
        // with a number inside a DELETE (strict mode).
        $pointsAt = fn (string $key, string $target, array $deletedIds) => fn (Builder $q) => $q
            ->whereIn("data->params->{$key}", array_map('strval', $deletedIds))
            ->orWhere(fn (Builder $missing) => $missing
                ->whereNotNull("data->params->{$key}")
                ->whereNotIn("data->params->{$key}", DB::table($target)->selectRaw('CAST(id AS CHAR)')));

        return [
            // Orders and everything attached to them
            'payment_events' => fn () => $table('payment_events')->whereIn('payment_id', $payments),
            'refunds' => fn () => $table('refunds')->whereIn('order_id', $orders),
            'return_requests' => fn () => $table('return_requests')->whereIn('order_id', $orders),
            'payments' => fn () => $table('payments')->whereIn('order_id', $orders),
            'coupon_usages' => fn () => $table('coupon_usages')->where(fn (Builder $q) => $q
                ->whereIn('order_id', $orders)->orWhereIn('user_id', $users)->orWhereIn('coupon_id', array_keys(self::COUPONS))),
            'order_status_histories' => fn () => $table('order_status_histories')->whereIn('order_id', $orders),
            'order_items' => fn () => $table('order_items')->whereIn('order_id', $orders),
            'stock_movements' => fn () => $table('stock_movements')->where(fn (Builder $q) => $q
                ->whereIn('order_id', $orders)->orWhereIn('product_id', $products)),
            // Only the test users' point history. Kept accounts (1, 9) keep theirs, so their balance still
            // matches it; the database just clears the order link when the order goes (nullOnDelete).
            'loyalty_transactions' => fn () => $table('loyalty_transactions')->whereIn('account_id', $accounts),
            'orders' => fn () => $table('orders')->whereIn('id', $orders),

            // The test users and everything they own
            'notifications' => fn () => $table('notifications')->where('notifiable_type', $userType)->whereIn('notifiable_id', $users),
            // Kept users' alerts about an order, payment (refunds carry their order), product or chat
            // (chat alerts carry their conversation, not the message) that goes now or is already gone.
            // Alerts about data that stays are kept.
            'notifications (kept users)' => fn () => $table('notifications')->where('notifiable_type', $userType)
                ->whereIn('notifiable_id', self::KEEP_USERS)
                ->where(fn (Builder $q) => $q
                    ->where($pointsAt('order_id', 'orders', $orders))
                    ->orWhere($pointsAt('payment_id', 'payments', $payments))
                    ->orWhere($pointsAt('product_id', 'products', $products))
                    ->orWhere($pointsAt('conversation_id', 'conversations', $conversations))),
            'personal_access_tokens' => fn () => $table('personal_access_tokens')->where('tokenable_type', $userType)->whereIn('tokenable_id', $users),
            'password_reset_tokens' => fn () => $table('password_reset_tokens')->whereIn('email', $emails),
            'sessions' => fn () => $table('sessions')->whereIn('user_id', $users),
            'messages' => fn () => $table('messages')->where(fn (Builder $q) => $q
                ->whereIn('conversation_id', $conversations)->orWhereIn('sender_id', $users)),
            'conversations' => fn () => $table('conversations')->whereIn('id', $conversations),
            'reviews' => fn () => $table('reviews')->where(fn (Builder $q) => $q
                ->whereIn('user_id', $users)->orWhereIn('product_id', $products)),
            'cart_items' => fn () => $table('cart_items')->where(fn (Builder $q) => $q
                ->whereIn('cart_id', $carts)->orWhereIn('product_id', $products)->orWhereIn('variant_id', $variants)),
            'carts' => fn () => $table('carts')->whereIn('id', $carts),
            'wishlist_items' => fn () => $table('wishlist_items')->where(fn (Builder $q) => $q
                ->whereIn('wishlist_id', $wishlists)->orWhereIn('product_id', $products)),
            'wishlists' => fn () => $table('wishlists')->whereIn('id', $wishlists),
            'product_comparisons' => fn () => $table('product_comparisons')->where(fn (Builder $q) => $q
                ->whereIn('user_id', $users)->orWhereIn('product_id', $products)),
            'recently_viewed_products' => fn () => $table('recently_viewed_products')->where(fn (Builder $q) => $q
                ->whereIn('user_id', $users)->orWhereIn('product_id', $products)),
            'addresses' => fn () => $table('addresses')->whereIn('user_id', $users),
            'loyalty_accounts' => fn () => $table('loyalty_accounts')->whereIn('id', $accounts),
            'role_user' => fn () => $table('role_user')->whereIn('user_id', $users),
            'users' => fn () => $table('users')->whereIn('id', $users),

            // Test promotions, products, options and banners
            'flash_sale_products' => fn () => $table('flash_sale_products')->where(fn (Builder $q) => $q
                ->whereIn('flash_sale_id', self::FLASH_SALES)->orWhereIn('product_id', $products)),
            'flash_sales' => fn () => $table('flash_sales')->whereIn('id', self::FLASH_SALES),
            'coupons' => fn () => $table('coupons')->whereIn('id', array_keys(self::COUPONS)),
            'product_variant_values' => fn () => $table('product_variant_values')->whereIn('variant_id', $variants),
            'product_variants' => fn () => $table('product_variants')->whereIn('id', $variants),
            'product_images' => fn () => $table('product_images')->whereIn('product_id', $products),
            'product_specs' => fn () => $table('product_specs')->whereIn('product_id', $products),
            'products' => fn () => $table('products')->whereIn('id', $products),
            'promotional_banners' => fn () => $table('promotional_banners')->whereIn('id', self::BANNERS),
        ];
    }

    /**
     * Kept products that lose a review from a deleted user (their stars must be recalculated).
     *
     * @return list<int>
     */
    private function reviewedProductsToRefresh(): array
    {
        return DB::table('reviews')->whereIn('user_id', self::DELETE_USERS)
            ->whereNotIn('product_id', array_keys(self::PRODUCTS))
            ->distinct()->orderBy('product_id')->pluck('product_id')->all();
    }

    /**
     * The picture files of the products and banners on the list (paths inside the public disk).
     *
     * @return list<string>
     */
    private function filesToDelete(): array
    {
        $images = DB::table('product_images')->whereIn('product_id', array_keys(self::PRODUCTS))->pluck('path');
        $banners = DB::table('promotional_banners')->whereIn('id', self::BANNERS)->pluck('image_path');

        return $images->merge($banners)->filter()->values()->all();
    }

    /** @return list<string> the per-item folders, removed when they are empty afterwards */
    private function folders(): array
    {
        return [
            ...array_map(fn (int $id) => "products/{$id}", array_keys(self::PRODUCTS)),
            ...array_map(fn (int $id) => "banners/{$id}", self::BANNERS),
        ];
    }
}
