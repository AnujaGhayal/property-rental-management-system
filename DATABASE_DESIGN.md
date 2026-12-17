# Database design

MySQL 8, InnoDB, utf8mb4. All money is `DECIMAL(12,2)` (AED by default, configurable); all calculations are done in integer cents in PHP.
All timestamps are `TIMESTAMP`/`DATE`. Soft deletes are used on records that carry history (users, properties, buildings, units, rentals, agreements, applications, requests, occupants).
Migrations: `database/migrations/` (`0001_01_01_000000_create_users_table` for users/sessions, `2026_12_16_062342_create_permission_tables` for roles & permissions, `2026_12_16_100001_create_core_tables` for everything else).

## Entity overview

```
users ─┬─ user_profiles (1:1)            roles / permissions (spatie, 4 roles)
       ├─ landlord_details (1:1)  ── verification_status, verified_by
       ├─ tenant_details (1:1)
       └─ properties (owner_id = landlord)
              ├─ property_ownerships (title deed, share %)
              ├─ buildings
              └─ units (property_id, building_id?)            attachments (polymorphic: images/documents/agreements…)
                    ├─ rental_applications (tenant_id, landlord_id)  ──▶ rentals (application_id)
                    └─ rentals (type: Midterm | New Rental | Renewal)
                          ├─ previous_rental_id ─▶ rentals            (renewal chain)
                          ├─ agreements (version, parent_agreement_id, kind: original|renewal|amendment)
                          │     └─ agreement_amendments ◀─ mid_term_requests
                          ├─ instalments ── payments (dummy)
                          ├─ occupants
                          ├─ renewal_requests (new_rental_id)
                          └─ mid_term_requests
approval_requests (polymorphic subject) · notification_logs · audit_logs (polymorphic) · otp_codes · settings · agreement_templates
```

## Tables

| Table | Purpose / key columns |
|---|---|
| `users` | `email`, `phone` (both nullable + unique, at least one required), `email_verified_at`, `phone_verified_at`, `status` (active/suspended), `notification_preference` (email/sms/both), `password` **nullable** (OTP-only login), soft deletes |
| `roles`, `permissions`, `model_has_roles`, `role_has_permissions`, `model_has_permissions` | Spatie Permission. Exactly four roles: `superadmin`, `admin`, `landlord`, `tenant`. The permission catalogue lives in `config/prms.php`. |
| `otp_codes` | `identifier` (email / E.164 phone), `channel`, `purpose` (register/login/approval), **`code_hash`** (bcrypt – never the code), `attempts`/`max_attempts`, `expires_at`, `consumed_at` (single use), `last_sent_at`, `approval_id` (binds step-up codes to one approval) |
| `user_profiles` | DOB, gender, nationality, ID type/number/expiry, address, city, country, emergency contact |
| `landlord_details` | ownership type (individual/company), company name, trade licence (+expiry), tax no., IBAN/bank, `verification_status` (pending/verified/rejected/info_requested), `verified_by/at`, notes |
| `tenant_details` | occupation, employer, monthly income, household size, current address, pets, history notes |
| `properties` | `owner_id`→users (landlord), name, `type`, description, address/area/city/emirate/country/postal, lat/long, year built, amenities (json), **`status`** (draft/pending_verification/verified/rejected/info_requested/suspended), verification notes/by/at. Index `(city,status)` |
| `property_ownerships` | property, owner, ownership type, **title deed number**, share %, acquired on, signatory. Unique `(property_id, owner_id)` |
| `buildings` | property, name (unique per property), code, floors, total units, parking, elevator |
| `units` | property, building (nullable), unit number, floor, bedrooms, bathrooms, area, furnishing, **annual_rent**, security_deposit, available_from, **status** (available/reserved/occupied/unavailable). Unique `(property_id, building_id, unit_number)` |
| `attachments` | polymorphic `attachable` + `collection`, private-disk `path`, original name, mime, size, uploader |
| `rental_applications` | **New Rental** applications: unit, tenant, landlord, desired start, duration, instalment count, occupants, employment/income, message, `status`, **`reservation_expires_at`**, info request/response, decision data, `rental_id` once accepted |
| `rentals` | one row per tenancy record. **`type`** ∈ `Midterm`, `New Rental`, `Renewal` (exact strings). unit/property/landlord/tenant, `previous_rental_id` (renewal link), `application_id`, `status`, `original_start_date`, `start_date`, `end_date`, `duration_months`, `annual_rent`, `security_deposit`, `instalment_count`, `agreement_document_missing`, `deposit_received_at`, `move_in_confirmed_at`, `activated_at`, termination fields. Index `(unit_id,start_date,end_date)` for overlap checks |
| `agreement_templates` | template body with `{{placeholders}}`, type, default flag |
| `agreements` | `rental_id`, **`version`**, `parent_agreement_id` (previous version / previous rental's agreement), `kind`, `status` (draft/pending_signatures/signed/superseded/void), rendered `body`, `terms` (JSON snapshot), dates, tenant/landlord signature (time, IP, typed name), **`content_hash`** (SHA-256), **`locked_at`**. Locked rows are immutable (enforced in the model). |
| `agreement_amendments` | base agreement, resulting agreement version, originating `mid_term_request_id`, type, effective date, summary, changes (JSON) |
| `renewal_requests` | rental, tenant, landlord, proposed start/end/rent/deposit/instalments, counter-offer columns, status, decision data, `new_rental_id` |
| `mid_term_requests` | rental, tenant, landlord, `type` (add/remove occupant, change terms/rent/payment plan, early termination, other), `effective_date`, details, `payload` (JSON), status, `amendment_agreement_id` |
| `property_submissions` | tenant-proposed property + first unit: tenant, named landlord, property/unit fields, title deed no., relationship, status, landlord's decision message, `property_id` once approved |
| `occupants` | rental, name, relationship, DOB, nationality, ID, contact, moved in/out |
| `instalments` | rental, optional agreement, sequence, **period_start/period_end**, **due_date**, **amount**, `paid_amount`, `status` (scheduled/partially_paid/paid/waived/cancelled; *overdue is derived* from due date), `paid_at`, reminder bookkeeping. Amounts may be unequal. A "Monthly" plan is simply one instalment per month of the term (no separate column). |
| `payments` | **dummy payments**: instalment, rental, payer, `reference` (unique), `idempotency_key` (unique), amount, currency, method (dummy_card/dummy_bank/manual), `status` (pending/succeeded/failed/refunded), failure reason, unique `receipt_number`, `recorded_by` for manual entries |
| `approval_requests` | polymorphic subject, `type`, requester, **approver**, `status` (pending/approved/rejected/info_requested/expired/cancelled/counteroffered), `token_hash` (SHA-256 of the emailed link token), `expires_at`, decision, comment, `decided_by/at`, `intervention_reason` |
| `notification_logs` | one row per delivery attempt: user, approval, type, channel (email/sms/in_app), destination, subject/body (OTP bodies are redacted), url, status (queued/sent/failed), error, `read_at` |
| `audit_logs` | user, action, polymorphic subject, old/new values (JSON), reason, IP, UA, `created_at`. Immutable (model refuses update/delete). Doubles as record history (e.g. property history). |
| `settings` | key → JSON value (currency, OTP limits, reservation hours, reminder days…) |
| `sessions`, `cache`, `jobs`… | framework tables |

## Important relationships and rules

* **Ownership**: `units.property_id → properties.owner_id`. Every landlord query is scoped by that chain; policies re-check it.
* **Renewal chain**: `rentals.previous_rental_id` links a Renewal to the rental it extends; `agreements.parent_agreement_id` links the new agreement to the previous signed one. Previous rows are never edited (apart from their lifecycle status becoming `renewed`).
* **Amendments**: a Mid-term Request creates `agreement_amendments` + a *new* agreement version (`kind=amendment`, `parent_agreement_id` = the signed version). After both parties sign, the parent becomes `superseded` (still stored, signed, hash intact).
* **Overlap protection**: `Rental::scopeOverlapping()` compares `[start_date, COALESCE(LEAST(end_date, termination_effective_date), end_date)]` for the same unit across all non-cancelled rentals; it is evaluated inside a transaction holding a row lock on the unit.
* **Reservation**: `units.status=reserved` + `rental_applications.reservation_expires_at`; released by `prms:expire-reservations`.
* **Uniqueness**: user email/phone, unit number per property/building, payment reference/receipt number/idempotency key, approval token hash, agreement reference.
* **Foreign keys** use `restrict` for financial/legal history (rentals, agreements, instalments) and `cascade`/`null on delete` for dependent profile/detail/log data.
