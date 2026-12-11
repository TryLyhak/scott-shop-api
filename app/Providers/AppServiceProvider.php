<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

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

        // The payment provider's confirmation (signature checked). One provider = few IPs.
        RateLimiter::for('payment-callback', $perIp(60));

        // Shopping
        RateLimiter::for('checkout', $perUser(10));
        RateLimiter::for('delivery-quote', $perUser(60)); // coupon guessing has its own guard (CouponService)
        RateLimiter::for('order-cancel', $perUser(10));
        RateLimiter::for('payment-simulate', $perUser(20)); // sandbox only

        // Writing
        RateLimiter::for('review-create', $perUser(10));
        RateLimiter::for('review-update', $perUser(20));
        RateLimiter::for('chat-send', $perUser(20)); // customers and staff

        // Admin actions with money or passwords
        RateLimiter::for('loyalty-adjust', $perUser(30));
        RateLimiter::for('staff-password', $perUser(20));
    }
}
