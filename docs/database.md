# Scott Shop API: database summary

Built from the Eloquent relationships in `app/Models` (Part 14, 2026-12-23).
"A → B (many)" means one A has many B; the foreign key sits on B.
Money columns are DECIMAL; the services calculate in whole cents. All times are UTC.

## People and access

| Table | Belongs to | Has | Notes |
|---|---|---|---|
| `users` | - | roles (many-to-many via `role_user`), addresses, cart (one), loyalty account (one), orders | customers and staff in one table |
| `roles` | - | users, permissions (many-to-many via `permission_role`) | super_admin, store_manager, product_manager, order_staff, customer_support, customer |
| `permissions` | - | roles | e.g. `orders.view`, `payments.refund`; each admin route checks one |
| `addresses` | user | - | delivery addresses, one marked default |
| `personal_access_tokens` | user (morph) | - | Sanctum sign-in tokens |
| `audit_logs` | user (who acted) | - | one row per admin change; `subject_type` + `subject_id` point at the changed row |

## Catalogue

| Table | Belongs to | Has | Notes |
|---|---|---|---|
| `categories` | parent category (optional) | children, products | two levels: a child's parent must be top level |
| `products` | category | images, specs, variants, live flash-sale item (one) | |
| `product_images` | product | - | |
| `product_specs` | product | - | label / value rows |
| `attributes` | - | values (`attribute_values`) | "product options", e.g. Size, Colour |
| `attribute_values` | attribute | variants (many-to-many via `product_variant_values`) | e.g. L, Black |
| `product_variants` | product | values | own SKU, stock, optional price |
| `reviews` | user, product | - | approved by staff before they show |
| `flash_sales` | - | items (`flash_sale_products`), order items | time-limited prices |
| `flash_sale_products` | flash sale, product | - | |
| `promotional_banners` | creator (user) | - | home page banners, optional schedule |

## Shopping

| Table | Belongs to | Has | Notes |
|---|---|---|---|
| `carts` | user | items | |
| `cart_items` | cart, product, variant (optional) | - | |
| `wishlists` | user | items (`wishlist_items`) | |
| `wishlist_items` | wishlist, product | - | |
| `product_comparisons` | user, product | - | up to 4 per user |
| `recently_viewed_products` | user, product | - | |
| `coupons` | - | usages | percent or fixed, minimum subtotal, per-customer limit |
| `coupon_usages` | coupon, order, user | - | `released_at` set when the order is cancelled |
| `delivery_zones` | - | provinces (`delivery_zone_provinces`) | fee by province, free above a set subtotal |

## Orders and money

| Table | Belongs to | Has | Notes |
|---|---|---|---|
| `orders` | user | items, status histories, payments, refunds, loyalty transactions | copies the address and totals at checkout |
| `order_items` | order, product, variant, flash sale (optional) | - | copies name, SKU, options and price |
| `order_status_histories` | order, changed by (user, optional) | - | every status step |
| `payments` | order, confirmed by (user), reviewed by (user) | refund (one), events | flag columns: `flag_reason`, `flagged_at`, `review_action`... |
| `payment_events` | payment | - | every check, callback and refusal |
| `refunds` | payment, order, created by, completed by | - | |
| `stock_movements` | product, variant, order (optional), user (optional) | - | every stock change with before / after |
| `loyalty_accounts` | user | transactions | current balance |
| `loyalty_transactions` | account, order (optional), created by (optional) | - | earned, redeemed, adjusted... |

## Support and notifications

| Table | Belongs to | Has | Notes |
|---|---|---|---|
| `conversations` | customer (user), assignee (staff, optional) | messages | support chat, open or closed |
| `messages` | conversation, sender (user) | - | |
| `notifications` | notifiable (user, morph) | - | Laravel database notifications for customers and staff |

## Link tables

`role_user` (users ↔ roles), `permission_role` (roles ↔ permissions), `product_variant_values` (variants ↔ option values),
`delivery_zone_provinces` (one row per province, belongs to a delivery zone).

## Framework tables

`cache`, `cache_locks`, `jobs`, `job_batches`, `failed_jobs`, `sessions`, `password_reset_tokens`, `migrations`.

## How an order flows through the tables

1. Checkout reads `carts` / `cart_items`, checks `coupons` and `delivery_zones`, and writes `orders`,
   `order_items`, `coupon_usages`, a `stock_movements` row per item (stock goes down) and the first
   `order_status_histories` row. The cart is emptied.
2. Checkout also adds the `payments` row. For an online payment, checks and callbacks add `payment_events`;
   for Cash on Delivery the row becomes paid when staff record the cash.
3. Each status change adds an `order_status_histories` row and an `audit_logs` row, and notifies the customer.
4. On delivery, `loyalty_transactions` (earned) is added and `loyalty_accounts.balance` goes up.
5. A cancel puts stock back (`stock_movements`) and releases the coupon; a refund adds `refunds` (for a shipped
   or delivered order, staff choose whether the stock goes back).
