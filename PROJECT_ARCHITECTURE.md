# Project architecture

## Stack
Laravel 13 (PHP 8.4) · MySQL 8 · Filament 5 (single panel `portal`) · Spatie Laravel-Permission · PHPUnit 12 · MailHog (local SMTP) · no build step required (auth pages use inline CSS; Filament ships its own assets).

## Layering

```
HTTP / Filament UI ──▶ Policies (authorisation) ──▶ Services (all business rules, transactions, locking) ──▶ Eloquent models ──▶ MySQL
                                                       └─▶ NotificationService ─▶ Mail (SMTP/MailHog) | SmsManager ─▶ log | twilio | array
                                                       └─▶ Audit::log()  (every important action)
```

* **`app/Services`** is the single source of truth for rules. UI code never writes status columns; it calls a service.
  * `OtpService` – OTP issue/verify, hashing, expiry, attempt limits, cooldown, hourly cap.
  * `ApprovalService` + `WorkflowHandlers` – generic approval engine (approver identity, OTP step-up, expiry, intervention with reason, audit), routes decisions to domain services.
  * `RentalApplicationService` (New Rental), `RentalService` (Midterm registration + summary), `RenewalService`, `MidTermRequestService`, `AmendmentApplier`.
  * `AgreementService` (templates, versions, signing), `RentalLifecycleService` (date/condition driven status), `InstalmentCalculator`/`InstalmentService`/`MidtermCalculator`, `PaymentService` (dummy payments), `VerificationService` (landlord & property verification), `NotificationService`, `ExpiryReminderService`, `AttachmentService`, `SettingsService`.
* **`app/Policies`** – one per model; Superadmin passes `Gate::before` (except the `decide` ability), Admin is permission-based, Landlord/Tenant are ownership-based.
* **`app/Http/Controllers`** – OTP auth (`Auth/OtpAuthController`), secure approval page (`ApprovalController`), private document delivery (`DocumentController`), public listings.
* **`app/Filament`** – role-scoped resources, pages and widgets (see USER_GUIDE.md).
* **`app/Console/Commands`** + `routes/console.php` – scheduler: `prms:sync-rentals`, `prms:payment-reminders`, `prms:expiry-reminders`, `prms:expire-reservations`, `prms:expire-approvals`.

## Roles & access
Exactly four roles (`App\Enums\Role`); one account may hold several of them (e.g. Tenant + Landlord). The role being used is the **acting role** (`User::activeRole()`, stored in the session as `active_role` at sign-in and changed by `RoleSwitchController`); `isTenant()/isLandlord()/isAdmin()/isSuperadmin()` answer for the acting role when asked about the signed-in user and for all held roles when asked about anybody else (`holdsRole()` always checks held roles). Self-dealing is blocked in the services (own property, own request, own landlord verification). Superadmin: everything (interventions need a reason and are audited). Admin: permission set stored in the `admin` role (editable by Superadmin on the *Permissions* page; defaults in `config/prms.php`). Landlord: own properties/units/rentals only. Tenant: own applications/rentals/agreements/payments only. Checks exist in three places: Filament query scoping, policies, and service methods (e.g. `PaymentService::payNow` re-verifies the payer).

## OTP authentication
No passwords. Registration and login both end in an OTP check (`OtpAuthController`). Codes: 6 digits, bcrypt-hashed, 10-minute expiry (setting), 5 attempts, single use, 60 s resend cooldown, 5 codes/hour/identifier, plus route throttles. Successful verification marks the contact verified. Sessions are regenerated on login, invalidated on logout. Login never reveals whether an account exists.

## Approval flow
`ApprovalService::request()` stores an `approval_requests` row (token stored only as SHA-256) and notifies the approver (e-mail + in-app; SMS only if enabled) with a link to `/approvals/t/{token}`. The page requires login; the approver asks for an OTP (purpose `approval`, bound to that approval id), enters it with the decision and comment. `decide()` re-checks identity, expiry, status, comment rules and OTP inside a transaction, then calls the domain handler. Admin/Superadmin can *intervene* with a mandatory reason (never for agreement signing). Verification requests go to every Admin; the first decision cancels the siblings.

## Workflows
* **Midterm** (registration of an existing contract): `RentalService::registerMidterm` – derives landlord/property/building from the unit, validates whole-month dates, explicit schedule vs agreed total, overlap/duplicate, imports paid history as payments, stores a locked agreement record (flagged if the document is missing).
* **New Rental**: apply (row-locked, reserves unit) → landlord approval → rental + schedule + agreement → both parties sign through the approval page → deposit + start date activate the rental.
* **Renewal**: tenant request → approve / reject / info / counter-offer → *new* linked rental + renewal agreement (parent = previous agreement) → signatures. Previous rental/agreement untouched.
* **Mid-term Request**: validated against rental status/dates at submission *and* approval → amendment agreement version → signatures → `AmendmentApplier` applies occupant/rent/plan/termination changes; parent version becomes `superseded`.
* **Property submission** (tenant-proposed property): `PropertySubmissionService` – landlord approval via the standard approval page; approval creates Property + ownership + unit under the landlord (status `pending_verification`, then normal admin verification); both outcomes notify the tenant with the landlord's message.
* **Payments**: instalments: Fixed plan 1–12, or Monthly plan = one per month for any term (`InstalmentCalculator::validCount/countFor/planLabel`; monthly is derived from count == months, no extra column); `PaymentService::payNow` simulates success/failure with locking, idempotency key and receipts. A real gateway would be added as an adapter behind `PaymentService::payNow` (nothing real is implemented).

## Files
Private disk (`storage/app/private/uploads`), never web-served. `GET /attachments/{id}` authorises through `AttachmentPolicy`, which delegates to the policy of the owning record. Uploads are restricted by type/size in the forms.

## Extensibility notes / honest limits
* **SMS is switched off** (`PRMS_SMS_ENABLED=false`, `config('prms.sms_enabled')`): login/registration use e-mail only, `User::routeFor('sms')` returns null so notifications fall back to e-mail, the profile offers e-mail only; the phone number stays as an optional contact detail. All SMS code remains for re-enabling.
* Real SMS: `TwilioSmsDriver` is implemented but untested against the live service (no credentials here). Select with `SMS_DRIVER=twilio`.
* No real payment gateway, no certified e-signature provider (signature = recorded acknowledgement + OTP; the UI says so).
* Queues run synchronously (`QUEUE_CONNECTION=sync`); switch to a worker for production mail volume.
