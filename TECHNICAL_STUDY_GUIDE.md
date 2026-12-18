# Technical Study Guide — Property Rental Management System (PRMS)

Read this at home, top to bottom, once. Then re-read sections 9–12 and 22 (the Q&A) before the demo.
Everything here describes what the code actually does today. Where something is NOT done or only simulated, it says so (section 21) — say the same thing in the meeting.

---

## 0. The 60-second story (memorise this)

PRMS is a web application that manages the whole life of a rental: a landlord lists properties and units, a tenant applies, the landlord approves, an agreement is generated and signed, rent is paid in instalments, and later the tenancy can be renewed, amended or terminated. There are four roles — **Superadmin, Admin, Landlord, Tenant** — and nobody uses a password: every sign-in is a one-time code sent by e-mail (SMS is built but switched off for now). Every decision goes through one **approval engine**, every action is written to an **immutable audit log**, and money is handled in **integer cents** so totals always match exactly. Payments are **simulated** — no real gateway. It is built with **Laravel 13 + Filament 5 + MySQL 8** and covered by **296 automated tests**.

---

## 1. Technology stack and why

| Piece | Version | Why it is used |
|---|---|---|
| PHP | 8.4 (project requires ^8.3) | Language. Enums, readonly, typed properties. |
| Laravel | 13 | Framework: routing, Eloquent ORM, policies/gates, validation, scheduler, mail, queues, testing. |
| Filament | 5 | Admin/portal UI toolkit built on Livewire. Gives tables, forms, wizards, actions, notifications with authorization hooks, so time went into business rules. |
| Livewire | (bundled with Filament) | Server-driven reactive UI: the browser talks to PHP components; no hand-written JS app. |
| Spatie Laravel-Permission | 8 | Roles and permissions tables and helpers. |
| MySQL | 8.0 (Docker container `prms-mysql`, port 3308, database `prms`) | Relational store, InnoDB, transactions and row locks. |
| MailHog | local | Catches all outgoing e-mail so OTPs/approval mails can be read at http://localhost:8025. |
| PHPUnit | 12 | Automated tests. |
| Twilio | optional driver | Real SMS. **Not tested** (only the log driver was exercised). |

Local URLs: app `http://localhost:8001`, portal `/portal`, MailHog `http://localhost:8025`.
Services: `scripts/dev-services.sh start | stop | status` (starts MySQL container and MailHog; MailHog does not survive a reboot).

---

## 2. Repository map (where to find things)

```
app/
  Models/            One Eloquent model per table (User, Property, Unit, Rental, Instalment, Payment, Agreement, ApprovalRequest, AuditLog, ...)
  Enums/             Role, RentalType, RentalStatus, InstalmentStatus, PaymentStatus, ApprovalType, ApprovalStatus, RequestStatus, MidTermRequestType, UnitStatus, PropertyStatus, VerificationStatus ...
  Policies/          One policy per model: who may view / create / update / delete / decide
  Services/          ALL business logic (see section 3)
  Http/Controllers/  Auth/OtpAuthController (login+register), ApprovalController (secure approval page), RoleSwitchController, DocumentController (files, agreement print, receipts), PublicController (home + listings)
  Filament/
    Resources/       Screens per entity: Users, Properties, Buildings, Units, Rentals, RentalApplications, RenewalRequests, MidTermRequests, PropertySubmissions, Agreements, Instalments, Payments, ApprovalRequests, AuditLogs, NotificationLogs, AgreementTemplates
    Pages/           Dashboard, MyProfile, ManageSettings, ManagePermissions, BrowseUnits, Reports (hidden)
    Widgets/         Dashboard cards/tables per role
    Support/         Helpers: Viewer (current role checks), OnBehalf (staff acting for tenant), DecisionActions, PropertyScope, EndDateField, Ui, Links, ToolsKit
  Console/Commands/  prms:sync-rentals, prms:payment-reminders, prms:expiry-reminders, prms:expire-reservations, prms:expire-approvals, prms:create-superadmin
  Support/           Audit (writes audit logs), Money (cents arithmetic)
  Mail/              OtpMail, NotificationMail
routes/web.php       Public pages, OTP auth, approval pages, role switch, file/receipt/print routes
routes/console.php   The schedule (cron definitions)
config/prms.php      App defaults, permission catalogue, default Admin permissions
database/migrations  Schema (core tables in 2026_12_16_100001_create_core_tables)
database/seeders     Roles/permissions, settings, demo users and data
tests/               Unit, Feature/Auth, Feature/Filament, Feature/Workflows
*.md                 README, DATABASE_DESIGN (with diagrams), PROJECT_ARCHITECTURE, TESTING, USER_GUIDE, this file
```

Rule of thumb you can quote: **Filament pages are thin; the logic lives in `app/Services`; access rules live in `app/Policies`.**

---

## 3. The services (the real brain) — one line each

| Service | Responsibility |
|---|---|
| `OtpService` | Create / send / verify one-time codes. 6 digits, bcrypt-hashed, expiry, attempts, hourly cap, single use. |
| `NotificationService` | Send e-mail / SMS / in-app messages; one `notification_logs` row per delivery attempt; OTP bodies are redacted in the log. |
| `ApprovalService` | The approval engine: create requests, secure token links, decide, intervene, expire. |
| `WorkflowHandlers` | What happens after an approval is decided (turn an approved application into a rental, etc.). |
| `VerificationService` | Landlord and property verification workflow. |
| `PropertySubmissionService` | Tenant proposes a property; landlord approves; property + first unit are created. |
| `RentalApplicationService` | New Rental applications (validation, reservation, accept/reject). |
| `RentalService` | Registers **Midterm** rentals (existing tenancies) and builds rental summaries. Overlap check. |
| `RenewalService` | Renewal requests, counter-offers, creating the next rental. |
| `MidTermRequestService` + `AmendmentApplier` | Mid-term change requests and applying the signed amendment. |
| `AgreementService` | Generate agreement versions, request signatures, sign, lock. |
| `RentalLifecycleService` | Status transitions: agreement signed, deposit received, move-in, activate, expire, terminate. |
| `InstalmentCalculator` / `InstalmentService` | Build and re-plan payment schedules. |
| `PaymentService` | Simulated payments, offline (manual) payments, receipts, reminders. |
| `ExpiryReminderService` | Reminds about rentals nearing expiry. |
| `SettingsService` | Runtime settings stored in the `settings` table with config defaults. |
| `UnitBulkService` | Bulk creation of identical units (numbering, all-or-nothing). |

---

## 4. How a request flows (lifecycle)

1. Browser requests `/portal/...` (Filament) or a plain route (`/login`, `/approvals/...`).
2. Laravel middleware: session, CSRF, `auth`, and **throttle** on OTP routes.
3. Filament resource/page checks **authorization** through the model's **Policy** (`canViewAny`, `canCreate`, `update`, ...). `Gate::before` lets the Superadmin through everything except a few deliberate exceptions (cannot delete self; cannot "decide" on others' behalf without the intervention path).
4. Livewire component runs; on submit it calls a **Service** (e.g. `RentalService::registerMidterm`).
5. The service validates, opens a **DB transaction**, takes **row locks** where needed, writes data, writes an **audit log**, sends **notifications**.
6. Response goes back; Filament shows a notification.

Why this matters in the meeting: *"Hiding a button is not security. Every action is re-checked on the server by a policy, and the business rules sit in services that the tests call directly."*

---

## 5. Authentication — OTP only

**Flow (login):** choose sign-in type (Superadmin / Admin / Landlord / Tenant) → enter e-mail or mobile → code sent → enter code → signed in.

- **No passwords.** `users.password` is nullable.
- Code: 6 digits, stored only as a **bcrypt hash** (`otp_codes.code_hash`), never the code itself; also redacted in notification logs.
- **Expiry** 10 minutes, **max 5 wrong attempts**, **single use** (`consumed_at`), new code invalidates the previous one.
- **Resend cooldown:** now 0 (off). **Hourly cap:** 5 codes per contact per hour remains. All are Settings values (Superadmin → Settings).
- **Rate limits on routes:** `otp-send` = 10/min per IP and 30/hour per IP+contact; `otp-verify` = 10/min per IP+user.
- **Wrong sign-in type:** refused at the "send code" step, no code is sent, and the message does not reveal the real role. (A second check after code entry remains as a backstop.)
- Registration is **Landlord or Tenant only**. Admin/Superadmin accounts are created by staff (Users → New user) or, for the very first Superadmin, by console command `php artisan prms:create-superadmin <email>` (no password; refuses if the e-mail exists; asks to confirm if a Superadmin already exists; audited).
- Delivery failures show the reason on the page (e.g. mail server unreachable).
- **SMS is switched OFF for now** (`PRMS_SMS_ENABLED=false`, `config('prms.sms_enabled')`): login and registration accept e-mail only; a phone number can still be saved as an optional contact detail (must be unique); `User::routeFor('sms')` returns null so every notification falls back to e-mail; the profile shows e-mail notifications only. The SMS drivers (`log`, `array`, `null`, `twilio`) remain in the code and are still tested (phpunit sets the flag true; `Auth/SmsOffTest` covers the off state). Say: "SMS is built but turned off by one setting."
- **Dev SMS driver (when enabled):** `SMS_DRIVER=log` writes messages to `storage/logs/sms.log`. OTPs are never shown in production responses.

---

## 6. Roles, permissions and multi-role accounts

**Four roles (exactly):** `superadmin`, `admin`, `landlord`, `tenant` (`app/Enums/Role.php`).

**Superadmin:** every permission (via `Gate::before`), plus Settings, Admin permissions, Audit logs, and the right to create/delete Admins.
**Admin:** only the permissions Superadmin grants. Defaults are in `config/prms.php` → `admin_permissions`. The permission catalogue (22) is in `config/prms.php` → `permissions`:

`users.manage, admins.manage, landlords.manage, tenants.manage, landlords.verify, properties.manage, properties.verify, buildings.manage, units.manage, rentals.view, rentals.midterm, rentals.manage, applications.manage, renewals.manage, midterm-requests.manage, agreements.manage, payments.manage, reports.view, audit.view, settings.manage, permissions.manage, approvals.intervene`

**Landlord / Tenant:** no permissions list; policies restrict them to **their own records**.
- Landlord scope follows the chain `unit → property → owner_id`.
- Tenant scope is `rentals.tenant_id` etc.

**Multi-role accounts (one person, several roles):**
- An account may hold several roles (e.g. a tenant who is also a landlord). Staff (Admin/Superadmin) cannot be combined with Superadmin; Admin and Superadmin are mutually exclusive.
- The **acting role** is held in the session (`active_role`). It is chosen at sign-in from the picker, defaults to the highest held role, and changes via the **top-bar switcher** (`POST /switch-role/{role}`; refused with 403 if not held; audited `user.role_switched`).
- Code: `User::heldRoles()`, `activeRole()`, `actsAs()`, `isSuperadmin()/isAdmin()/isLandlord()/isTenant()` (these respect the acting role for the signed-in person), and `holdsRole()` (always checks held roles — used when checking OTHER people).
- **Self-dealing guards:** you cannot apply to your own property, name yourself as owner of a tenant-suggested property, verify your own landlord profile, or decide a request you raised yourself (except signing your own agreement).

**Admin permissions page** (Superadmin only): tick/untick permissions, save with a reason; the change is audited with removed/added lists. A removed permission hides the menu item AND the server returns 403 if the URL is typed.

**Who can create accounts / assign roles:** `UserResource::allowedRoles($actor)` — Superadmin may assign any role; an Admin may assign/remove only Landlord (needs `landlords.manage`) and Tenant (needs `tenants.manage`), so Admins can never create or change other Admins or Superadmins; a user cannot change their own roles; Superadmin cannot delete their own account.

---

## 7. Data model (short; full detail in DATABASE_DESIGN.md)

38 tables in the `prms` database. Groups:
- **People:** `users` (+ `user_profiles`, `landlord_details`, `tenant_details`), Spatie role/permission tables.
- **Property:** `properties` → `buildings` (optional) → `units`; `property_ownerships`.
- **Before a rental:** `rental_applications`, `property_submissions`.
- **The tenancy:** `rentals` → `instalments` → `payments`; `occupants`; `agreements` → `agreement_amendments`; `renewal_requests`; `mid_term_requests`.
- **Cross-cutting:** `approval_requests` (polymorphic), `attachments` (polymorphic), `audit_logs` (polymorphic), `notification_logs`, `otp_codes`, `settings`, `agreement_templates`.
- **Framework:** `sessions`, `cache`, `jobs`, ...

Key design facts:
- Money columns `DECIMAL(12,2)`; all arithmetic in **integer cents** in PHP (`App\Support\Money`).
- **Soft deletes** on history-bearing tables. Financial/legal tables use `restrict` foreign keys (cannot be deleted while referenced).
- `rentals.type` is exactly `Midterm`, `New Rental` or `Renewal`.
- **No payment-plan column.** Fixed vs Monthly is derived: monthly = `instalment_count == duration_months` (and more than 1 month).
- `property_ownerships.title_deed_number` still exists but is no longer collected (stored empty).
- Dev databases: `prms` (real dev data) and `prms_test`, `prms_test_a`, `prms_test_b` (wiped by tests — ignore).

---

## 8. Statuses (state machines)

**Rental:** (New Rental / Renewal start here:) `pending_agreement` → (both sign) `pending_start`; (Midterm starts directly at `pending_start`) → (start date reached AND deposit marked received) `active` → `expired` | `renewed` | `terminated`; `cancelled` from the early states.
The daily command `prms:sync-rentals` performs the date-driven transitions.

**Instalment:** `scheduled` → `partially_paid` → `paid`; also `waived`, `cancelled`; **overdue is derived** from due date (not stored).
**Payment:** `pending` → `succeeded` | `failed` | `refunded`.
**Approval:** `pending` → `approved` | `rejected` | `info_requested` | `counteroffered` | `expired` | `cancelled`.
**Request (application/renewal/mid-term/submission):** `submitted`, `info_requested`, `counteroffered`, `accepted`, `rejected`, `withdrawn`, `expired`, `completed`.
**Unit:** `available`, `reserved`, `occupied`, `unavailable`.
**Property:** `draft`, `pending_verification`, `verified`, `rejected`, `info_requested`, `suspended`. Only verified properties are searchable for rent.

---

## 9. The three rental workflows (+ mid-term requests)

### 9.1 New Rental (tenant finds a unit and applies)
1. Tenant (or staff on the tenant's behalf) opens *Apply for a unit*: chooses an **available unit in a verified property**, start date, **end date** (whole months, max 36), payment plan (Fixed 1–12, or Monthly), occupants, optional income (the old Employment status and Employer fields were removed), message.
2. `RentalApplicationService::submit` validates, **reserves the unit** (`units.status = reserved`, `reservation_expires_at`) and sends an approval request to the landlord.
3. Landlord decides: **accept / reject / request info**. No answer → expires; hourly `prms:expire-reservations` releases the unit.
4. Accept → a rental is created in `pending_agreement` with its instalment schedule, and an agreement (version 1) is generated.
5. Both parties sign → `pending_start` → on start date + deposit received → `active`.

### 9.2 Midterm (register an existing tenancy)
Admin-only (`rentals.midterm`). Used when the tenant is already living in the unit.
- Wizard: pick/add Property, Building, Unit (**+** creates missing ones), Tenant; start date; end date (whole months; the app checks `end = start + N months − 1 day`); annual rent; deposit; **payment plan question** (Fixed 1–12 / Monthly); schedule step.
- The schedule is generated automatically; instalments whose due date is in the past are **pre-filled as paid** on their due date. Admin can edit rows.
- `RentalService::registerMidterm` checks **overlap** inside a transaction holding a **row lock on the unit**.
- **No signing step follows.** `registerMidterm` creates the rental directly in `pending_start` with `deposit_received_at` and `move_in_confirmed_at` set to the start date, and records a version-1 agreement already `signed`, locked and hashed (the original was signed offline; an optional scan is attached, otherwise the rental is flagged `agreement_document_missing`). `RentalLifecycleService::sync` then moves it to `active` straight away if the start date has passed.

### 9.3 Renewal
- Tenant opens *Renewal* for a rental **within the renewal window** (120 days before expiry by default) with no renewal already in progress.
- Proposes start (must be after current end), end date, rent, deposit, payment plan.
- Landlord can accept / reject / request info / **counter-offer** (tenant then accepts or declines the counter).
- Accepted → a **new rental** (`type = Renewal`, `previous_rental_id` pointing to the old one) + new agreement (`parent_agreement_id` points to the previous signed agreement). Old rows are never edited apart from status `renewed`.
- A deposit higher than today's must be topped up before the renewal starts.

### 9.4 Mid-term requests (separate from the three workflows)
Types: add/remove occupant, change terms, **change rent**, **change payment plan**, **early termination**, other (staff can raise all types; the **tenant form only raises a payment-plan change** — see section 26.3).
Flow: request → landlord approval → **amendment agreement** (new version, `kind=amendment`) → both sign → `AmendmentApplier` applies the change (occupants updated; unpaid instalments rescaled for rent change; remaining balance re-planned for payment-plan change; termination handled via `RentalLifecycleService::terminate`, which is separate from normal expiry) → previous version marked `superseded` but kept intact with its hash.

### 9.5 Tenant-suggested properties
A tenant can propose a property (named landlord, unit details). If the landlord is not registered, an e-mailed invitation links them to register and review. When the landlord approves: the property and first unit are created and owned by that landlord.

### 9.6 Landlord and property verification
Landlords submit their profile; staff with `landlords.verify` approve / request info / reject. A property must have ownership details and a verified landlord before it can be submitted for verification; only verified properties are searchable.

### 9.7 Staff acting on behalf of a tenant
Admin/Superadmin can start New Rental, Renewal and Mid-term request **for a tenant** (buttons on the Rentals page). The request is exactly what the tenant would have submitted; the landlord still decides and the tenant still signs. Audit actions: `*.created_on_behalf`. A **+** beside Tenant can create a new tenant account (needs `tenants.manage`).

---

## 10. The approval engine (central idea)

Any decision that needs a person goes through `approval_requests`:

`type` ∈ landlord_verification, property_verification, new_rental, renewal, mid_term_request, agreement_signing, property_submission.

- A row stores: polymorphic **subject**, requester, **approver**, status, `token_hash` (SHA-256 of the token in the e-mailed link — the plain token is never stored), `expires_at`, decision, comment, `decided_by/at`, `intervention_reason`.
- The approver gets an e-mail/SMS with a secure link (`/approvals/t/{token}`); they must be signed in (OTP) as that person. The page (`ApprovalController`) offers Accept / Reject / Request info (and counter-offer where relevant) with a comment (required, 5+ characters, for reject and request-info).
- **Nobody approves on behalf of another:** if `actor != approver`, only Superadmin or an Admin with `approvals.intervene` may decide, and a **written reason (5+ chars)** is required; it is stored and audited. **Agreement signing can never be done on someone's behalf.**
- You cannot decide a request you raised yourself (except signing).
- **Step-up OTP on approval** is switchable (`PRMS_APPROVAL_OTP`) and currently off, because approvers are already signed in with a code.
- Hourly `prms:expire-approvals` marks stale ones `expired`. Admin can **resend** with a fresh token.
- After a decision, `WorkflowHandlers::handle` runs the follow-up (create rental, apply verification, etc.), then audit + notifications.

---

## 11. Agreements

- Generated from `agreement_templates` with placeholders; the rendered body and a **terms JSON snapshot** are stored per **version**.
- Signing = the signer confirms with their OTP-authenticated session and types their name; time, IP and typed name are recorded. **This is an acknowledgement, NOT a legally compliant e-signature** — say so.
- After the first signature the row is **locked** (`locked_at`): the model refuses to change anything except signature fields and `content_hash`; **signed agreements cannot be deleted** (`DomainException`).
- `content_hash` = SHA-256 of the content, so tampering is detectable.
- Amendments create a new version; the old one becomes `superseded` (kept). Printable view: `/agreements/{id}/print` (the link to it is hidden on the agreement screen for now, but the route still works for the parties and staff). The Document, Attachments and Amendments sections of the agreement view are hidden for everyone, and the upload action is removed.

---

## 12. Instalments and payment plans (be able to do this on a whiteboard)

**Contract total for N months** = `annual_rent × N / 12`.
**Fixed plan:** you choose `count` between 1 and 12 (not more than N). **Monthly plan:** `count = N` for any term up to the maximum duration (36). Validation rule (`InstalmentCalculator::validCount`): `count ≥ 1`, `count ≤ N`, and (`count ≤ 12` or `count == N`).

**Split:** total in cents `T`; `base = floor(T / count)`; `rem = T − base × count`; the first `rem` instalments get `base + 1 cent`, the rest `base` → the sum is **exactly** `T`.
**Dates:** instalment `i` starts at `start + floor(i × N / count)` months; its due date = its period start; the last period ends on `start + N months − 1 day`.

Worked example: annual rent 120,000, 18 months, monthly:
- total = 120,000 × 18 / 12 = **180,000**; 18 payments of **10,000**, one on the same day each month.
Fixed with 3 instalments over the same 18 months: 3 × **60,000**, due at months 0, 6, 12.

**Re-planning** (`InstalmentService::replanRemaining`): for "change payment plan" mid-term requests the unpaid instalments from the effective date are cancelled and the same balance is re-split; "monthly" = one per remaining month. **Rent change** rescales unpaid instalments only (`rescaleUnpaid`); paid ones are untouched.

**Display rule:** `planLabel` shows "Monthly (N payments)" when count == N (N>1), otherwise "N instalments" ("1 (pay in full)" for one).

---

## 13. Payments (simulated)

- `PaymentService::payNow` — tenant pays an instalment with a dummy card/bank. Wrapped in a **transaction**, **row lock on the instalment**, **idempotency key** (double-click safe; unique in DB), refuses if already settled or a payment is pending. Outcomes can be simulated (success or named failures). Generates a unique **receipt number**; failed payments leave the instalment due.
- `recordManual` — staff records an **offline** payment (cash / bank transfer / cheque) with a reason; receipt issued; audited. `setInstalmentStatus` for waive/cancel with a reason.
- **No real money, no card data** is handled or stored. A real gateway would be an adapter behind `payNow`.
- Receipts: `/payments/{id}/receipt`, visible only to the paying tenant, the landlord of that rental, and staff. The tenant reaches it from the confirmation shown right after a successful payment; the **Receipt buttons on the Payments list and the tenant Dashboard were removed**.
- Reminders: `prms:payment-reminders` at 08:00 daily, using days from the setting `payment_reminder_days` (default 7,3,1 before due).

---

## 14. Notifications

- `NotificationService::notify` picks channels from the user's preference (email / SMS / both) and verified contact points; creates a `notification_logs` row per attempt with status `queued/sent/failed` and the error, if any.
- E-mail goes to MailHog in development. SMS via `SmsManager`: drivers `log` (default dev), `array` (tests), `null`, `twilio` (untested).
- OTP bodies are **redacted** in logs.
- The in-app inbox (`/portal/notifications`) still exists, but the **bell is hidden** (set `PRMS_SHOW_NOTIFICATIONS=true` to show it).

---

## 15. Audit log

- `App\Support\Audit::log(action, subject, old, new, reason, actor)` writes to `audit_logs`: user, action, polymorphic subject, old/new values (JSON), reason, IP, user-agent, timestamp.
- **Immutable:** the model refuses update and delete. Used both as a compliance trail and as record history.
- Examples: `user.role_assigned`, `user.role_switched`, `payment.succeeded`, `landlord.verification_decided`, `units.bulk_created`, `rental_application.created_on_behalf`, `permissions.changed`.
- Superadmin (and Admin with `audit.view`) read it under **Audit logs**; there are no edit/delete buttons.

---

## 16. Scheduler (cron) — `routes/console.php`

| Command | When | Does |
|---|---|---|
| `prms:sync-rentals` | daily 00:10 | Date-driven status changes (pending_start → active, active → expired ...). |
| `prms:payment-reminders` | daily 08:00 | Reminders before due dates. |
| `prms:expiry-reminders` | daily 08:05 | Reminders before rentals expire (default 30, 15, 7, 1 days). |
| `prms:expire-reservations` | hourly | Release units whose reservation lapsed. |
| `prms:expire-approvals` | hourly | Mark stale approvals expired. |
| `prms:create-superadmin` | manual | Create the first Superadmin (no password). |

In production this needs one cron entry running `php artisan schedule:run` every minute. Locally the commands can be run by hand.

---

## 17. Concurrency, integrity and safety nets

- **No double booking:** unit row lock + overlap query `[start_date, COALESCE(LEAST(end_date, termination_effective_date), end_date)]` across non-cancelled rentals, inside one transaction.
- **Idempotent payments** (unique key) and **locked instalment** during payment.
- **All-or-nothing bulk units:** if any unit number already exists, none are created.
- **Immutable** audit logs and locked agreements.
- **Uniqueness:** user e-mail/phone, unit number per property/building, payment reference / receipt number / idempotency key, approval token hash, agreement reference.
- **Reservation timeouts** and **approval expiry** prevent dead locks of units or workflows.
- Tests include concurrent execution scripts (`tests/Feature/Workflows/ConcurrencyTest.php`).

---

## 18. Filament conventions in this codebase (useful if asked "how is the UI built")

- One panel, `portal`, at `/portal`, shared by all roles; menus and actions are shown by **policy and permission checks** (`Viewer`, `ToolsKit::can`).
- Forms/Wizards: Midterm registration is a wizard (`CreateRental`); end dates use `EndDateField` (calculates months into a hidden `duration_months`).
- `OnBehalf` support class makes the on-behalf forms for staff.
- `DecisionActions` builds the verify / request-info / reject buttons shown only when allowed.
- "Create & create another" is disabled globally; the Superadmin top bar shows role switcher (multi-role only), account menu (Name / Email / Role) with "My profile", "Switch to …", "Sign out".
- **Hidden for now:** Reports page (`shouldRegisterNavigation` false) and the notification bell. Pages/permissions still exist.

---

## 19. Security model — threats and answers

| Threat | Mitigation |
|---|---|
| Stolen/guessed login | No passwords; OTP hashed, expiring, 5 attempts, rate-limited. |
| Brute-forcing codes | Attempt limit, throttles per IP and per contact, hourly cap. |
| Account enumeration | Login send step responds the same for unknown contacts (except the wrong-sign-in-type refusal, which is generic). |
| Horizontal access (tenant reads another tenant's data) | Policies + query scoping; typing another record's URL returns 404/403 (tested). |
| Privilege escalation | Role assignment limited by `allowedRoles`; users cannot change their own roles; admin permissions only changeable by Superadmin. |
| UI-only restrictions | Every action re-authorized server-side; tests hit URLs directly. |
| Approving for someone else | Only intervention path, with written reason, audited; signing never delegable. |
| Tampering with history | Immutable audit; locked, hashed agreements; restrict FKs. |
| File exposure | Attachments on a **private disk**, served through an authorized route (`/attachments/{id}`). |
| Token theft from e-mail link | Only a SHA-256 hash is stored; link also requires the signed-in correct person. |
| Double payment | Idempotency key + row lock + status checks. |

---

## 20. Testing

- **296 tests, 2242 assertions, all passed** on the last full run (about 2–2.5 minutes). Run with `vendor/bin/phpunit` (use `--filter` or a path for one file).
- Layout: `tests/Unit` (calculators), `tests/Feature/Auth` (OTP, multi-role), `tests/Feature/Filament` (screens, access matrix, staff tools, resources), `tests/Feature/Workflows` (New Rental, Midterm, Renewal, Mid-term requests, payments, approvals, concurrency, date boundaries), `SecurityAndRolesTest`.
- Tests use dedicated databases (`prms_test*`) and never touch dev data.
- Honest scope: PHPUnit/Livewire tests, not a real-browser automation suite. An earlier manual browser pass covered the main tenant/landlord/admin flows; the newest features (bulk units, on-behalf, Fixed/Monthly, end-date forms, role switcher, tenant "+") are covered by tests and should be clicked through once before the demo.

---

## 21. Honest limitations (say these yourself, calmly)

1. Payments are **simulated**; no gateway, no card handling.
2. **SMS is switched off for now**; when enabled only the log driver was exercised, the Twilio driver is untested.
3. **Signatures** are OTP + typed-name acknowledgements, not legally compliant e-signatures; agreement wording needs legal review.
4. No reminder/expiry for landlord **invitations** never acted on.
5. Not production-hardened: no load testing, backups, monitoring, or hosting setup; needs real SMTP/SMS, HTTPS, a queue worker if mail is queued, and the scheduler cron.
6. Reports page and notification bell are hidden for now.
7. The unused column `title_deed_number` remains (stored empty); dropping it needs a migration.
8. Browser-level verification of the newest screens is still pending.

If asked "production-ready?": *"It is a complete, tested working prototype of the workflows. Going live needs real payment and SMS providers, hosting/backups, and a legal review of the agreement text."*

---

## 22. Likely questions and good answers

**Architecture**
1. *Why Laravel + Filament?* Mature, testable framework; Filament gives secure, consistent admin UI quickly so effort went into rules, not CRUD plumbing.
2. *Where is the business logic?* In `app/Services`, not in controllers or UI classes; policies hold access rules.
3. *How do roles work?* Spatie roles/permissions, four roles; Superadmin bypass through `Gate::before`; Admin permissions configurable; landlords/tenants scoped by ownership.
4. *Can one person have two roles?* Yes; they act as one at a time (session `active_role`), switchable; checks on other people use held roles.
5. *Why a single approval engine?* One place for expiry, tokens, intervention and audit — every workflow reuses it.

**Security**
6. *How do you secure login without passwords?* OTP with hash, expiry, attempts, hourly cap, throttles, single use.
7. *What if someone has the approval link?* They also must be signed in as that approver; the DB only stores a hash of the token.
8. *Can an admin approve for a landlord?* Only with `approvals.intervene`, with a written reason; it's audited; signatures can never be delegated.
9. *Can data be altered afterwards?* Audit logs and signed agreements are immutable; financial FKs restrict deletes.
10. *How are files protected?* Private disk + authorised route.

**Data and money**
11. *Why cents?* Avoids float rounding; leftover cents go to the earliest instalments so totals always match.
12. *Fixed vs Monthly?* Fixed 1–12 payments; Monthly one per month for any term; derived from count == months; no extra column.
13. *How do you prevent double booking?* Transaction + row lock on the unit + overlap query on date ranges including early termination.
14. *What happens on a rent change mid-term?* Only unpaid instalments from the effective date are rescaled; a signed amendment version is created.
15. *Why no migration for monthly?* It is derivable from existing columns; avoids a schema change and keeps old data valid.

**Operations**
16. *How do you run it?* `scripts/dev-services.sh start`, then `php artisan serve --port=8001`; MailHog on 8025.
17. *What runs in the background?* Five scheduled commands (section 16).
18. *How would you deploy it?* PHP-FPM + web server, MySQL, real SMTP/SMS, HTTPS, queue worker, cron for the scheduler, backups.
19. *How is it tested?* 296 PHPUnit tests incl. access matrix, concurrency and date boundaries.
20. *What would you do next?* Real gateway adapter, legal e-signature provider, reporting, browser E2E suite, production hardening.

**Tricky**
21. *"Prove the tests ran."* Run `vendor/bin/phpunit` live (≈2 min) or a single file with `--filter`.
22. *"What if the landlord never answers?"* Approval expires (default 7 days); reservation released (default 48 h).
23. *"What if the OTP mail never arrives?"* The page shows the reason; resend (no wait; 5/hour cap); SMS alternative.
24. *"Why can't I see Reports?"* Intentionally hidden for now; one line to restore.
25. *"Is the e-signature legal?"* No; acknowledgement only; needs a certified provider for legal weight.
26. *"What stops a tenant seeing another tenant's payments?"* Payment/Instalment/Rental policies + scoped queries; tested with cross-user URL access.
27. *"Who can delete users?"* Per policy; nobody can delete themselves; users with history are soft-deleted.
28. *"What about timezones/dates?"* Dates are stored as DATE; whole-month rule `end = start + N months − 1 day` with no-overflow month addition (e.g. 31 Jan + 1 month → 28/29 Feb).

---

## 23. Numbers and defaults to remember

| Item | Value |
|---|---|
| OTP length / expiry / attempts | 6 digits / 10 min / 5 |
| Resend wait | 0 s (setting); hourly cap 5 per contact |
| Route throttles | send: 10/min per IP, 30/h per IP+contact; verify: 10/min |
| Approval expiry | 7 days |
| Reservation | 48 hours |
| Payment reminders | 7, 3, 1 days before due |
| Expiry reminders | 30, 15, 7, 1 days before end |
| Renewal window | 120 days before end |
| Max duration | 36 months |
| Fixed instalments | 1–12; Monthly = one per month |
| Currency | AED (setting) |
| Permissions / roles | 22 / 4 |
| Tables | 38 per database |
| Tests | 296 tests / 2242 assertions |

---

## 24. Glossary

- **OTP** one-time password code. **RBAC** role-based access control. **Policy** Laravel class deciding who may do what to a model. **Gate::before** global check run before every policy.
- **Filament** admin UI toolkit; **Livewire** PHP-driven reactive components. **Resource** a Filament entity screen set. **Wizard** multi-step form.
- **Midterm** registering an already-running tenancy. **New Rental** a tenancy created from an application. **Renewal** a follow-on tenancy.
- **Amendment** a new agreement version created by a mid-term change. **Superseded** replaced by a newer agreement version but kept.
- **Idempotency key** a unique token that makes a repeated request safe. **Row lock** `SELECT ... FOR UPDATE` that stops concurrent writers on the same row.
- **Soft delete** `deleted_at` instead of removing the row. **Polymorphic** a relation that can point at different tables.

---

## 25. Suggested study plan (about 2 hours)

1. 15 min — sections 0, 1, 2 (say the 60-second story out loud).
2. 20 min — sections 5, 6, 10 (auth, roles, approvals — your manager's likeliest topics).
3. 25 min — sections 9, 12, 13 (workflows and money; redo the worked example on paper).
4. 15 min — sections 11, 15, 16, 17 (agreements, audit, scheduler, integrity).
5. 20 min — section 22 (answer each question aloud without reading).
6. 15 min — sections 19, 20, 21 (security table, tests, limitations).
7. 10 min — click through the demo once: tenant apply → landlord approve (MailHog link) → admin Midterm with Monthly plan → Superadmin permissions + audit log.

Before the demo: start services, check MailHog opens, decide whether to reset data (`php artisan migrate:fresh --seed` erases dev data — only if you are happy to lose it), and clear OTP limits if needed (`php artisan tinker --execute 'DB::table("otp_codes")->delete();'`).

Demo accounts (code arrives in MailHog): `superadmin@prms.test`, `admin@prms.test`, `landlord1@prms.test`, `tenant1@prms.test`.

---

## 26. Changes made on the final pre-demo day (current behaviour)

Everything below is how the screens behave **now**. Use it to answer "why is X missing?".

### 26.1 Property types
- Offered everywhere (tenant Add a property, staff property form, Units add-property modal, Midterm wizard, Search filter): **Apartment, Villa, Townhouse** (`PropertyType::residentialOptions()`).
- The other enum cases (Studio, Penthouse, Office, Shop, Warehouse) stay in code only so old records still load. Studio and Penthouse describe a unit, not a whole property.

### 26.2 Table filters kept (all others were removed)
| List | Filters |
|---|---|
| Users | Role, Status |
| Instalments | Status, Overdue only |
| Units | Property, Status |
| Properties | Status |
| Rentals | Type, Status |
| Payments | Status |
| Audit log | Action, Date range |
| Notifications | Unread only |
| Search properties (tenant) | City, Property type, Bedrooms, Annual rent range |
| Approvals | Type, Status |
| Applications, Renewals, Mid-term requests, Property submissions, Agreements | Status |
| Agreement templates | Type |

Not yet decided: whether to drop the "Unavailable" unit status option, and whether the Agreements Status filter should offer fewer than five statuses.

### 26.3 Tenant mid-term request form
Fields, in order: **Rental** (free-text box), **Start date of rental**, **End date of rental**, **Payment** (Fixed or Monthly; Fixed shows a 1–12 instalment count), **Details (optional)**, Submit.
- Above the Fixed/Monthly choice the form shows **Amount paid so far**, **Remaining amount** and a **Month-wise payments** list, for reference.
- The question reads "How did you pay the rental amount?".
- Rental text is matched by `MidTermRequestResource::matchRental()` against the tenant's **own** rentals only; no match falls back to the current rental. No rental at all: "No rental was found for this tenant."
- The service still refuses a request against an inactive or expired rental, and still checks the dates fall inside the rental. Monthly is stored as `new_instalment_count = 'monthly'`; the end date is stored in the JSON payload; blank details become "Payment plan change requested.".
- The list keeps only the Status filter.

### 26.4 What the Tenant no longer sees
- SMS everywhere (e-mail only); the 36-second resend wait; the notification bell; Reports.
- Dashboard and Payments Receipt buttons; "Resend notification" on approvals (policy `resend` excludes tenants).
- Add a property: Title deed number, non-home property types.
- Rental application: Employment status and Employer.
- Mid-term request: Type, Title, Supporting documents, Effective date, Duration dropdown.
- Search filters: Bathrooms, Furnishing, Available by.
- Agreement view: Document, Attachments, Amendments sections.

### 26.5 Requirements received but NOT yet built (confirm before the demo)
1. E-mailed links that are role-specific: open the login page with the role pre-selected and locked, and ask to log out if another account is signed in.
2. Duplicate-property check on name + type + Emirate (no check exists today).
3. Emirate as a dropdown everywhere; stricter letters/numbers/special-character validation on forms.
4. Landlord approval accept/decline on the same page as the detail view; landlord dashboard counts to be re-checked.
5. Tenant landlord choice: dropdown **or** typed name, never both active.
6. Property verification: landlord approves and uploads a document, then Admin reviews it.
7. Remove "building" and keep Property + Unit (needs a migration; touches ~20 files; needs explicit approval).
8. Conflict to resolve: "keep agreement and receipt everywhere required" versus the removals in 26.4.

### 26.6 Git
The project has local commits only (last: `0dbdcfa`); the working tree has many uncommitted changes and there is no remote. Nothing has been committed or pushed since you asked to keep the project local.

