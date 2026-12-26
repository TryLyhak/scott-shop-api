# Scott Shop 2.0: API (Laravel)

The back end of Scott Shop, an online store for Cambodia (English and Khmer).
It serves the Angular web app in the sibling repository `ng_web` through a JSON API under `/api/v1`.

The API is the only place that decides prices, discounts, delivery fees, points and payment status.

More documents in this repository:

- `docs/api-endpoints.md`: every endpoint, who may call it and which permission it needs.
- `docs/database.md`: the tables and how they connect.
- `DEPLOYMENT.md`: running the API on a real server.

## Stack

| Part | What we use |
|---|---|
| Framework | Laravel 13, PHP 8.3 |
| Database | MySQL (development DB `scott_shop`, test DB `scott_shop_test`) |
| Sign-in | Laravel Sanctum (Bearer tokens) |
| Live updates | Laravel Reverb (chat, notifications) |
| Payments | Simulated bank, or ABA PayWay (sandbox / production) |
| Tests | PHPUnit feature tests (`tests/Feature`) |

## Setup on Windows

You need **PHP 8.3** (with the `pdo_mysql`, `mbstring`, `openssl` and `fileinfo` extensions),
**Composer**, **MySQL 8** and **Node.js** (only for `npm run build` of the Laravel assets).

```powershell
git clone <this repository> scott-shop-api
cd scott-shop-api
composer install
copy .env.example .env
php artisan key:generate
```

Create two empty MySQL databases: one for development (the name in `DB_DATABASE`) and `scott_shop_test` for the tests.
Then fill in `.env` (names only below; never commit `.env`):

| Group | Settings |
|---|---|
| App | `APP_NAME`, `APP_ENV`, `APP_KEY`, `APP_DEBUG`, `APP_URL`, `APP_LOCALE`, `FRONTEND_URL`, `CORS_ALLOWED_ORIGINS` |
| Database | `DB_CONNECTION`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` |
| Sign-in | `SANCTUM_EXPIRATION` |
| First admin | `SHOP_ADMIN_NAME`, `SHOP_ADMIN_EMAIL`, `SHOP_ADMIN_PASSWORD` (used once by the seeder) |
| Payments | `PAYMENT_MODE`, `PAYMENT_WINDOW_MINUTES`, `PAYMENT_SANDBOX_SECRET`, `PAYWAY_MERCHANT_ID`, `PAYWAY_API_KEY`, `PAYWAY_CALLBACK_KEY`, `PAYWAY_CALLBACK_URL`, `PAYWAY_SANDBOX_URL`, `PAYWAY_PRODUCTION_URL` |
| Loyalty | `LOYALTY_ENABLED`, `LOYALTY_EARN_RATE`, `LOYALTY_POINT_VALUE`, `LOYALTY_MIN_REDEEM`, `LOYALTY_MAX_REDEEM_PERCENT`, `LOYALTY_EXPIRY_MONTHS` |
| Live updates | `BROADCAST_CONNECTION`, `REVERB_APP_ID`, `REVERB_APP_KEY`, `REVERB_APP_SECRET`, `REVERB_HOST`, `REVERB_PORT`, `REVERB_SCHEME`, `REVERB_SERVER_HOST`, `REVERB_SERVER_PORT`, `REVERB_ALLOWED_ORIGINS` |
| Mail | `MAIL_MAILER`, `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME` |
| Other | `SESSION_*`, `CACHE_STORE`, `QUEUE_CONNECTION`, `FILESYSTEM_DISK`, `LOG_*` |

Create the tables and the starting data (roles, permissions, the first admin, categories, product options,
sample products, delivery zones), and link the public image folder:

```powershell
php artisan migrate
php artisan db:seed       # only on a NEW, empty database
php artisan db:seed --class=CouponSeeder   # optional: sample coupons (WELCOME10...)
php artisan storage:link
```

## Run it

```powershell
php artisan serve                 # the API on http://127.0.0.1:8000
php artisan reverb:start          # live chat and notifications (optional in development)
php artisan schedule:work         # cancels unpaid online orders after the payment window, prunes old data
```

Then start the web app (`ng_web`, `npx ng serve`, http://localhost:4500).

## Tests

```powershell
php artisan test
```

The tests use the separate database `scott_shop_test`. `tests/TestCase.php` refuses to run on any other
database, so the tests can never wipe the development data. Helpers in `TestCase`: `makeCustomer`, `makeStaff`,
`makeProduct`, `makeAddress`, `putInCart`, `placeOrder`.

Code style: `vendor/bin/pint` (run it only on the files you changed).

## Folder structure

```
app/
  Http/Controllers/Api/V1/   thin controllers (shop and Admin/)
  Http/Requests/             validation (Form Requests)
  Http/Resources/            JSON output (API Resources)
  Services/                  the business rules: CartService, CheckoutService, CouponService, DeliveryService,
                             LoyaltyService, OrderService, PaymentVerificationService, RefundService, StockService...
  Payments/                  payment drivers (simulated bank, PayWay)
  Models/ Events/ Notifications/ Console/
database/migrations, database/seeders
routes/api.php               all routes; admin routes use auth:sanctum + permission:xxx
routes/console.php           scheduled jobs
tests/Feature                feature tests
docs/                        endpoint list and database summary
```

## Features

- Catalogue: categories (two levels), products with images, specs and variants (size, colour...), flash sales,
  home banners, reviews (moderated), recently viewed, compare, wishlist.
- Cart and checkout: server-side prices, coupons (percent or fixed, minimum subtotal, per-customer limit),
  delivery fee by province zone (free over a set amount), loyalty points (earn on delivery, redeem at checkout).
- Orders: status steps (pending, confirmed, processing, ready to ship, shipped, delivered; cancelled, returned),
  stock taken at checkout and put back on cancel (on a refund of a shipped order, staff choose), full status history.
- Payments: Cash on Delivery and online payments (KHQR, ABA; ACLEDA only simulated) with a payment window,
  automatic checks, flagged payments for staff to decide, and refunds.
- Staff: roles and permissions, audit trail of every admin change, reports with CSV export, support chat,
  notifications for customers and staff.
- English and Khmer messages (`lang/`).

## Roles and test accounts

Roles: `super_admin`, `store_manager`, `product_manager`, `order_staff`, `customer_support`, `customer`.
Each admin route checks one permission (see `RolePermissionSeeder` and `docs/api-endpoints.md`).

Test accounts in the development database (names only; passwords are not in git):
QA Store Manager, QA Product Manager, QA Order Staff, QA Customer Support, QA Tester One, QA Tester Two,
Test Customer, Order Staff, Product Manager, Support Agent. The super admin comes from `SHOP_ADMIN_*`.

## Payment modes (`PAYMENT_MODE`)

| Mode | What happens | Money |
|---|---|---|
| `simulated` | A pretend bank: demo QR codes and a "pay" button. Refused when `APP_ENV=production`. | none |
| `sandbox` | The real PayWay test system with real QR codes. Needs the PayWay sandbox keys. | none |
| `production` | Live PayWay with the live keys. | real |

Cash on Delivery works in every mode. A method whose provider has no keys is simply not offered.

## Home banners

Staff manage the home page carousel in Admin > Banners (permission `promotions.manage`). Only the picture
is required: the title, text and button are optional (a banner can be just a picture).

- Pictures work best at about **1600 x 600** pixels (at least 1200 wide; JPG, PNG or WebP, at most 4 MB).
- On computers the picture fills the whole banner and the title and notes sit on small cards on the **left**,
  so put the main graphic on the **right** and paint **no words on the left** of the picture (they would be hidden).
- Phones show the picture on top and the text below it; the left and right edges of the picture are cut.

## Known issues

- Without Reverb running, the web app falls back to refreshing chat and notifications every few seconds.
- ACLEDA has no real driver yet: it only works in `simulated` mode.
- The development database contains test data (QA users, orders, payments, banners, flash sales); see the
  Part 14 inventory before cleaning it, and never re-run the seeder on an existing database.
- Product "Asus G16" has three T-shirt variants (`TSHIRT-*` SKUs) that were added by hand while testing.
- Brand filter: brands are plain text on each product and matched by exact name (letter case ignored),
  so "Home&Co" and "Home & Co" would show as two brands. Keep brand spelling the same in the admin form.
- Deployment steps marked *(Part D)* in `DEPLOYMENT.md` are not written yet (hosting not chosen).

## Known limits

- If PayWay is down for more than 1 hour after an order's deadline, the order is cancelled anyway so stock is not held forever. Revisit when real PayWay is connected.
