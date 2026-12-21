# Testing

PHPUnit 12 against a real MySQL database (`prms_test`, created by `scripts/dev-services.sh`). Run: `vendor/bin/phpunit` (≈2 min). Time is frozen with `Carbon::setTestNow()` for date-boundary tests.

## Suites
| Area | Files | What is proven |
|---|---|---|
| Calculators | `tests/Unit/InstalmentCalculatorTest`, `MidtermCalculatorTest` | 1/2/3/4/6/12 instalments, exact cents, unequal schedules, validation, elapsed/remaining/outstanding/paid-through, date boundaries |
| Authentication | `tests/Feature/Auth/OtpAuthTest` | e-mail & SMS registration, OTP delivery, hashing, wrong/expired/used codes, attempt lock, resend cooldown & hourly cap, login/logout, no account enumeration, suspended users, session regeneration, throttling, role self-registration blocked |
| Roles & security | `tests/Feature/SecurityAndRolesTest` | exactly four roles, Superadmin/Admin/Landlord/Tenant policy matrix, Admin cannot manage Admin/Superadmin, revocable admin permissions, immutable signed agreements/audit logs, private file access, receipt/agreement/approval page authorisation, CSRF token, XSS escaping, public listing visibility |
| Midterm | `Workflows/MidtermRegistrationTest` | registration, actual-schedule payments, history import, missing document flag, validation matrix, overlap & duplicate prevention, back-to-back periods, permissions |
| New Rental | `Workflows/NewRentalTest`, `ConcurrencyTest` | submission, validation, reservation, competing & stale-instance applications, **real 4-process race (exactly one winner)**, accept/reject/request-info, expiry, agreement + signatures + activation |
| Renewal | `Workflows/RenewalTest` | submission rules, window, approval → linked rental + agreement, history preserved, counter-offer accept/decline, deposit top-up, activation & `renewed` |
| Mid-term Requests | `Workflows/MidTermRequestTest` | per-type validation, expired/inactive rental refusal, re-validation at approval, amendment versions, occupant/rent/plan/termination application, audit |
| Payments | `Workflows/PaymentTest` | success/failure simulation, duplicate & idempotency, authorisation, balances/overdue, receipts, manual recording, waiving, reminders |
| SMS switched off | `Auth/SmsOffTest` | login/register e-mail only, phone cannot sign in, phone kept as contact detail (unique), notifications fall back to e-mail, profile offers e-mail only. (The rest of the suite runs with `PRMS_SMS_ENABLED=true` in phpunit.xml so the SMS code stays tested.) |
| Approvals & notifications | `Workflows/ApprovalAndNotificationTest` | e-mail/SMS drivers, delivery status & resend, OTP step-up, nobody approves for another, expiry, resend, interventions with reason, signing can't be delegated, landlord/property verification |
| Date boundaries | `Workflows/DateBoundaryTest` | before start, start date, during, 30/15/7/1 days before expiry (reminders fire exactly then), expiry date (inclusive), after expiry |
| Multi-role accounts | `Auth/MultiRoleTest` | sign in as a chosen role, switching (audited), cannot switch to a role not held, staff acting as tenant lose staff powers, self-dealing blocked, self-service role add |
| Staff tooling | `Filament/StaffToolsTest` | bulk unit creation (70 + 30, all-or-nothing), requests raised on behalf of a tenant, Midterm wizard pre-fills past instalments as paid, first-Superadmin command, bell/menu, removed photo/images UI |
| Filament UI | `tests/Feature/Filament/*` | every resource/page per role, role scoping, forms & actions (Midterm wizard, Pay Now, counter-offer, verification, settings/permissions), 403/404 for other roles |

## Result of the last full run
`vendor/bin/phpunit` → **296 tests, 2242 assertions, all passed** (about 126 s).

## Manual end-to-end checks performed (live server, real MailHog)
* OTP e-mail arrives in MailHog; login completes for all four roles; role-restricted URLs return 403 for other roles.
* SMS OTP/notification text lands in `storage/logs/sms.log`.

## Not covered
File-upload form fields are covered only at the service/policy level (not through browser uploads); Twilio against the live API; real browsers/JS (no browser-driven tests).
