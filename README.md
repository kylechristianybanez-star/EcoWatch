# EcoWatch — Surigao City Waste Management Monitoring and Reporting System

Laravel 13 + Blade + MySQL. Roles: Resident, Barangay Official, Garbage Collector, CGSO Administrator.

## Requirements
- **PHP 8.4 or newer** (Laravel 13 will not run on older PHP). In WampServer choose PHP 8.4+.
- PHP extensions: `mbstring`, `openssl`, `pdo_mysql`, `fileinfo`, `tokenizer`, `xml`, `ctype`, `json`. For the automated tests also `pdo_sqlite`.
- Composer 2, MySQL / MariaDB (WampServer), optional Node.js (only for the JavaScript test).

## Installation (new computer / new database)
1. Extract the project and open a terminal in the project folder.
2. `composer install`
3. Copy `.env.example` to `.env`, then `php artisan key:generate`.
4. In phpMyAdmin create an empty database named **`ecowatch`**.
5. In `.env` check `DB_DATABASE=ecowatch`, `DB_USERNAME=root`, `DB_PASSWORD=` (empty on WampServer). Set `APP_URL` to your address.
6. `php artisan migrate --seed` (creates the tables and the demo data)
7. `php artisan serve` and open http://127.0.0.1:8000

## Updating an EXISTING database (keeps your data)
Run **only** `php artisan migrate`. Never run `migrate:fresh`, `migrate:reset` or `db:wipe`.
The migrations are additive:
- Old report statuses are renamed (Submitted/Reviewed → Pending, Closed → Resolved). No report is deleted.
- Old schedules keep their old time range text, but have no exact pickup time. They are flagged **"Needs pickup time"** and show "Time to be set" publicly until the CGSO opens the schedule (✎) and selects the time. Nothing is guessed.
- Old in-progress reports have no responsible collector. They are flagged **"Needs collector"** (Reports page filter *Collector → Older reports without a collector*, and a shortcut on the CGSO dashboard). Open the report and assign one.
- If one collector was saved as driver of two trucks, the first truck keeps the driver and the others become "no driver" (a truck is never deleted). The database now allows one driver per truck.
- Deleting a user can no longer delete reports or notes (database rule `restrict`). Use **Deactivate** instead.
Always make a backup (phpMyAdmin → Export) before migrating a real database.

## Demo accounts (only after `php artisan migrate --seed`, for development)
These are NOT shown on the website. Change or remove them before real use.

| Role | Email | Password |
|---|---|---|
| CGSO Administrator | admin@ecowatch.com | admin123 |
| Resident | resident@ecowatch.com | resident123 |
| Barangay Official (San Juan) | official.sanjuan@ecowatch.com | official123 |
| Collector (Truck #01) | collector@ecowatch.com | collector123 |

New passwords must have at least 8 characters. Accounts created by the CGSO (and accounts whose password was reset by the CGSO) must choose a new password at the first login.

## Forgot password (email setup)
The flow uses Laravel's built-in password broker (`/forgot-password`). Delivery needs mail settings in `.env`:
- Development: `MAIL_MAILER=log` (default). The reset link is written to `storage/logs/laravel.log`.
- Real email: set `MAIL_MAILER=smtp`, `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_FROM_ADDRESS` of a real mail account (for example a school or Gmail app-password SMTP account). Without this no email leaves the computer.
- If email is not available, the CGSO can use **Users → 🔑 Reset password** to give a temporary password in person.

## Time zone
`config/app.php` uses `Asia/Manila`. Collection days, daily progress reset and dates follow Philippine time.

## Report workflow
Pending → Assigned → In Progress → For Verification → Resolved.
Rejected: For Verification → Reopened → In Progress → For Verification.
A Resolved report can be reopened only by the CGSO Administrator (with a reason). Resident feedback ("Resolved / Not Resolved") never changes the official status; it is stored for the newest cleanup and the CGSO can review it.

## Tests
- PHP: `php artisan test` (uses an in-memory SQLite database, needs `pdo_sqlite`). It does not touch your MySQL data.
- JavaScript (modal keyboard/focus and safe map popups): `npm install --no-save jsdom` then `node tests/js/ecowatch-js.test.cjs`.

## Notes
- Uploaded photos are saved in `public/uploads/` (JPG, PNG, WEBP up to 5 MB). `public/uploads/.htaccess` blocks scripts there (Apache).
- Set `APP_DEBUG=false` in production.
- The maps show **assigned collection routes**, not a live truck position (no GPS tracking).

## Update notes (truck deletion fix)

**Before updating an existing database, make a backup** (phpMyAdmin → Export), then run:

```
php artisan migrate
```

The new migration `2026_11_08_000001_protect_records_and_history` never deletes rows. Routes and schedules that
still point to an already-deleted truck or barangay are kept; the missing link is cleared and CGSO sees a
"needs reassignment" message (Routes page) where a replacement truck can be chosen. Schedules follow their route.
A truck (or barangay) that still has routes, schedules, notes or report history can no longer be deleted: set the truck to Maintenance instead.

### Running the tests

- Quick (SQLite, in memory): `php artisan test`
- MySQL (WampServer): create an empty database whose name contains `test` (for example `ecowatch_test`) and run
  `DB_CONNECTION=mysql DB_DATABASE=ecowatch_test php artisan test`
  (on Windows PowerShell: `$env:DB_CONNECTION="mysql"; $env:DB_DATABASE="ecowatch_test"; php artisan test`).
  The tests drop all tables of that database, so names without "test" are refused.
