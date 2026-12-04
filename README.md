# Pyonea Backend (Laravel API)

This is the backend API for the Pyonea B2B marketplace.  
It powers buyer, seller, and admin workflows for catalog, orders, checkout, payments, RFQ, delivery, moderation, and reporting.

Base API namespace: `/api/v1`

## 1) Tech stack

- Laravel 12
- PHP 8.2+
- Sanctum auth + role middleware (Spatie Permission)
- MySQL/SQLite (configurable)
- Queue workers for async jobs
- Optional integrations for MMQR / KBZ Pay / Wave Pay

## 2) Core architecture

Main application modules:

- Authentication and user profile
- Seller onboarding and verification
- Product catalog, categories, options, variants
- Cart, checkout OTP, orders, and payments
- Delivery operations (seller, platform, courier, tracking)
- RFQ (request-for-quotation) between buyers and sellers
- Reviews, follows, wishlist
- Admin analytics, moderation, reports, finance

Primary folders:

- `app/Http/Controllers/Api/` - API controllers
- `app/Models/` - Eloquent models
- `routes/api.php` - route registry
- `database/migrations/` - schema
- `database/seeders/` - initial/reference data
- `config/` - environment-driven settings

The seller paid-plan activation flow, including its former admin-approval
behavior and current automatic activation, is documented in
[Seller Subscription Payment Flow](./docs/seller-subscription-payment-flow.md).

## 3) Environment configuration

Create `.env` from `.env.example`.

Important keys:

- App:
  - `APP_NAME`, `APP_ENV`, `APP_KEY`, `APP_URL`, `APP_DEBUG`, `APP_TIMEZONE`
- Frontend/cross-origin:
  - `APP_FRONTEND_URL`
  - `CORS_SUPPORTS_CREDENTIALS`
- Database:
  - `DB_CONNECTION`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`
- Session / queue / cache:
  - `SESSION_*`, `QUEUE_CONNECTION`, `CACHE_STORE`
- Mail:
  - `MAIL_*`
- Payments and verification:
  - `MMQR_*`, `KBZPAY_*`, `WAVEPAY_*`
  - `RECAPTCHA_SITE_KEY`, `RECAPTCHA_SECRET_KEY`
- Optional:
  - `ELASTICSEARCH_HOST`

Generate key after first setup:

```bash
php artisan key:generate
```

## 4) Local setup

```bash
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate
php artisan storage:link
php artisan serve
```

If you use Vite assets from Laravel context:

```bash
npm install
npm run dev
```

## 5) Running workers and logs

Queue worker:

```bash
php artisan queue:listen --tries=1
```

Logs:

```bash
php artisan pail
```

Composer helper script exists:

```bash
composer run dev
```

## 6) API auth and roles

Authentication:

- Register/login endpoints issue auth context.
- Protected routes use `auth:sanctum`.

Role-based access:

- `role:admin`
- `role:seller`
- `role:buyer`
- some endpoints allow combined roles (`role:buyer|admin`, etc.)

## 7) Route domains (high-level)

All in `routes/api.php` under `/api/v1`.

Public:

- auth login/register
- password reset
- contact/report submissions
- newsletter subscribe/confirm/unsubscribe
- announcements
- checkout location lookup
- seller/product/category browsing
- order tracking by order number
- payment methods list

Authenticated:

- user profile and account operations
- notifications
- wishlist/follow
- buyer cart/coupon validation
- orders and checkout fees
- payments and history
- deliveries and tracking updates
- RFQ send/receive/quote flow

Admin:

- seller verification and status management
- product/review moderation
- commission rules
- delivery fee and COD invoice management
- analytics and exports
- contact/report admin queues

Seller:

- onboarding steps and document upload
- store settings/policies/business hours
- products/options/variants/images/discounts/coupons
- delivery area configuration
- wallet and COD invoice submission

## 8) Security notes and production verification

Seller verification documents are stored on Laravel's private `local` disk for new uploads. The API returns temporary signed download URLs that expire after 10 minutes. Keep signed URLs private: anyone who obtains one can use it until it expires. Legacy document files may still exist on the public disk; `public/.htaccess` denies direct requests to `/storage/sellers/<id>/documents/`. Retain this rule when deploying to Apache/LiteSpeed. For servers that do not honor `.htaccess`, configure an equivalent web-server deny rule and migrate legacy documents to private storage.

Public seller list/detail responses use an explicit field allowlist and must not expose verification document paths, identity numbers, account numbers, or internal notes. Wishlist API failures return generic messages; exception details belong in server logs, not client responses.

Production checks reported on 2026-11-03:

- `.env`, `.env.production`, and `.env.example` returned `403` on the frontend and API hosts.
- A legacy seller-document URL returned `403`.
- The public seller list and a seller detail endpoint returned `200`.
- HTTP requests to the API health endpoint redirected to HTTPS with `301`.
- The API disclosed PHP `8.2.35` through `X-Powered-By`. PHP `8.2.35` was the latest 8.2 security release on the check date, so ZAP's version-based High alert is not by itself proof of a vulnerable patch level. The release branch remains security-supported through 2026-12-31; schedule a tested upgrade to a maintained PHP branch before then. `public/.htaccess` now removes `X-Powered-By`; verify the header is absent after deployment.
- ZAP reported a missing CSP on five API routes; all five returned `application/json`. CSP is a browser content-execution policy for HTML, so adding a policy to these JSON responses would not protect their content. The frontend site's HTML CSP is a separate concern and should be tightened independently; do not treat the API alert as proof that the frontend policy is adequate.
- The signed-download valid/expired-link behavior and other roles/endpoints were not fully audited. These checks do not certify the whole application as secure.
- Wishlist exception-detail redaction is in the current source update; deploy it before considering that change active in production.

Safe, status-only checks (replace the example seller slug with a real public slug):

```bash
# Check that HTTP redirects to HTTPS without printing response cookies or bodies.
curl -sS -o /dev/null -w 'HTTP %{http_code} -> %{redirect_url}\n' \
  --max-time 15 'http://api.pyonea.com/up'

# Confirm public seller endpoints respond; use a real public store slug for the detail check.
curl -sS -o /dev/null -w 'Seller list -> %{http_code}\n' \
  --max-time 15 'https://api.pyonea.com/api/v1/sellers?per_page=1'
curl -sS -o /dev/null -w 'Seller detail -> %{http_code}\n' \
  --max-time 15 'https://api.pyonea.com/api/v1/sellers/REAL_PUBLIC_SLUG'

# These should return 403 or 404, never 200.
for path in /.env /.env.production /.env.example; do
  curl -sS -o /dev/null -w "$path -> %{http_code}\n" \
    --max-time 15 "https://api.pyonea.com$path"
done
```

Do not paste credentials, cookies, authorization headers, signed URLs, document paths, or private response bodies into chat or public logs. Use a test account and harmless test documents for any upload/download verification.

## 9) Delivery and fee management (important)

Delivery model supports:

- method: `supplier` or `platform`
- lifecycle status: pickup -> transit -> delivered/failed/etc.
- platform fee fields:
  - `platform_delivery_fee`
  - `delivery_fee_status` (`not_applicable`, `outstanding`, `collected`)
  - collection metadata (`delivery_fee_collected_at`, `delivery_fee_collection_ref`, etc.)

Admin operations include:

- list platform delivery fees
- mark fee collected
- confirm fee submissions
- adjust platform fee quote before collection

New adjustment endpoint:

- `PATCH /api/v1/admin/deliveries/{id}/platform-fee`
- Constraints:
  - admin only
  - platform delivery only
  - blocked after fee marked collected
- Creates an internal tracking update note for auditability.

## 10) Checkout, commission, and visibility policy

- Checkout fees are resolved server-side (`/orders/checkout-fees`) using shipping-zone and commission/tax logic.
- Buyer-facing UI can present combined shipping/handling without exposing internal platform settlement details.
- Commission and settlement details are still persisted for seller/platform financial reporting.

## 11) RFQ flow summary

- Buyers create RFQs with item/specification requirements.
- Sellers submit quotes per RFQ.
- Buyers accept/reject quotes.
- Read endpoints are scoped to sent/received plus record-level auth checks.

## 12) Testing and quality

Run test suite:

```bash
php artisan test
```

Useful checks:

```bash
php -l app/Http/Controllers/Api/SomeController.php
```

Formatting/linting:

- Laravel Pint is available in dev dependencies.

## 13) Deployment checklist

- Set `APP_ENV=production`, `APP_DEBUG=false`
- Use strong DB credentials and restricted CORS origins
- Configure queue workers and process manager (Supervisor/systemd)
- Run migrations safely on deploy
- Configure storage symlink and writable directories
- Configure payment and webhook secrets
- Ensure HTTPS and secure cookie/session settings

## 14) Troubleshooting

- 401/419 auth issues:
  - validate token/session handling and frontend credentials mode
  - check sanctum + CORS settings
- CORS failures:
  - verify `APP_FRONTEND_URL` and CORS config
- Missing uploaded files:
  - ensure `storage:link` exists and filesystem permissions are correct
- Queue-backed tasks not running:
  - confirm queue worker is online and using same `.env`
