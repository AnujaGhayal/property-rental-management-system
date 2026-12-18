# Property Rental Management System

A Laravel + Filament application for managing property rentals end to end: landlords list verified properties, tenants apply and pay (simulated), admins oversee everything. Four roles, OTP-only sign-in, three rental workflows (**Midterm**, **New Rental**, **Renewal**), separate **Mid-term Requests**, instalment schedules (1–12) and **dummy** payments.

> **Honest scope notes** — no real payment gateway (dummy payments only); no certified e-signature provider (signing = OTP-confirmed acknowledgement, stated as such in the UI); the Twilio SMS driver is implemented but untested against the live service (no credentials); locally SMS is *logged* to `storage/logs/sms.log`.

## Stack
PHP 8.4 · Laravel 13 · Filament 5 (one panel, `/portal`, role-scoped) · MySQL 8 · Spatie Laravel-Permission · PHPUnit 12 · MailHog.

## Prerequisites
PHP ≥ 8.3 (extensions: intl, mbstring, pdo_mysql, gd, zip, xml, curl, bcmath, fileinfo), Composer 2, Node optional (no asset build needed), Docker (for the project MySQL) or any MySQL 8, MailHog (binary or docker image).

## Installation
```bash
cd property-rental-management-system
composer install
cp .env.example .env        # already configured if you are using the provided .env
php artisan key:generate    # only for a fresh .env
scripts/dev-services.sh start   # project MySQL (docker, 127.0.0.1:3308) + MailHog
php artisan migrate --seed      # roles, permissions, templates, demo data (local env only)
php artisan filament:assets       # publish Filament CSS/JS to public/ (required, once per install/upgrade)
php artisan serve --port=8001   # → http://localhost:8001
```
For the scheduler (reminders, expiry, reservation release): `php artisan schedule:work` (or a cron entry `* * * * * php artisan schedule:run`).

### Environment (key variables in `.env`)
| Variable | Default | Meaning |
|---|---|---|
| `DB_*` | `127.0.0.1:3308`, db `prms`, user `prms` / `prms_dev_pass` | MySQL (the docker container created by `scripts/dev-services.sh`) |
| `MAIL_*` | SMTP `127.0.0.1:1025` | MailHog |
| `PRMS_SMS_ENABLED` | `false` | **SMS is switched off for now** (e-mail only). Set `true` to enable mobile sign-in/registration codes and SMS notifications again. |
| `SMS_DRIVER` | `log` | `log` (local file), `twilio`, `array` (tests), `null` |
| `TWILIO_SID/AUTH_TOKEN/FROM` | empty | needed only for `SMS_DRIVER=twilio` |
| `DEFAULT_CURRENCY` | `AED` | default currency (also editable in Settings) |
| `QUEUE_CONNECTION` | `sync` | use a real queue in production |

Runtime-tunable settings (Superadmin → Settings): OTP expiry/attempts/cooldown/hourly cap, approval expiry, reservation hours, reminder days (payments `7,3,1`; expiry `30,15,7,1`), renewal window, max duration, default notification channel, currency.

### MySQL
`scripts/dev-services.sh start` creates a container `prms-mysql` (MySQL 8.0, port **3308**, volume `prms-mysql-data`) with databases `prms` and `prms_test`. Using your own MySQL instead: create a database + user, put them in `.env`, and create `prms_test` for the tests.

### MailHog
UI: **http://localhost:8025** — SMTP `127.0.0.1:1025`. Every OTP, approval request and notification e-mail appears there. (Binary: `~/.local/bin/mailhog`, or `docker run -d -p 1025:1025 -p 8025:8025 mailhog/mailhog`.)

### SMS development driver
With `SMS_DRIVER=log`, SMS text (including OTPs, in local/testing only) is appended to `storage/logs/sms.log`: `tail -f storage/logs/sms.log`. Outside local/testing the driver masks digits so OTPs never reach logs. OTP values are never stored in `notification_logs`.

## Demo accounts (development data only)
Sign-in is OTP-only: enter the e-mail below at `/login`, read the 6-digit code in MailHog (http://localhost:8025) and enter it.

| Role | E-mail | Mobile |
|---|---|---|
| Superadmin | superadmin@prms.test | +971500000001 |
| Admin | admin@prms.test | +971500000002 |
| Landlord (verified) | landlord1@prms.test, landlord2@prms.test | +971500000011 / 12 |
| Landlord (pending verification) | landlord3@prms.test | +971500000013 |
| Tenant | tenant1@prms.test … tenant4@prms.test | +9715000001x0 |

Seeded scenarios: a Midterm rental with partly-paid schedule (tenant1/Marina Heights 101), a second Midterm expiring in 25 days with a pending **Renewal** (tenant3), a **New Rental** application awaiting the landlord (tenant2/201), an accepted application whose agreement awaits signatures (tenant4/301), a pending **Mid-term Request** (tenant1 adds an occupant), dummy payments (one failed, one succeeded), pending landlord/property verifications.

## Main workflows (short)
1. **Register / sign in** – `/register` (landlord or tenant) or `/login`; code by e-mail (SMS is switched off for now; see `PRMS_SMS_ENABLED`); resend;  limits on attempts.
2. **Landlord**: complete profile → *Submit for verification* → add properties (ownership details, buildings, units, images) → *Submit property* → admin verifies → units become searchable.
3. **New Rental**: tenant *Search properties* → *Apply* (unit is reserved for 48 h) → landlord gets an e-mail → *Review & decide* (secure page + OTP) → agreement generated → both sign (OTP) → deposit received + start date → rental active.
4. **Midterm** (admin): *Rentals → Register Midterm rental* wizard for contracts that pre-date the system.
5. **Renewal**: tenant requests from an active rental → landlord accepts / rejects / counter-offers / asks for info → new linked rental + renewal agreement → signatures.
6. **Mid-term Request**: tenant, active rental only → landlord decision → amendment agreement → signatures → change applied.
7. **Payments**: *Instalments → Pay now* (simulation: success or chosen failure) → receipt. Admin can record/waive with a reason.

Details: [USER_GUIDE.md](USER_GUIDE.md).

## Running tests
```bash
vendor/bin/phpunit                      # full suite (uses MySQL database prms_test)
vendor/bin/phpunit tests/Feature/Workflows
```
See [TESTING.md](TESTING.md).

## Folder structure
```
app/Enums            backed enums (roles, statuses, rental types…)
app/Models           Eloquent models (+ Concerns/Auditable)
app/Services         business logic (OTP, approvals, workflows, payments, notifications, SMS drivers)
app/Policies         authorisation per model
app/Http/Controllers OTP auth, approval page, documents, public listings
app/Filament         Resources / Pages / Widgets / Support (role-scoped UI)
app/Console/Commands scheduled jobs (prms:*)
config/prms.php      permission catalogue, setting defaults;  config/sms.php  SMS driver
database/migrations  schema;  database/seeders  roles/permissions/templates/demo data
resources/views      auth, approvals, documents, emails, public pages
scripts/             dev-services.sh (MySQL + MailHog)
tests/               Unit, Feature (Auth, Workflows, Filament, Security)
```
Other docs: [DATABASE_DESIGN.md](DATABASE_DESIGN.md), [PROJECT_ARCHITECTURE.md](PROJECT_ARCHITECTURE.md), [TESTING.md](TESTING.md), [USER_GUIDE.md](USER_GUIDE.md).

## Troubleshooting
* **`Class … not found` / blank Filament page after pulling code** – `composer dump-autoload && php artisan optimize:clear`.
* **No e-mail arrives** – is MailHog running (`scripts/dev-services.sh status`)? check `MAIL_PORT=1025`; failures are recorded in the *Notifications* page and `notification_logs.error`.
* **"Please wait N seconds"** – OTP resend cooldown (off by default; set seconds in Settings). The limit of 5 codes/hour/contact still applies.
* **MySQL connection refused** – `scripts/dev-services.sh start`; port is 3308 (not 3306).
* **Tests exhaust memory** – `phpunit.xml` sets 1 GB; raise if your PHP build differs.
* **Port 8000 in use** – use `php artisan serve --port=8001` and set `APP_URL`.
* **Upload rejected** – allowed: pdf, jpg, png, webp, doc(x), ≤ 10 MB.
