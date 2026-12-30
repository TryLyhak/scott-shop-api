<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureRateLimits();

        // ONE password rule for register, reset and change password:
        // at least 8 characters, with at least one letter and one number. Use: Password::defaults()
        Password::defaults(fn () => Password::min(8)->letters()->numbers());
    }

    /**
     * Rate limits, used in routes/api.php as ->middleware('throttle:name').
     *
     * Each NAME has its own counter. (A plain "throttle:10,1" shares ONE counter per user
     * across every route, so 20 chat messages would also block the checkout.)
     * Too many requests = HTTP 429, with a Retry-After header saying how many seconds to wait.
     */
    private function configureRateLimits(): void
    {
        // Per signed-in user (or per IP address for a guest)
        $perUser = fn (int $perMinute) => fn (Request $request) => Limit::perMinute($perMinute)
            ->by((string) ($request->user()?->id ?? $request->ip()));

        // Per IP address: for guests (login, register) and for payment providers calling us
        $perIp = fn (int $perMinute) => fn (Request $request) => Limit::perMinute($perMinute)
            ->by((string) $request->ip());

        // The email as a counter key: "Target@x.com " = "target@x.com". The limit runs BEFORE
        // validation, so anything that is not text (e.g. a list) becomes '' instead of a 500.
        $emailKey = function (Request $request): string {
            $email = $request->input('email');

            return 'email:'.(is_string($email) ? mb_strtolower(trim($email)) : '');
        };

        // Slows down password guessing and mass account creation.
        // Login: per IP address, AND per email address, so one account cannot be attacked
        // from many IP addresses (10 tries in 15 minutes; "Target@x.com " = "target@x.com").
        RateLimiter::for('login', fn (Request $request) => [
            Limit::perMinute(5)->by('ip:'.$request->ip()),
            Limit::perMinutes(15, 10)->by($emailKey($request)),
        ]);
        RateLimiter::for('register', $perIp(5));

        // Forgot password: per IP, AND per email address, so nobody can flood one inbox
        // even from many IP addresses. Laravel's broker also refuses a new link for the same
        // account within 60 seconds (auth.passwords.users.throttle).
        RateLimiter::for('password-forgot', fn (Request $request) => [
            Limit::perMinute(5)->by('ip:'.$request->ip()),
            Limit::perHour(5)->by($emailKey($request)),
        ]);
        // Trying reset tokens: a token is 64 random characters, this only stops noise
        RateLimiter::for('password-reset', $perIp(10));
        // Checking the current password while signed in: limit guessing. Used by "change password"
        // AND by the profile (a new email needs the password), so both share ONE counter.
        // No password sent (e.g. only a new name or language) = nothing to guess, so no limit.
        RateLimiter::for('password-change', fn (Request $request) => $request->input('current_password') === null
            ? Limit::none()
            : $perUser(5)($request));

        // The payment provider's confirmation (signature checked). One provider = few IPs.
        RateLimiter::for('payment-callback', $perIp(60));

        // Shopping
        RateLimiter::for('checkout', $perUser(10));
        RateLimiter::for('delivery-quote', $perUser(60)); // coupon guessing has its own guard (CouponService)
        RateLimiter::for('order-cancel', $perUser(10));
        RateLimiter::for('return-request', $perUser(10));
        RateLimiter::for('payment-simulate', $perUser(20)); // simulated mode only
        RateLimiter::for('payment-check', $perUser(30));    // the order page asks every few seconds

        // Writing
        RateLimiter::for('review-create', $perUser(10));
        RateLimiter::for('review-update', $perUser(20));
        RateLimiter::for('chat-send', $perUser(20)); // customers and staff

        // Lists the shop keeps for each customer (each has its own counter)
        RateLimiter::for('recently-viewed', $perUser(60));
        RateLimiter::for('recently-viewed-merge', $perUser(10));
        RateLimiter::for('compare', $perUser(60));
        RateLimiter::for('compare-merge', $perUser(10));

        // Public product lookups (a guest's recently viewed list, the compare page)
        RateLimiter::for('product-lookup', $perUser(60));
        RateLimiter::for('product-compare', $perUser(60));
        // Searching products, also the suggestions while typing (about 1 request per typed word).
        // Per IP address: this public route does not read who is signed in. Several customers can
        // share one address (a phone network, an office), so it is generous.
        // The same address without a search is only looking around: no limit.
        RateLimiter::for('product-search', fn (Request $request) => $request->filled('search')
            ? $perIp(120)($request)
            : Limit::none());

        // Admin: report downloads build big files
        RateLimiter::for('report-export', $perUser(20));

        // Admin actions with money or passwords
        RateLimiter::for('loyalty-adjust', $perUser(30));
        RateLimiter::for('staff-password', $perUser(20));
    }
}
