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

        // Slows down password guessing and mass account creation
        RateLimiter::for('login', $perIp(5));
        RateLimiter::for('register', $perIp(5));

        // Forgot password: per IP, AND per email address, so nobody can flood one inbox
        // even from many IP addresses. Laravel's broker also refuses a new link for the same
        // account within 60 seconds (auth.passwords.users.throttle).
        RateLimiter::for('password-forgot', fn (Request $request) => [
            Limit::perMinute(5)->by('ip:'.$request->ip()),
            Limit::perHour(5)->by('email:'.mb_strtolower(trim((string) $request->input('email')))),
        ]);
        // Trying reset tokens: a token is 64 random characters, this only stops noise
        RateLimiter::for('password-reset', $perIp(10));
        // Change password while signed in: it checks the current password, so limit guessing
        RateLimiter::for('password-change', $perUser(5));

        // The payment provider's confirmation (signature checked). One provider = few IPs.
        RateLimiter::for('payment-callback', $perIp(60));

        // Shopping
        RateLimiter::for('checkout', $perUser(10));
        RateLimiter::for('delivery-quote', $perUser(60)); // coupon guessing has its own guard (CouponService)
        RateLimiter::for('order-cancel', $perUser(10));
        RateLimiter::for('payment-simulate', $perUser(20)); // simulated mode only
        RateLimiter::for('payment-check', $perUser(30));    // the order page asks every few seconds

        // Writing
        RateLimiter::for('review-create', $perUser(10));
        RateLimiter::for('review-update', $perUser(20));
        RateLimiter::for('chat-send', $perUser(20)); // customers and staff

        // Admin actions with money or passwords
        RateLimiter::for('loyalty-adjust', $perUser(30));
        RateLimiter::for('staff-password', $perUser(20));
    }
}
