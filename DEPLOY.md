# FitSmart — Backend Deployment Guide

Core PHP 8.1+ · MySQL 8 / MariaDB 10.6+ · Apache (Hostinger / cPanel)

## 1. Folder map

| Folder | What it holds | Web access |
|---|---|---|
| `public/` | Document root: website, `/admin`, `/billing`, `/api/v1`, `media.php` | Public |
| `core/` | Bootstrap, DB, router, auth, helpers | Denied |
| `services/` | Business logic (wallet, plans, invoices, AI, OTP, payments) + `drivers/` | Denied |
| `api/` | REST controllers + `routes.php` | Denied |
| `database/` | `schema.sql`, `seed.sql` | Denied |
| `cron/` | `daily.php`, `frequent.php` (CLI only) | Denied |
| `storage/` | Uploaded photos, invoices, logs, backups | Denied |

## 2. Upload

1. **Hostinger (fitsmart.in):** upload the *contents* of `fitsmart-backend` (including `.env` and `.htaccess`) into
   `/home/u750810714/domains/fitsmart.in/public_html/`. The root `.htaccess` sends visitors to `public/` and blocks
   `.env`, `core/`, `services/`, `api/`, `database/`, `cron/` and `storage/`.
2. Make `storage/` and all its sub-folders writable (755, or 775 if PHP runs as another user).

## 3. Database (phpMyAdmin)

1. Create a database + user (utf8mb4_unicode_ci).
2. Import **`database/schema.sql`** first, then **`database/seed.sql`**.
3. Seed creates:
   - Admin: `admin@fitsmart.local` / `ChangeMe@123` → **change it on first login** (Account → Password, then enable 2FA).
   - 5 plans (Trial, Starter, Growth, Pro, Centre) — edit in Admin → Plans.
   - Store-review accounts: trainer `9000000001`, trainee `9000000002`, OTP `123456`.
   - A demo trainer + trainee (delete them before going live if you like).

### Updating a database that is already live

New files in `database/migrations/` must be run **once** in phpMyAdmin (SQL tab → paste → Go), oldest first.
They are safe to run again by mistake.

| File | What it adds |
|---|---|
| `003_members.sql` | General app sign-up: anyone can log in with OTP and create their own profile |
| `004_member_login_fix_and_club_code.sql` | Fixes app login ("You do not have access") and adds a club code for every coach |
| `005_member_days_and_club_requests.sql` | Daily goals with reward points, and "join a club" requests from the app (Admin → Club requests) |
| `006_member_food_logs.sql` | Food and drink log with AI calorie estimate for app members |
| `007_member_ai_photo_limits.sql` | Food photo check for app members; daily limits, daily AI budget and repeat-answer cache (protects the AI key) |
| `008_sessions_inventory_videos.sql` | Selfie check-in sessions, trainer stock, ₹500 welcome credit, trainer videos to FitSmart's YouTube (Admin → YouTube) |

Fresh installs only need `schema.sql` + `seed.sql` (they already include every migration).

## 4. `.env` (already filled for fitsmart.in)

The `.env` file in this folder is ready for **https://fitsmart.in** with your Hostinger database
(`u750810714_fitsmart`) and a freshly generated `APP_KEY`. Keep it next to `core/` — never inside `public/`.

- After you change the database password in hPanel, update `DB_PASS` in `.env` (keep the quotes).
- `APP_ENV=staging` means: live domain, but SMS / payment / AI keys are not added yet.
  In staging the test payment buttons are blocked, so nobody can activate a plan for free.
  Trainer OTPs are written to `storage/logs/otp.log` until MSG91 is live.
- When the live keys are added (section 5), change `APP_ENV=production`.
- Never change `APP_KEY` after launch (it signs photo links and encrypts admin 2FA secrets and backups).

## 5. Going live with each integration

All integrations run on **mock** drivers until you switch them. Mock drivers refuse to run when `APP_ENV=production`, so set each one before launch.

| Integration | `.env` | Notes |
|---|---|---|
| OTP SMS (2nd Code) | `SMS_DRIVER=2ndcode`, `SMS2ND_API_URL`, `SMS2ND_API_KEY` | Key stays in .env only; the provider makes and checks the OTP |
| OTP SMS (MSG91, optional) | `SMS_DRIVER=msg91`, `MSG91_AUTH_KEY`, `MSG91_TEMPLATE_ID`, `MSG91_SENDER` | DLT-approved OTP template with `##OTP##` variable |
| Payments | `PAYMENT_DRIVER=razorpay`, `RAZORPAY_KEY_ID`, `RAZORPAY_KEY_SECRET`, `RAZORPAY_WEBHOOK_SECRET` | Razorpay Dashboard → Webhooks → URL `https://your-domain.com/billing/webhook.php`, events `payment.captured`, `payment.failed`, `order.paid` |
| AI calories | `AI_DRIVER=claude`, `ANTHROPIC_API_KEY` | Per-trainee daily photo cap + monthly cost cap in Admin → Settings |
| Push | `PUSH_DRIVER=fcm`, `FCM_PROJECT_ID`, `FCM_SERVICE_ACCOUNT_JSON` (absolute path to service-account JSON, keep outside `public/`) | Needs the Firebase project from the app step below |

In development (`APP_ENV=local`), mock OTPs are written to `storage/logs/otp.log`.

## 6. Cron jobs (cPanel → Cron Jobs)

```
5 0 * * *     php /home/u750810714/domains/fitsmart.in/public_html/cron/daily.php     >/dev/null 2>&1
*/15 * * * *  php /home/u750810714/domains/fitsmart.in/public_html/cron/frequent.php  >/dev/null 2>&1
```

- **daily:** plan expiry/grace, package expiry, wallet reconcile, MRR snapshot, account-deletion purge, photo retention, encrypted DB backup.
- **frequent:** reminders and push queue.

## 7. Changing the domain later

1. Update `APP_URL` and `API_URL` in `.env`.
2. Update the Razorpay webhook URL.
3. Rebuild the app with `--dart-define=FITSMART_BASE_URL=https://new-domain.com` (see the app README).
4. Update the privacy-policy / delete-account URLs in Play Console and App Store Connect.

## 8. Public URLs

| URL | Purpose |
|---|---|
| `/` | Landing page with pricing (from DB) |
| `/trial.php` | Trainer free-trial signup (trainees can't self-register) |
| `/billing/` | Trainer subscription portal (OTP login → plan → checkout → success/failed) |
| `/admin/` | Owner admin panel |
| `/privacy.php`, `/terms.php`, `/delete-account.php`, `/support.php` | Store-policy pages |
| `/api/v1/...` | App API |

## 9. Go-live checklist

- [ ] `APP_ENV=production` (after live keys), live drivers set
- [ ] Admin password changed, 2FA on, extra admins with roles (super / finance / support)
- [ ] Admin → Settings: business name, GSTIN, state code, address (printed on invoices)
- [ ] HTTPS forced (SSL active)
- [ ] Cron jobs added and seen in Admin → Activity / job runs
- [ ] Test ₹1 coupon payment end-to-end on Razorpay live
- [ ] Demo trainer/trainee removed (keep the two reviewer accounts for store review)
