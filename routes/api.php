<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\CategoryController;
use App\Http\Controllers\Api\V1\ProductController;
use App\Http\Controllers\Api\V1\Admin\ProductController as AdminProductController;
use App\Http\Controllers\Api\V1\Admin\ProductImageController;
use App\Http\Controllers\Api\V1\CartController;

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
        Route::get('/cart', [CartController::class, 'show']);
        Route::post('/cart/items', [CartController::class, 'store']);
        Route::patch('/cart/items/{item}', [CartController::class, 'update'])->whereNumber('item');
        Route::delete('/cart/items/{item}', [CartController::class, 'destroy'])->whereNumber('item');
        Route::delete('/cart', [CartController::class, 'clear']);
        Route::post('/cart/merge', [CartController::class, 'merge']);
    });

    // Public catalog routes
    Route::get('/categories', [CategoryController::class, 'index']);

    // Public product listing route
    Route::get('/products', [ProductController::class, 'index']);

    Route::get('/products/{slug}', [ProductController::class, 'show']);

    // TEMPORARY TEST: remove after checking the three results
    // Route::get('/admin/test', function () {
    //     return response()->json(['message' => 'You have the products.create permission']);
    // })->middleware(['auth:sanctum', 'permission:products.create']);

    // Admin routes: login required, then a specific permission per route
    Route::prefix('admin')->middleware('auth:sanctum')->group(function () {
        Route::get('/products', [AdminProductController::class, 'index'])
            ->middleware('permission:products.view');
        Route::get('/products/{product}', [AdminProductController::class, 'show'])
            ->middleware('permission:products.view');
        Route::post('/products', [AdminProductController::class, 'store'])
            ->middleware('permission:products.create');
        Route::patch('/products/{product}', [AdminProductController::class, 'update'])
            ->middleware('permission:products.update');
        Route::delete('/products/{product}', [AdminProductController::class, 'destroy'])
            ->middleware('permission:products.delete');
        Route::post('/products/{product}/images', [ProductImageController::class, 'store'])
            ->middleware('permission:products.update');
        Route::patch('/products/{product}/images/{image}/main', [ProductImageController::class, 'setMain'])
            ->middleware('permission:products.update');
        Route::delete('/products/{product}/images/{image}', [ProductImageController::class, 'destroy'])
            ->middleware('permission:products.update');
    });
});
