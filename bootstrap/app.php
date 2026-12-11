<?php

use App\Http\Middleware\EnsureAccountIsActive;
use App\Http\Middleware\EnsureUserHasPermission;
use App\Http\Middleware\SetLocale;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    // Real-time chat: the private channel rules are in routes/channels.php.
    // The app signs in with a Sanctum BEARER TOKEN (no cookies), so the channel sign-in route
    // POST /api/v1/broadcasting/auth uses auth:sanctum, like every other API route.
    ->withBroadcasting(__DIR__.'/../routes/channels.php', [
        'prefix' => 'api/v1',
        'middleware' => ['api', 'auth:sanctum', 'active'],
    ])
    ->withMiddleware(function (Middleware $middleware): void {
        // Our API has no web login page, so never redirect API requests
        $middleware->redirectGuestsTo(
            fn (Request $request) => $request->is('api/*') ? null : '/'
        );

        // Every API request first picks its language (English or Khmer) from Accept-Language
        $middleware->api(prepend: [SetLocale::class]);

        $middleware->alias([
            'permission' => EnsureUserHasPermission::class,
            'active' => EnsureAccountIsActive::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Always answer API requests with JSON, never with an HTML page
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson()
        );
    })->create();
