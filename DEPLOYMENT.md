# Deploying Scott Shop API

This file explains how to run the API on a real server.
Sections marked *(Part D)* are written later, after the hosting choice is made.

## 1. Production settings (.env)

Start from `.env.example`. Every line marked `PRODUCTION:` there must change.
The most important ones:

| Setting | Development | Production | Why |
|---|---|---|---|
| `APP_ENV` | `local` | `production` | Laravel turns on its production safety checks (e.g. `migrate` asks before running) |
| `APP_DEBUG` | `true` | **`false`** | `true` shows code, file paths and SQL to anyone who causes an error |
| `APP_URL` | `http://localhost:8000` | `https://api.your-domain.com` | Links and image URLs |
| `APP_KEY` | generated | generated **once** on the server (`php artisan key:generate`) | Encrypts data; changing it later breaks encrypted values |
| `LOG_STACK` | `daily` | `daily` | One log file per day |
| `LOG_LEVEL` | `debug` | `warning` | Only real problems are written |
| `LOG_DAILY_DAYS` | `14` | `14` | Older log files are deleted automatically |
| `CORS_ALLOWED_ORIGINS` | `http://localhost:4200,...` | `https://your-domain.com,https://www.your-domain.com` | Only the real shop may call the API from a browser. Never `*` |
| `REVERB_ALLOWED_ORIGINS` | `localhost,127.0.0.1` | `your-domain.com,www.your-domain.com` | Host names only (no `https://`, no port) |
| `REVERB_HOST` / `PORT` / `SCHEME` | `localhost` / `8080` / `http` | `api.your-domain.com` / `443` / `https` | Laravel reaches Reverb through Nginx |
| `DB_USERNAME` / `DB_PASSWORD` | `root` / empty | a separate MySQL user, strong password | Never use root for the app |
| `MAIL_MAILER` | `log` | `smtp` (+ host, port, user, password) | Real emails (password reset). See "Email" below |
| `FRONTEND_URL` | `http://localhost:4200` | `https://your-domain.com` | The reset link in emails opens this site |
| `PAYMENT_MODE` | `simulated` (or `sandbox` with PayWay test keys) | `production` with the live PayWay keys (or `sandbox` while testing) | `simulated` is refused when `APP_ENV=production`: online methods then disappear, cash on delivery still works |
| `PAYWAY_MERCHANT_ID` / `PAYWAY_API_KEY` | the sandbox keys from PayWay's email | the production keys from ABA | Without them ABA and KHQR are not offered (both use these keys). The server's IP/domain must be whitelisted by PayWay |
| `PAYWAY_CALLBACK_URL` | empty | `https://api.your-domain.com/api/v1/payments/payway/callback` | PayWay calls it after a payment; the order is paid only after Check transaction agrees |
| `PAYMENT_SANDBOX_SECRET` | any random text | a new long random text | Signs the simulated bank's confirmations |
| `SANCTUM_EXPIRATION` | empty | optional, e.g. `43200` (30 days) | Old login tokens stop working |
| `SHOP_ADMIN_PASSWORD` | your choice | remove it from `.env` after seeding | Do not leave the first admin password on the server |

Rules:
- `.env` is never committed to git, never sent by chat or email, and is readable only by the web server user (`chmod 640 .env`).
- Secrets for production are created on the server, not copied from your laptop.

### Error messages
With `APP_DEBUG=false`, every crash answers only `{"message": "Server Error"}` (HTTP 500).
The details go to `storage/logs/laravel-YYYY-MM-DD.log`. The test `ProductionSafetyTest` checks this.

### Logs
- Where: `storage/logs/laravel-YYYY-MM-DD.log` (one file per day, 14 days kept).
- Read the newest errors: `tail -n 100 storage/logs/laravel-$(date +%F).log`

### Cache and rate limits
The rate limits (login 5/min, coupon guessing, checkout...) keep their counters in the cache.
- Keep `CACHE_STORE=database` (one server). **Never** `array` or `null` in production: every
  request would start from zero and the limits would never stop anyone.
- `php artisan cache:clear` resets every counter (useful if you lock yourself out while testing).
- Expired counters are removed every night by `cache:prune-expired` (section 3).

### Email (password reset)
The only email today is "reset your password". It is written in the customer's saved
language (English or Khmer) and its link opens `FRONTEND_URL/reset-password`.

**Development:** `MAIL_MAILER=log`. Nothing is sent: the whole email, with the link, is
written to `storage/logs/laravel.log`. Search for `reset-password?token=` and paste
the link into the browser.

**Production:** send through an SMTP provider (for example Brevo, Mailgun, Amazon SES,
or your domain's mail host). In `.env`:

```env
MAIL_MAILER=smtp
MAIL_SCHEME=null                  # 587 + STARTTLS (most providers); use smtps with port 465
MAIL_HOST=smtp.your-provider.com
MAIL_PORT=587
MAIL_USERNAME=your-smtp-user
MAIL_PASSWORD=your-smtp-password   # a secret: only in .env on the server
MAIL_FROM_ADDRESS="no-reply@your-domain.com"
MAIL_FROM_NAME="Scott Shop"
FRONTEND_URL=https://your-domain.com
```

- Use a sender address on **your own domain**, and add the provider's **SPF** and **DKIM**
  DNS records (the provider shows them). Without them, Gmail puts the emails in spam.
- After changing `.env`: `php artisan config:cache`.
- Test it: use "Forgot password?" on the shop with your own customer account, and check
  that the email arrives (and is not in spam).
- Emails are sent during the request (nothing is queued). If the provider is slow, the
  "forgot password" answer is slow too; a queue worker (section 5) can be added later.

Security rules already in the code: the answer is the same whether or not an account exists;
links expire after 60 minutes and work once; 5 requests a minute per IP and 5 an hour per
email; staff and disabled accounts never get a link (an admin resets staff passwords in
Admin > Staff); after a reset every device is logged out.

### Times
The database and the app stay in **UTC** (`config/app.php`). The Angular shop shows times
in the visitor's own time zone. Scheduled jobs that depend on "midnight in Cambodia" use
`->timezone('Asia/Phnom_Penh')` in `routes/console.php`.

## 2. Server setup *(Part D)*

## 3. Scheduled jobs (cron)

All jobs are listed in `routes/console.php`. The server needs **one** cron line that runs
Laravel's scheduler every minute; Laravel then decides which jobs are due.

Open the crontab of the web server user (`sudo crontab -u www-data -e`) and add:

```cron
* * * * * cd /var/www/scott-shop-api && php artisan schedule:run >> /dev/null 2>&1
```

| Job | When | What it does |
|---|---|---|
| `orders:expire-unpaid` | every minute | Cancels online orders not paid within `PAYMENT_WINDOW_MINUTES` and puts the stock back. **Without cron, unpaid orders keep their stock forever.** |
| `notifications:prune --days=90` | 03:00 Phnom Penh | Deletes notifications that were read more than 90 days ago (unread ones stay) |
| `sanctum:prune-expired --hours=24` | 03:10 Phnom Penh | Deletes expired login tokens (only does something if `SANCTUM_EXPIRATION` is set) |
| `queue:prune-failed --hours=168` | 03:20 Phnom Penh | Forgets failed queue jobs older than 7 days |
| `cache:prune-expired` | 03:30 Phnom Penh | Deletes expired rows from the database cache (rate-limit counters, old locks) |

The app stays in UTC; the nightly jobs use `->timezone('Asia/Phnom_Penh')` so they run at
03:00 Cambodian time (20:00 UTC).

Check it works:
- `php artisan schedule:list` shows every job and when it runs next.
- On your own computer there is no cron: run `php artisan schedule:work` in a terminal instead.

Not scheduled on purpose: loyalty point expiry (not built yet; expiry dates are only recorded).

Queue: today nothing is sent to the queue (notifications are saved at once, chat events are
broadcast at once), so a queue worker is optional. If emails are queued later, add the
Supervisor worker from section 5.

## 4. First deployment and updates *(server details in Part D)*

### Production commands (tested in a clean copy)
Run them in the API folder on the server, in this order:

```bash
composer install --no-dev --optimize-autoloader   # no test/dev tools on the server
php artisan migrate --force                       # --force: production asks "are you sure?" otherwise
php artisan storage:link                          # first deployment only: public/storage -> storage/app/public
php artisan config:cache                          # read .env once; after this, env() outside config/ returns null
php artisan route:cache
php artisan view:cache
php artisan event:cache
php artisan reverb:restart                        # Supervisor starts it again with the new code
php artisan queue:restart                         # only if a queue worker runs (section 3)
```

- `--no-dev` leaves out Boost, Pail, PAO, Pint, Faker, PHPUnit, Mockery and Collision.
  Checked with `php artisan about`: environment production, debug OFF, all four caches CACHED,
  112 API routes, and no `boost:`/`pail` commands. The seeders do not use Faker, so
  `php artisan db:seed --force` works without dev packages.
- After changing `.env` on the server, run `php artisan config:cache` again (the old values stay cached).

### Security updates
Run `composer audit` on your own computer every month (or when GitHub warns you). Fix with
`composer update` (it stays inside the versions allowed by `composer.json`), run
`php artisan test`, commit `composer.lock`, then deploy with the commands above.

## 5. Reverb and the queue worker (Supervisor) *(Part D)*

## 6. Backups *(Part D)*
