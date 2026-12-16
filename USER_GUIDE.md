# User guide

Open the app, choose **Sign in** or **Register**. There are no passwords: every sign-in uses a 6-digit one-time code sent to your e-mail or mobile (valid 10 minutes, 5 attempts, resend after 60 s). Locally, e-mails are in MailHog (http://localhost:8025) and SMS text is in `storage/logs/sms.log`.

After signing in you land on the **portal** (`/portal`). Menus and dashboards depend on your role; anything you cannot use is hidden *and* blocked on the server.

## Everyone
* **My profile** – personal details, role-specific details, notification preference (e-mail / SMS / both; SMS needs a verified mobile). 
* **Notifications** – your in-app inbox; staff also see delivery status (sent / failed) and can resend failures.
* **Approvals** – requests waiting for you. *Review & decide* opens the secure page: press **Send me a code**, enter the code, choose Accept / Reject / Request more information, add a comment (required for reject/more info) and submit. Nobody can decide for you; admins can intervene only with a written reason, which is audited.

## Tenant
1. **Search properties** – only available units of verified properties. Filter by city, type, bedrooms, bathrooms, furnishing, rent, availability. *Apply*.
1b. **Add a property** – tenants can propose a property (e.g. one they manage for an owner): *Add a property* (also one of two cards at the top of your dashboard, next to *Search for a property*) → type the landlord (owner) name — or optionally pick a registered landlord from the list; if the owner isn't registered, enter their email: they are emailed an invitation to register as a landlord with that address and are then asked to accept or decline — enter property, title deed and one unit. The approver opens the approval link and sees clear **Accept** / **Decline** buttons under the details. If they **accept** (message optional) the property is added under their account and is live in the listings straight away (no admin step); if they **decline** (message required) nothing is added. You are notified of the outcome either way, including the landlord's message.
2. **Apply (New Rental)** – start date, duration, number of instalments (1–12, schedule preview is calculated), occupants, employment/income, documents. The unit is reserved for you (default 48 h) while the landlord decides. Respond to information requests under **My applications**.
3. **Agreement** – when accepted you get a sign request. Open it from *Approvals* (or the e-mail link), read the agreement, type your full name and confirm with the code. *This is an OTP-confirmed acknowledgement, not a certified e-signature.*
4. **Instalments / Payments** – *Pay now* runs a **simulation** (choose success or a failure type; no card or bank data is ever entered). Receipts are downloadable for successful payments.
5. **Renewal requests** – from an active rental, propose start, duration, rent, deposit, instalments. Accept or decline a landlord counter-offer.
6. **Mid-term Requests** – during an active, unexpired rental: add/remove occupant, change rent, change payment plan, early termination, other changes. Effective date must be between today and the agreement end.

## Landlord
* **My profile → Submit for verification** (ID, ownership, company/licence, documents). 
* **Property submissions** – properties proposed by tenants for you: *Review & decide* (accept with an optional message, or decline with a message).
* **Properties / Buildings / Units** – your own only. A property needs ownership details (title deed) and your verified status before *Submit for verification*; only verified properties show their units to tenants.
* **New Rental applications / Renewals / Mid-term Requests** – *Review & decide*; renewals also allow *Counter-offer*.
* **Rentals, Agreements, Instalments, Payments** – read-only views of your tenants' data.

## Admin
Manage Landlords and Tenants (not Admins), verify landlords and properties, register **Midterm** rentals, monitor all workflows, record/waive payments with reasons, view reports. What an Admin may do is controlled by permissions (Superadmin → Permissions). Audit log access is off by default.

### Registering a Midterm rental
*Rentals → Register Midterm rental*: (1) property → building → unit and tenant (landlord is derived); (2) original start/end dates (whole months), agreed annual rent, deposit, number of instalments — duration/elapsed/remaining are calculated; (3) the actual payment schedule: due dates, amounts (may be unequal), amount paid and paid date per instalment — totals, outstanding balance, last payment, paid-through date and next due are calculated; (4) agreement document (if missing the rental is flagged) and notes. Overlaps and duplicates are rejected.

## Superadmin
Everything above plus: create Admin accounts, **Settings**, **Permissions** (Admin role), **Audit log**, agreement templates, and workflow interventions (reason required).

## Statuses at a glance
Rental: pending agreement → pending start → active → expired / renewed / terminated. Early termination is separate from expiry. Instalment: scheduled → partially paid → paid (overdue is shown when past due). Agreements are never edited once signed; changes create a new version.


## Changes after the first review
- Approvers (landlords, admins) are already signed in with a one-time code, so approving no longer asks for a second code. To require it again set `PRMS_APPROVAL_OTP=true` in `.env`.
- If a sign-in/registration code cannot be delivered, the page now says why (e.g. the mail server is not reachable).
- A landlord-invitation link opened while another user is signed in shows a "sign out and continue" page instead of the home page.
- The rental application form has no document upload; students/retired/unemployed applicants may leave income empty (only employed and self-employed applicants must state it).
- "I have pets" is a yes/no note shown to the landlord on the application; it does not change the price or block the application.
- Receipts open from **Payments → Receipt** for the tenant's own payments only.
