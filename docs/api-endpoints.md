# Scott Shop API: endpoint list

Generated from `php artisan route:list --path=api/v1` (Part 14, 2026-12-23). Base path: `/api/v1`.

- **Access**: `public` = no sign-in; `sanctum` = needs a Bearer token from `/auth/login` or `/auth/register`.
- **Permission**: admin routes also check one permission (see `routes/api.php` and `RolePermissionSeeder`).
- Regenerate this file after adding routes: `php artisan route:list --path=api/v1`.

## addresses

| Method | Path | Access | Permission | Controller action |
|---|---|---|---|---|
| GET | `/api/v1/addresses` | sanctum | - | AddressController@index |
| POST | `/api/v1/addresses` | sanctum | - | AddressController@store |
| PATCH | `/api/v1/addresses/{address}` | sanctum | - | AddressController@update |
| DELETE | `/api/v1/addresses/{address}` | sanctum | - | AddressController@destroy |
| PATCH | `/api/v1/addresses/{address}/default` | sanctum | - | AddressController@setDefault |

## auth

| Method | Path | Access | Permission | Controller action |
|---|---|---|---|---|
| POST | `/api/v1/auth/forgot-password` | public | - | AuthController@forgotPassword |
| POST | `/api/v1/auth/login` | public | - | AuthController@login |
| POST | `/api/v1/auth/logout` | sanctum | - | AuthController@logout |
| GET | `/api/v1/auth/me` | sanctum | - | AuthController@me |
| PATCH | `/api/v1/auth/me` | sanctum | - | AuthController@updateProfile |
| PATCH | `/api/v1/auth/password` | sanctum | - | AuthController@changePassword |
| POST | `/api/v1/auth/register` | public | - | AuthController@register |
| POST | `/api/v1/auth/reset-password` | public | - | AuthController@resetPassword |

## brands

| Method | Path | Access | Permission | Controller action |
|---|---|---|---|---|
| GET | `/api/v1/brands` | public | - | BrandController@index |

Returns `{"data": [{"name": "Nova", "count": 3}, ...]}` sorted by name (added in Part 18).
Only brands of products the shop shows (active product, active category and parent category);
empty brands are left out; out-of-stock products are counted.

## broadcasting

| Method | Path | Access | Permission | Controller action |
|---|---|---|---|---|
| GET, POST | `/api/v1/broadcasting/auth` | sanctum | - | BroadcastController@authenticate |

## cart

| Method | Path | Access | Permission | Controller action |
|---|---|---|---|---|
| GET | `/api/v1/cart` | sanctum | - | CartController@show |
| DELETE | `/api/v1/cart` | sanctum | - | CartController@clear |
| POST | `/api/v1/cart/items` | sanctum | - | CartController@store |
| PATCH | `/api/v1/cart/items/{item}` | sanctum | - | CartController@update |
| DELETE | `/api/v1/cart/items/{item}` | sanctum | - | CartController@destroy |
| POST | `/api/v1/cart/merge` | sanctum | - | CartController@merge |

## categories

| Method | Path | Access | Permission | Controller action |
|---|---|---|---|---|
| GET | `/api/v1/categories` | public | - | CategoryController@index |

## chat

| Method | Path | Access | Permission | Controller action |
|---|---|---|---|---|
| GET | `/api/v1/chat` | sanctum | - | ChatController@show |
| GET | `/api/v1/chat/messages` | sanctum | - | ChatController@messages |
| POST | `/api/v1/chat/messages` | sanctum | - | ChatController@send |
| POST | `/api/v1/chat/read` | sanctum | - | ChatController@read |

## checkout

| Method | Path | Access | Permission | Controller action |
|---|---|---|---|---|
| POST | `/api/v1/checkout` | sanctum | - | CheckoutController@store |

## compare

| Method | Path | Access | Permission | Controller action |
|---|---|---|---|---|
| GET | `/api/v1/compare` | sanctum | - | CompareController@index |
| DELETE | `/api/v1/compare` | sanctum | - | CompareController@clear |
| POST | `/api/v1/compare/merge` | sanctum | - | CompareController@merge |
| POST | `/api/v1/compare/{product}` | sanctum | - | CompareController@store |
| DELETE | `/api/v1/compare/{product}` | sanctum | - | CompareController@destroy |

## delivery

| Method | Path | Access | Permission | Controller action |
|---|---|---|---|---|
| GET | `/api/v1/delivery/quote` | sanctum | - | DeliveryController@quote |
| GET | `/api/v1/delivery/zones` | public | - | DeliveryController@zones |

## flash-sales

| Method | Path | Access | Permission | Controller action |
|---|---|---|---|---|
| GET | `/api/v1/flash-sales/active` | public | - | FlashSaleController@active |

## home

| Method | Path | Access | Permission | Controller action |
|---|---|---|---|---|
| GET | `/api/v1/home` | public | - | HomeController@index |

## loyalty

| Method | Path | Access | Permission | Controller action |
|---|---|---|---|---|
| GET | `/api/v1/loyalty` | sanctum | - | LoyaltyController@show |
| GET | `/api/v1/loyalty/transactions` | sanctum | - | LoyaltyController@transactions |

## notifications

| Method | Path | Access | Permission | Controller action |
|---|---|---|---|---|
| GET | `/api/v1/notifications` | sanctum | - | NotificationController@index |
| POST | `/api/v1/notifications/read-all` | sanctum | - | NotificationController@markAllRead |
| POST | `/api/v1/notifications/{id}/read` | sanctum | - | NotificationController@markRead |

## orders

| Method | Path | Access | Permission | Controller action |
|---|---|---|---|---|
| GET | `/api/v1/orders` | sanctum | - | OrderController@index |
| GET | `/api/v1/orders/{order}` | sanctum | - | OrderController@show |
| POST | `/api/v1/orders/{order}/cancel` | sanctum | - | OrderController@cancel |
| POST | `/api/v1/orders/{order}/payment/check` | sanctum | - | PaymentController@check |

## payments

| Method | Path | Access | Permission | Controller action |
|---|---|---|---|---|
| GET | `/api/v1/payments/methods` | public | - | PaymentController@methods |
| POST | `/api/v1/payments/payway/callback` | public | - | PaymentController@paywayCallback |
| POST | `/api/v1/payments/sandbox/confirm` | public | - | PaymentController@sandboxConfirm |
| POST | `/api/v1/payments/sandbox/{reference}/simulate` | sanctum | - | PaymentController@sandboxSimulate |

## ping

| Method | Path | Access | Permission | Controller action |
|---|---|---|---|---|
| GET | `/api/v1/ping` | public | - | Closure |

## products

| Method | Path | Access | Permission | Controller action |
|---|---|---|---|---|
| GET | `/api/v1/products` | public | - | ProductController@index |
| GET | `/api/v1/products/compare` | public | - | CompareController@products |
| GET | `/api/v1/products/lookup` | public | - | ProductController@lookup |
| GET | `/api/v1/products/{product}/my-review` | sanctum | - | ReviewController@mine |
| POST | `/api/v1/products/{product}/reviews` | sanctum | - | ReviewController@store |
| GET | `/api/v1/products/{slug}` | public | - | ProductController@show |
| GET | `/api/v1/products/{slug}/reviews` | public | - | ReviewController@index |

Query parameters of `GET /api/v1/products` (checked by `ProductIndexRequest`):

| Parameter | Example | Rule |
|---|---|---|
| `search` | `search=lamp` | text, at most 100; searches the English name, Khmer name and brand |
| `category` | `category=phones` | category slug; a parent category includes its children |
| `brand[]` | `brand[]=Nova&brand[]=Lite` | 1 to 20 brands, each at most 255, no repeats; exact name (letter case ignored). The old single `brand=Nova` still works (Part 18) |
| `in_stock` | `in_stock=1` | boolean (`1`, `0`, `true`, `false`); `1` = only products that can be bought now: stock above 0, or for a product with options at least one active option with stock (Part 18) |
| `min_price`, `max_price` | `min_price=5&max_price=50` | number, 0 or more; the price without a flash sale |
| `sort` | `sort=price_asc` | `newest` (default), `price_asc` or `price_desc` |
| `page`, `per_page` | `page=2&per_page=12` | 12 per page by default, at most 50 |

Wrong values get a 422 response with the error for each field.

## recently-viewed

| Method | Path | Access | Permission | Controller action |
|---|---|---|---|---|
| GET | `/api/v1/recently-viewed` | sanctum | - | RecentlyViewedController@index |
| DELETE | `/api/v1/recently-viewed` | sanctum | - | RecentlyViewedController@destroy |
| POST | `/api/v1/recently-viewed/merge` | sanctum | - | RecentlyViewedController@merge |
| POST | `/api/v1/recently-viewed/{product}` | sanctum | - | RecentlyViewedController@store |

## reviews

| Method | Path | Access | Permission | Controller action |
|---|---|---|---|---|
| PATCH | `/api/v1/reviews/{review}` | sanctum | - | ReviewController@update |
| DELETE | `/api/v1/reviews/{review}` | sanctum | - | ReviewController@destroy |

## wishlist

| Method | Path | Access | Permission | Controller action |
|---|---|---|---|---|
| GET | `/api/v1/wishlist` | sanctum | - | WishlistController@index |
| GET | `/api/v1/wishlist/ids` | sanctum | - | WishlistController@ids |
| POST | `/api/v1/wishlist/{product}` | sanctum | - | WishlistController@store |
| DELETE | `/api/v1/wishlist/{product}` | sanctum | - | WishlistController@destroy |

## Admin: attention-counts

| Method | Path | Access | Permission | Controller action |
|---|---|---|---|---|
| GET | `/api/v1/admin/attention-counts` | sanctum | staff only; each count checks its own permission | AttentionController@index |

## Admin: attributes

| Method | Path | Access | Permission | Controller action |
|---|---|---|---|---|
| GET | `/api/v1/admin/attributes` | sanctum | products.update | AttributeController@index |
| POST | `/api/v1/admin/attributes` | sanctum | products.update | AttributeController@store |
| PATCH | `/api/v1/admin/attributes/{attribute}` | sanctum | products.update | AttributeController@update |
| DELETE | `/api/v1/admin/attributes/{attribute}` | sanctum | products.update | AttributeController@destroy |
| POST | `/api/v1/admin/attributes/{attribute}/values` | sanctum | products.update | AttributeValueController@store |
| PATCH | `/api/v1/admin/attributes/{attribute}/values/{value}` | sanctum | products.update | AttributeValueController@update |
| DELETE | `/api/v1/admin/attributes/{attribute}/values/{value}` | sanctum | products.update | AttributeValueController@destroy |

## Admin: audit-logs

| Method | Path | Access | Permission | Controller action |
|---|---|---|---|---|
| GET | `/api/v1/admin/audit-logs` | sanctum | audit.view | AuditLogController@index |

## Admin: banners

| Method | Path | Access | Permission | Controller action |
|---|---|---|---|---|
| GET | `/api/v1/admin/banners` | sanctum | promotions.manage | BannerController@index |
| POST | `/api/v1/admin/banners` | sanctum | promotions.manage | BannerController@store |
| PUT | `/api/v1/admin/banners/order` | sanctum | promotions.manage | BannerController@reorder |
| PATCH | `/api/v1/admin/banners/{banner}` | sanctum | promotions.manage | BannerController@update |
| DELETE | `/api/v1/admin/banners/{banner}` | sanctum | promotions.manage | BannerController@destroy |
| POST | `/api/v1/admin/banners/{banner}/image` | sanctum | promotions.manage | BannerController@image |

## Admin: categories

| Method | Path | Access | Permission | Controller action |
|---|---|---|---|---|
| GET | `/api/v1/admin/categories` | sanctum | categories.view | CategoryController@index |
| POST | `/api/v1/admin/categories` | sanctum | categories.create | CategoryController@store |
| PATCH | `/api/v1/admin/categories/{category}` | sanctum | categories.update | CategoryController@update |
| DELETE | `/api/v1/admin/categories/{category}` | sanctum | categories.delete | CategoryController@destroy |

## Admin: chat

| Method | Path | Access | Permission | Controller action |
|---|---|---|---|---|
| GET | `/api/v1/admin/chat/agents` | sanctum | chat.view | ChatController@agents |
| GET | `/api/v1/admin/chat/conversations` | sanctum | chat.view | ChatController@index |
| GET | `/api/v1/admin/chat/conversations/{conversation}` | sanctum | chat.view | ChatController@show |
| PATCH | `/api/v1/admin/chat/conversations/{conversation}/assign` | sanctum | chat.reply | ChatController@assign |
| POST | `/api/v1/admin/chat/conversations/{conversation}/close` | sanctum | chat.reply | ChatController@close |
| GET | `/api/v1/admin/chat/conversations/{conversation}/messages` | sanctum | chat.view | ChatController@messages |
| POST | `/api/v1/admin/chat/conversations/{conversation}/messages` | sanctum | chat.reply | ChatController@reply |
| POST | `/api/v1/admin/chat/conversations/{conversation}/read` | sanctum | chat.view | ChatController@read |
| POST | `/api/v1/admin/chat/conversations/{conversation}/reopen` | sanctum | chat.reply | ChatController@reopen |

## Admin: coupons

| Method | Path | Access | Permission | Controller action |
|---|---|---|---|---|
| GET | `/api/v1/admin/coupons` | sanctum | promotions.manage | CouponController@index |
| POST | `/api/v1/admin/coupons` | sanctum | promotions.manage | CouponController@store |
| PATCH | `/api/v1/admin/coupons/{coupon}` | sanctum | promotions.manage | CouponController@update |
| DELETE | `/api/v1/admin/coupons/{coupon}` | sanctum | promotions.manage | CouponController@destroy |

## Admin: customers

| Method | Path | Access | Permission | Controller action |
|---|---|---|---|---|
| GET | `/api/v1/admin/customers` | sanctum | customers.view | CustomerController@index |
| GET | `/api/v1/admin/customers/{customer}` | sanctum | customers.view | CustomerController@show |
| GET | `/api/v1/admin/customers/{customer}/loyalty` | sanctum | customers.view | CustomerLoyaltyController@index |
| POST | `/api/v1/admin/customers/{customer}/loyalty/adjust` | sanctum | loyalty.adjust | CustomerLoyaltyController@adjust |
| PATCH | `/api/v1/admin/customers/{customer}/status` | sanctum | customers.update | CustomerController@updateStatus |

## Admin: dashboard

| Method | Path | Access | Permission | Controller action |
|---|---|---|---|---|
| GET | `/api/v1/admin/dashboard` | sanctum | reports.view | DashboardController@index |

## Admin: delivery-zones

| Method | Path | Access | Permission | Controller action |
|---|---|---|---|---|
| GET | `/api/v1/admin/delivery-zones` | sanctum | settings.manage | DeliveryZoneController@index |
| PATCH | `/api/v1/admin/delivery-zones/{zone}` | sanctum | settings.manage | DeliveryZoneController@update |

## Admin: flash-sales

| Method | Path | Access | Permission | Controller action |
|---|---|---|---|---|
| GET | `/api/v1/admin/flash-sales` | sanctum | promotions.manage | FlashSaleController@index |
| POST | `/api/v1/admin/flash-sales` | sanctum | promotions.manage | FlashSaleController@store |
| GET | `/api/v1/admin/flash-sales/{flashSale}` | sanctum | promotions.manage | FlashSaleController@show |
| PATCH | `/api/v1/admin/flash-sales/{flashSale}` | sanctum | promotions.manage | FlashSaleController@update |
| DELETE | `/api/v1/admin/flash-sales/{flashSale}` | sanctum | promotions.manage | FlashSaleController@destroy |

## Admin: orders

| Method | Path | Access | Permission | Controller action |
|---|---|---|---|---|
| GET | `/api/v1/admin/orders` | sanctum | orders.view | OrderController@index |
| GET | `/api/v1/admin/orders/{order}` | sanctum | orders.view | OrderController@show |
| POST | `/api/v1/admin/orders/{order}/payments/cod` | sanctum | payments.verify | OrderController@recordCodPayment |
| PATCH | `/api/v1/admin/orders/{order}/status` | sanctum | orders.update_status | OrderController@updateStatus |

## Admin: payments

| Method | Path | Access | Permission | Controller action |
|---|---|---|---|---|
| GET | `/api/v1/admin/payments` | sanctum | payments.view | PaymentController@index |
| GET | `/api/v1/admin/payments/{payment}` | sanctum | payments.view | PaymentController@show |
| POST | `/api/v1/admin/payments/{payment}/confirm` | sanctum | payments.confirm_manual | PaymentFlagController@confirm |
| POST | `/api/v1/admin/payments/{payment}/refund` | sanctum | payments.refund | PaymentRefundController@store |
| POST | `/api/v1/admin/payments/{payment}/refund/complete` | sanctum | payments.refund | PaymentRefundController@complete |
| POST | `/api/v1/admin/payments/{payment}/review` | sanctum | payments.verify | PaymentFlagController@review |

## Admin: products

| Method | Path | Access | Permission | Controller action |
|---|---|---|---|---|
| GET | `/api/v1/admin/products` | sanctum | products.view | ProductController@index |
| POST | `/api/v1/admin/products` | sanctum | products.create | ProductController@store |
| GET | `/api/v1/admin/products/{product}` | sanctum | products.view | ProductController@show |
| PATCH | `/api/v1/admin/products/{product}` | sanctum | products.update | ProductController@update |
| DELETE | `/api/v1/admin/products/{product}` | sanctum | products.delete | ProductController@destroy |
| POST | `/api/v1/admin/products/{product}/images` | sanctum | products.update | ProductImageController@store |
| DELETE | `/api/v1/admin/products/{product}/images/{image}` | sanctum | products.update | ProductImageController@destroy |
| PATCH | `/api/v1/admin/products/{product}/images/{image}/main` | sanctum | products.update | ProductImageController@setMain |
| GET | `/api/v1/admin/products/{product}/specs` | sanctum | products.update | ProductSpecController@index |
| PUT | `/api/v1/admin/products/{product}/specs` | sanctum | products.update | ProductSpecController@update |
| POST | `/api/v1/admin/products/{product}/stock-adjustments` | sanctum | inventory.adjust | StockMovementController@adjust |
| GET | `/api/v1/admin/products/{product}/variants` | sanctum | products.update | ProductVariantController@index |
| POST | `/api/v1/admin/products/{product}/variants` | sanctum | products.update | ProductVariantController@store |
| PATCH | `/api/v1/admin/products/{product}/variants/{variant}` | sanctum | products.update | ProductVariantController@update |
| DELETE | `/api/v1/admin/products/{product}/variants/{variant}` | sanctum | products.update | ProductVariantController@destroy |

## Admin: reports

| Method | Path | Access | Permission | Controller action |
|---|---|---|---|---|
| GET | `/api/v1/admin/reports/{type}` | sanctum | reports.view | ReportController@show |
| GET | `/api/v1/admin/reports/{type}/export` | sanctum | reports.export | ReportController@export |

## Admin: reviews

| Method | Path | Access | Permission | Controller action |
|---|---|---|---|---|
| GET | `/api/v1/admin/reviews` | sanctum | reviews.moderate | ReviewController@index |
| DELETE | `/api/v1/admin/reviews/{review}` | sanctum | reviews.moderate | ReviewController@destroy |
| PATCH | `/api/v1/admin/reviews/{review}/status` | sanctum | reviews.moderate | ReviewController@updateStatus |

## Admin: roles

| Method | Path | Access | Permission | Controller action |
|---|---|---|---|---|
| GET | `/api/v1/admin/roles` | sanctum | staff.manage | RoleController@index |

## Admin: staff

| Method | Path | Access | Permission | Controller action |
|---|---|---|---|---|
| GET | `/api/v1/admin/staff` | sanctum | staff.manage | StaffController@index |
| POST | `/api/v1/admin/staff` | sanctum | staff.manage | StaffController@store |
| GET | `/api/v1/admin/staff/{staff}` | sanctum | staff.manage | StaffController@show |
| PATCH | `/api/v1/admin/staff/{staff}` | sanctum | staff.manage | StaffController@update |
| POST | `/api/v1/admin/staff/{staff}/reset-password` | sanctum | staff.manage | StaffController@resetPassword |

## Admin: stock-movements

| Method | Path | Access | Permission | Controller action |
|---|---|---|---|---|
| GET | `/api/v1/admin/stock-movements` | sanctum | inventory.view | StockMovementController@index |

Total: 147 endpoints.
