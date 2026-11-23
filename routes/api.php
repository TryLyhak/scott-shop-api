<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\CategoryController;
use App\Http\Controllers\Api\V1\ProductController;

// All our API routes will live under /api/v1/...
Route::prefix('v1')->group(function () {

    // Simple test route to confirm the API works
    Route::get('/ping', function () {
        return response()->json([
            'message' => 'Scott Shop API is running',
        ]);
    });

    // Authentication routes
    Route::post('/auth/register', [AuthController::class, 'register']);

    // Limit to 5 login attempts per minute to slow down password guessing
    Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:5,1');

    // Routes that need a logged-in user (a valid Sanctum token)
    Route::middleware('auth:sanctum')->group(function () {
        Route::get('/auth/me', [AuthController::class, 'me']);
        Route::post('/auth/logout', [AuthController::class, 'logout']);
    });

    // Public catalog routes
    Route::get('/categories', [CategoryController::class, 'index']);

    // Public product listing route
    Route::get('/products', [ProductController::class, 'index']);

    Route::get('/products/{slug}', [ProductController::class, 'show']);
});
