# FitSmart backend

Core PHP 8.1 + MySQL backend for the FitSmart app (fitsmart.in): REST API (`/api/v1`), admin panel (`/admin`),
trainer billing pages and the public website.

## Deploy (Hostinger, Git)

1. Connect this repository to `public_html` of fitsmart.in (hPanel > Advanced > Git), branch `main`.
2. Create `.env` on the server next to `core/` (copy `.env.example` and fill it in). `.env` is never in Git.
3. Database: for a new database import `database/schema.sql` (and `database/seed.sql` once).
   For an existing database run the files in `database/migrations/` that you have not run yet, in order.
4. Folders under `storage/` must be writable by PHP.
5. Cron jobs: see `DEPLOY.md`.

Full details: [DEPLOY.md](DEPLOY.md).

## Database migrations

| File | What it adds |
|---|---|
| 003_members.sql | Open sign-up with OTP for app members |
| 004_member_login_fix_and_club_code.sql | App login fix and a club code for every trainer |
| 005_member_days_and_club_requests.sql | Daily goals with reward points, club call requests |
| 006_member_food_logs.sql | Food and drink log with AI calorie estimate |

## AI (Claude)

Food and meal-photo calories use Claude when `.env` has `AI_DRIVER=claude` and `ANTHROPIC_API_KEY=...`.
Without a key, food text uses the built-in list of common Indian foods.
