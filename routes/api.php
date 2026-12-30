<?php

use App\Http\Controllers\Api\V1\AddressController;
use App\Http\Controllers\Api\V1\Admin\AttentionController;
use App\Http\Controllers\Api\V1\Admin\AttributeController;
use App\Http\Controllers\Api\V1\Admin\AttributeValueController;
use App\Http\Controllers\Api\V1\Admin\AuditLogController;
use App\Http\Controllers\Api\V1\Admin\BannerController as AdminBannerController;
use App\Http\Controllers\Api\V1\Admin\CategoryController as AdminCategoryController;
use App\Http\Controllers\Api\V1\Admin\ChatController as AdminChatController;
use App\Http\Controllers\Api\V1\Admin\CouponController as AdminCouponController;
use App\Http\Controllers\Api\V1\Admin\CustomerController;
use App\Http\Controllers\Api\V1\Admin\CustomerLoyaltyController;
use App\Http\Controllers\Api\V1\Admin\DashboardController;
use App\Http\Controllers\Api\V1\Admin\DeliveryZoneController as AdminDeliveryZoneController;
use App\Http\Controllers\Api\V1\Admin\FlashSaleController as AdminFlashSaleController;
use App\Http\Controllers\Api\V1\Admin\OrderController as AdminOrderController;
use App\Http\Controllers\Api\V1\Admin\PaymentController as AdminPaymentController;
use App\Http\Controllers\Api\V1\Admin\PaymentFlagController;
use App\Http\Controllers\Api\V1\Admin\PaymentRefundController;
use App\Http\Controllers\Api\V1\Admin\ProductController as AdminProductController;
use App\Http\Controllers\Api\V1\Admin\ProductImageController;
use App\Http\Controllers\Api\V1\Admin\ProductSpecController;
use App\Http\Controllers\Api\V1\Admin\ProductVariantController;
use App\Http\Controllers\Api\V1\Admin\ReportController;
use App\Http\Controllers\Api\V1\Admin\ReviewController as AdminReviewController;
use App\Http\Controllers\Api\V1\Admin\RoleController;
use App\Http\Controllers\Api\V1\Admin\StaffController;
use App\Http\Controllers\Api\V1\Admin\StockMovementController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\BrandController;
use App\Http\Controllers\Api\V1\CartController;
use App\Http\Controllers\Api\V1\CategoryController;
use App\Http\Controllers\Api\V1\ChatController;
use App\Http\Controllers\Api\V1\CheckoutController;
use App\Http\Controllers\Api\V1\CompareController;
use App\Http\Controllers\Api\V1\DeliveryController;
use App\Http\Controllers\Api\V1\FlashSaleController;
use App\Http\Controllers\Api\V1\HomeController;
use App\Http\Controllers\Api\V1\LoyaltyController;
use App\Http\Controllers\Api\V1\NotificationController;
use App\Http\Controllers\Api\V1\OrderController;
use App\Http\Controllers\Api\V1\PaymentController;
use App\Http\Controllers\Api\V1\ProductController;
use App\Http\Controllers\Api\V1\RecentlyViewedController;
use App\Http\Controllers\Api\V1\ReviewController;
use App\Http\Controllers\Api\V1\WishlistController;
use App\Services\ReportService;
use Illuminate\Support\Facades\Route;

// All our API routes will live under /api/v1/...
Route::prefix('v1')->group(function () {

    // Simple test route to confirm the API works
    Route::get('/ping', function () {
        return response()->json([
            'message' => 'Scott Shop API is running',
        ]);
    });

    // The simulated bank's signed confirmation: this route exists only in simulated mode
    if (config('payments.mode') === 'simulated') {
        Route::post('/payments/sandbox/confirm', [PaymentController::class, 'sandboxConfirm'])
            ->middleware('throttle:payment-callback');
    }
    // PayWay's callback (signature checked, then verified with Check transaction). 404 outside sandbox/production.
    Route::post('/payments/payway/callback', [PaymentController::class, 'paywayCallback'])
        ->middleware('throttle:payment-callback');
    Route::get('/delivery/zones', [DeliveryController::class, 'zones']);
    Route::get('/payments/methods', [PaymentController::class, 'methods']);

    // Authentication routes
    Route::post('/auth/register', [AuthController::class, 'register'])->middleware('throttle:register');

    // Rate limits are defined by name in AppServiceProvider (login: 5 per minute per IP)
    Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:login');

    // Forgot / reset password (customers only; staff passwords are reset by an admin)
    Route::post('/auth/forgot-password', [AuthController::class, 'forgotPassword'])->middleware('throttle:password-forgot');
    Route::post('/auth/reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:password-reset');

    // Routes that need a logged-in user (a valid Sanctum token)
    Route::middleware('auth:sanctum', 'active')->group(function () {
        Route::get('/auth/me', [AuthController::class, 'me']);
        Route::patch('/auth/me', [AuthController::class, 'updateProfile'])->middleware('throttle:password-change');
        Route::patch('/auth/password', [AuthController::class, 'changePassword'])->middleware('throttle:password-change');
        Route::post('/auth/logout', [AuthController::class, 'logout']);
        Route::get('/cart', [CartController::class, 'show']);
        Route::post('/cart/items', [CartController::class, 'store']);
        Route::patch('/cart/items/{item}', [CartController::class, 'update'])->whereNumber('item');
        Route::delete('/cart/items/{item}', [CartController::class, 'destroy'])->whereNumber('item');
        Route::delete('/cart', [CartController::class, 'clear']);
        Route::post('/cart/merge', [CartController::class, 'merge']);
        Route::post('/checkout', [CheckoutController::class, 'store'])->middleware('throttle:checkout');
        if (config('payments.mode') === 'simulated') {
            Route::post('/payments/sandbox/{reference}/simulate', [PaymentController::class, 'sandboxSimulate'])
                ->where('reference', '[A-Za-z0-9\-]+')
                ->middleware('throttle:payment-simulate');
        }
        Route::get('/orders', [OrderController::class, 'index']);
        Route::get('/orders/{order}', [OrderController::class, 'show'])->whereNumber('order');
        Route::post('/orders/{order}/payment/check', [PaymentController::class, 'check'])
            ->whereNumber('order')
            ->middleware('throttle:payment-check');
        Route::post('/orders/{order}/cancel', [OrderController::class, 'cancel'])
            ->whereNumber('order')
            ->middleware('throttle:order-cancel');
        // The customer asks to send a delivered order back (staff decide)
        Route::post('/orders/{order}/return-request', [OrderController::class, 'requestReturn'])
            ->whereNumber('order')
            ->middleware('throttle:return-request');
        Route::get('/delivery/quote', [DeliveryController::class, 'quote'])->middleware('throttle:delivery-quote');
        Route::get('/addresses', [AddressController::class, 'index']);
        Route::post('/addresses', [AddressController::class, 'store']);
        Route::patch('/addresses/{address}', [AddressController::class, 'update'])->whereNumber('address');
        Route::patch('/addresses/{address}/default', [AddressController::class, 'setDefault'])->whereNumber('address');
        Route::delete('/addresses/{address}', [AddressController::class, 'destroy'])->whereNumber('address');
        // Wishlist (signed-in customers only)
        Route::get('/wishlist', [WishlistController::class, 'index']);
        Route::get('/wishlist/ids', [WishlistController::class, 'ids']);
        Route::post('/wishlist/{product}', [WishlistController::class, 'store']);
        Route::delete('/wishlist/{product}', [WishlistController::class, 'destroy']);
        // Recently viewed products (each user only ever sees their own list)
        Route::get('/recently-viewed', [RecentlyViewedController::class, 'index']);
        Route::post('/recently-viewed/merge', [RecentlyViewedController::class, 'merge'])->middleware('throttle:recently-viewed-merge');
        Route::post('/recently-viewed/{product}', [RecentlyViewedController::class, 'store'])
            ->whereNumber('product')
            ->middleware('throttle:recently-viewed');
        Route::delete('/recently-viewed', [RecentlyViewedController::class, 'destroy']);
        // The compare list (each user only ever sees and changes their own; at most 4)
        Route::get('/compare', [CompareController::class, 'index']);
        Route::post('/compare/merge', [CompareController::class, 'merge'])->middleware('throttle:compare-merge');
        Route::post('/compare/{product}', [CompareController::class, 'store'])->whereNumber('product')->middleware('throttle:compare');
        Route::delete('/compare/{product}', [CompareController::class, 'destroy'])->whereNumber('product');
        Route::delete('/compare', [CompareController::class, 'clear']);
        // Reviews (only customers with a delivered order can write one)
        Route::get('/products/{product}/my-review', [ReviewController::class, 'mine'])->whereNumber('product');
        Route::post('/products/{product}/reviews', [ReviewController::class, 'store'])
            ->whereNumber('product')
            ->middleware('throttle:review-create');
        Route::patch('/reviews/{review}', [ReviewController::class, 'update'])
            ->whereNumber('review')
            ->middleware('throttle:review-update');
        Route::delete('/reviews/{review}', [ReviewController::class, 'destroy'])->whereNumber('review');
        // Loyalty points: the customer's own balance and history
        Route::get('/loyalty', [LoyaltyController::class, 'show']);
        Route::get('/loyalty/transactions', [LoyaltyController::class, 'transactions']);
        // In-app notifications (customers AND staff): each user only reads their own
        Route::get('/notifications', [NotificationController::class, 'index']);
        Route::post('/notifications/read-all', [NotificationController::class, 'markAllRead']);
        Route::post('/notifications/{id}/read', [NotificationController::class, 'markRead'])->whereUuid('id');
        // Chat with the store (customers only). Always "my" conversation: no id in these routes.
        Route::get('/chat', [ChatController::class, 'show']);
        Route::get('/chat/messages', [ChatController::class, 'messages']);
        Route::post('/chat/messages', [ChatController::class, 'send'])->middleware('throttle:chat-send');
        Route::post('/chat/read', [ChatController::class, 'read']);
    });

    // Public catalog routes
    Route::get('/categories', [CategoryController::class, 'index']);

    // Public product listing route
    Route::get('/products', [ProductController::class, 'index'])->middleware('throttle:product-search');
    // The brands of the products the shop shows, with counts (for the brand filter)
    Route::get('/brands', [BrandController::class, 'index']);
    // Everything the home page shows (featured, new arrivals, best sellers, categories)
    Route::get('/home', [HomeController::class, 'index']);
    // A few products by id, e.g. a guest's recently viewed list (before {slug}, or "lookup" would be read as a slug)
    Route::get('/products/lookup', [ProductController::class, 'lookup'])->middleware('throttle:product-lookup');
    // Compare up to 4 products side by side (public; before /products/{slug})
    Route::get('/products/compare', [CompareController::class, 'products'])->middleware('throttle:product-compare');

    Route::get('/products/{slug}', [ProductController::class, 'show']);
    // The approved reviews of a product (public)
    Route::get('/products/{slug}/reviews', [ReviewController::class, 'index']);

    // The flash sales running right now, with their products and end time (public)
    Route::get('/flash-sales/active', [FlashSaleController::class, 'active']);

    // TEMPORARY TEST: remove after checking the three results
    // Route::get('/admin/test', function () {
    //     return response()->json(['message' => 'You have the products.create permission']);
    // })->middleware(['auth:sanctum', 'permission:products.create']);

    // Admin routes: login required, then a specific permission per route
    Route::prefix('admin')->middleware(['auth:sanctum', 'active'])->group(function () {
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
        // Product specifications (shown on the compare page)
        Route::get('/products/{product}/specs', [ProductSpecController::class, 'index'])
            ->middleware('permission:products.update')->whereNumber('product');
        Route::put('/products/{product}/specs', [ProductSpecController::class, 'update'])
            ->middleware('permission:products.update')->whereNumber('product');
        // Product variants. scopeBindings() = a variant is only found under its own product.
        Route::middleware('permission:products.update')->scopeBindings()->group(function () {
            Route::get('/products/{product}/variants', [ProductVariantController::class, 'index'])
                ->whereNumber('product');
            Route::post('/products/{product}/variants', [ProductVariantController::class, 'store'])
                ->whereNumber('product');
            Route::patch('/products/{product}/variants/{variant}', [ProductVariantController::class, 'update'])
                ->whereNumber(['product', 'variant']);
            Route::delete('/products/{product}/variants/{variant}', [ProductVariantController::class, 'destroy'])
                ->whereNumber(['product', 'variant']);

            // The attribute library (Size, Color, Storage...) and its values
            Route::get('/attributes', [AttributeController::class, 'index']);
            Route::post('/attributes', [AttributeController::class, 'store']);
            Route::patch('/attributes/{attribute}', [AttributeController::class, 'update'])
                ->whereNumber('attribute');
            Route::delete('/attributes/{attribute}', [AttributeController::class, 'destroy'])
                ->whereNumber('attribute');
            Route::post('/attributes/{attribute}/values', [AttributeValueController::class, 'store'])
                ->whereNumber('attribute');
            Route::patch('/attributes/{attribute}/values/{value}', [AttributeValueController::class, 'update'])
                ->whereNumber(['attribute', 'value']);
            Route::delete('/attributes/{attribute}/values/{value}', [AttributeValueController::class, 'destroy'])
                ->whereNumber(['attribute', 'value']);
        });
        Route::get('/delivery-zones', [AdminDeliveryZoneController::class, 'index'])
            ->middleware('permission:settings.manage');
        Route::patch('/delivery-zones/{zone}', [AdminDeliveryZoneController::class, 'update'])
            ->middleware('permission:settings.manage')
            ->whereNumber('zone');
        Route::get('/orders', [AdminOrderController::class, 'index'])
            ->middleware('permission:orders.view');
        Route::get('/orders/{order}', [AdminOrderController::class, 'show'])
            ->middleware('permission:orders.view')
            ->whereNumber('order');
        Route::patch('/orders/{order}/status', [AdminOrderController::class, 'updateStatus'])
            ->middleware('permission:orders.update_status')
            ->whereNumber('order');
        // Approve or refuse a customer's return request (the refund itself needs payments.refund)
        Route::patch('/orders/{order}/return-request', [AdminOrderController::class, 'answerReturn'])
            ->middleware('permission:orders.update_status')
            ->whereNumber('order');
        Route::post('/orders/{order}/payments/cod', [AdminOrderController::class, 'recordCodPayment'])
            ->middleware('permission:payments.verify')
            ->whereNumber('order');
        // Every payment, with its refund and (on the detail) the diary of the provider conversation
        Route::get('/payments', [AdminPaymentController::class, 'index'])
            ->middleware('permission:payments.view');
        Route::get('/payments/{payment}', [AdminPaymentController::class, 'show'])
            ->middleware('permission:payments.view')
            ->whereNumber('payment');

        // Flagged payments (paid at the provider but not accepted): staff decide.
        // Refunding one uses the refund route below.
        Route::post('/payments/{payment}/review', [PaymentFlagController::class, 'review'])
            ->middleware('permission:payments.verify')
            ->whereNumber('payment');
        Route::post('/payments/{payment}/confirm', [PaymentFlagController::class, 'confirm'])
            ->middleware('permission:payments.confirm_manual')
            ->whereNumber('payment');
        // Refunds (always the full payment). A PayWay refund is sent by hand, then marked as done.
        Route::post('/payments/{payment}/refund', [PaymentRefundController::class, 'store'])
            ->middleware('permission:payments.refund')
            ->whereNumber('payment');
        Route::post('/payments/{payment}/refund/complete', [PaymentRefundController::class, 'complete'])
            ->middleware('permission:payments.refund')
            ->whereNumber('payment');
        // The menu badges. No single permission here: the answer holds only the counts this person
        // has the permission for (AdminAttentionService), and customers are refused (403).
        Route::get('/attention-counts', [AttentionController::class, 'index']);
        Route::get('/dashboard', [DashboardController::class, 'index'])
            ->middleware('permission:reports.view');
        // Reports: on screen with reports.view; the CSV file needs reports.export (and is audited)
        Route::get('/reports/{type}', [ReportController::class, 'show'])
            ->middleware('permission:reports.view')
            ->whereIn('type', ReportService::TYPES);
        Route::get('/reports/{type}/export', [ReportController::class, 'export'])
            ->middleware(['permission:reports.export', 'throttle:report-export'])
            ->whereIn('type', ReportService::TYPES);
        Route::get('/categories', [AdminCategoryController::class, 'index'])
            ->middleware('permission:categories.view');
        Route::post('/categories', [AdminCategoryController::class, 'store'])
            ->middleware('permission:categories.create');
        Route::patch('/categories/{category}', [AdminCategoryController::class, 'update'])
            ->middleware('permission:categories.update')
            ->whereNumber('category');
        Route::delete('/categories/{category}', [AdminCategoryController::class, 'destroy'])
            ->middleware('permission:categories.delete')
            ->whereNumber('category');
        Route::get('/customers', [CustomerController::class, 'index'])
            ->middleware('permission:customers.view');
        Route::get('/customers/{customer}', [CustomerController::class, 'show'])
            ->middleware('permission:customers.view')
            ->whereNumber('customer');
        Route::patch('/customers/{customer}/status', [CustomerController::class, 'updateStatus'])
            ->middleware('permission:customers.update')
            ->whereNumber('customer');
        // A customer's loyalty points: anyone who can see customers can read them,
        // but only loyalty.adjust may change them (store manager, super admin)
        Route::get('/customers/{customer}/loyalty', [CustomerLoyaltyController::class, 'index'])
            ->middleware('permission:customers.view')
            ->whereNumber('customer');
        Route::post('/customers/{customer}/loyalty/adjust', [CustomerLoyaltyController::class, 'adjust'])
            ->middleware(['permission:loyalty.adjust', 'throttle:loyalty-adjust'])
            ->whereNumber('customer');
        Route::get('/staff', [StaffController::class, 'index'])
            ->middleware('permission:staff.manage');
        Route::post('/staff', [StaffController::class, 'store'])
            ->middleware('permission:staff.manage');
        Route::get('/staff/{staff}', [StaffController::class, 'show'])
            ->middleware('permission:staff.manage')
            ->whereNumber('staff');
        Route::patch('/staff/{staff}', [StaffController::class, 'update'])
            ->middleware('permission:staff.manage')
            ->whereNumber('staff');
        Route::post('/staff/{staff}/reset-password', [StaffController::class, 'resetPassword'])
            ->middleware(['permission:staff.manage', 'throttle:staff-password'])
            ->whereNumber('staff');

        Route::get('/roles', [RoleController::class, 'index'])
            ->middleware('permission:staff.manage');

        // Stock history, and changing stock by hand with a reason
        Route::get('/stock-movements', [StockMovementController::class, 'index'])
            ->middleware('permission:inventory.view');
        Route::post('/products/{product}/stock-adjustments', [StockMovementController::class, 'adjust'])
            ->middleware('permission:inventory.adjust')
            ->whereNumber('product');
        Route::get('/audit-logs', [AuditLogController::class, 'index'])
            ->middleware('permission:audit.view');
        Route::get('/reviews', [AdminReviewController::class, 'index'])
            ->middleware('permission:reviews.moderate');
        Route::patch('/reviews/{review}/status', [AdminReviewController::class, 'updateStatus'])
            ->middleware('permission:reviews.moderate')
            ->whereNumber('review');
        Route::delete('/reviews/{review}', [AdminReviewController::class, 'destroy'])
            ->middleware('permission:reviews.moderate')
            ->whereNumber('review');
        // Coupons (the Store Manager and the Super Admin)
        Route::get('/coupons', [AdminCouponController::class, 'index'])
            ->middleware('permission:promotions.manage');
        Route::post('/coupons', [AdminCouponController::class, 'store'])
            ->middleware('permission:promotions.manage');
        Route::patch('/coupons/{coupon}', [AdminCouponController::class, 'update'])
            ->middleware('permission:promotions.manage')
            ->whereNumber('coupon');
        Route::delete('/coupons/{coupon}', [AdminCouponController::class, 'destroy'])
            ->middleware('permission:promotions.manage')
            ->whereNumber('coupon');

        // Home page banners (the Store Manager and the Super Admin)
        Route::middleware('permission:promotions.manage')->group(function () {
            Route::get('/banners', [AdminBannerController::class, 'index']);
            Route::post('/banners', [AdminBannerController::class, 'store']);
            Route::put('/banners/order', [AdminBannerController::class, 'reorder']);
            Route::patch('/banners/{banner}', [AdminBannerController::class, 'update'])
                ->whereNumber('banner');
            Route::post('/banners/{banner}/image', [AdminBannerController::class, 'image'])
                ->whereNumber('banner');
            Route::delete('/banners/{banner}', [AdminBannerController::class, 'destroy'])
                ->whereNumber('banner');
        });

        // Flash sales (the Store Manager and the Super Admin)
        Route::middleware('permission:promotions.manage')->group(function () {
            Route::get('/flash-sales', [AdminFlashSaleController::class, 'index']);
            Route::post('/flash-sales', [AdminFlashSaleController::class, 'store']);
            Route::get('/flash-sales/{flashSale}', [AdminFlashSaleController::class, 'show'])
                ->whereNumber('flashSale');
            Route::patch('/flash-sales/{flashSale}', [AdminFlashSaleController::class, 'update'])
                ->whereNumber('flashSale');
            Route::delete('/flash-sales/{flashSale}', [AdminFlashSaleController::class, 'destroy'])
                ->whereNumber('flashSale');
        });

        // Support chat. chat.view = read the chats; chat.reply = answer, assign, close and reopen.
        Route::get('/chat/agents', [AdminChatController::class, 'agents'])->middleware('permission:chat.view');
        Route::prefix('chat/conversations')->group(function () {
            Route::middleware('permission:chat.view')->group(function () {
                Route::get('/', [AdminChatController::class, 'index']);
                Route::get('/{conversation}', [AdminChatController::class, 'show'])->whereNumber('conversation');
                Route::get('/{conversation}/messages', [AdminChatController::class, 'messages'])->whereNumber('conversation');
                Route::post('/{conversation}/read', [AdminChatController::class, 'read'])->whereNumber('conversation');
            });
            Route::middleware('permission:chat.reply')->group(function () {
                Route::post('/{conversation}/messages', [AdminChatController::class, 'reply'])
                    ->whereNumber('conversation')
                    ->middleware('throttle:chat-send');
                Route::patch('/{conversation}/assign', [AdminChatController::class, 'assign'])->whereNumber('conversation');
                Route::post('/{conversation}/close', [AdminChatController::class, 'close'])->whereNumber('conversation');
                Route::post('/{conversation}/reopen', [AdminChatController::class, 'reopen'])->whereNumber('conversation');
            });
        });
    });
});
