# User guide

Open the app, choose **Sign in** or **Register**. There are no passwords: every sign-in uses a 6-digit one-time code sent to your e-mail (SMS is switched off for now; a mobile number can still be saved on your profile as a contact detail) (valid 10 minutes, 5 attempts, resend after 60 s). Locally, e-mails are in MailHog (http://localhost:8025) and SMS text is in `storage/logs/sms.log`.

After signing in you land on the **portal** (`/portal`). Menus and dashboards depend on your role; anything you cannot use is hidden *and* blocked on the server.

## Everyone
* **My profile** – personal details, role-specific details, notification preference (e-mail only while SMS is switched off). 
* **Notifications** – the bell in the top bar (with an unread count) opens your in-app inbox; staff also see delivery status (sent / failed) and can resend failures. The top-right account menu shows the role you are acting as and your e-mail.
* **More than one role on one account** – a person can be both Tenant and Landlord (tenants and landlords can add the other role under *My profile → Also use this account as…*; a Superadmin can give any account extra roles under *People → Users*). On the sign-in page choose the role you want to use now; switch later from the account menu (*Switch to …*). While you act as a Tenant you have no Landlord or staff powers and vice-versa. You can never apply for your own property, name yourself as owner, verify your own landlord profile, or decide a request you raised yourself.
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
* **Properties / Units** – your own only. A Property represents the whole building and contains its units. A property needs ownership details (owner, type, share; an optional deed scan can be attached) and your verified status before *Submit for verification*; only verified properties show their units to tenants.
* **New Rental applications / Renewals / Mid-term Requests** – *Review & decide*; renewals also allow *Counter-offer*.
* **Rentals, Agreements, Instalments, Payments** – read-only views of your tenants' data.

## Admin
Manage Landlords and Tenants (not Admins), verify landlords and properties, register **Midterm** rentals, monitor all workflows, record/waive payments with reasons, view reports. What an Admin may do is controlled by permissions (Superadmin → Permissions). Audit log access is off by default.

### Registering a Midterm rental
*Rentals → Register Midterm rental*: (1) property → unit and tenant (landlord is derived); (2) original start/end dates (whole months), agreed annual rent, deposit, number of instalments — duration/elapsed/remaining are calculated; (3) the actual payment schedule: due dates, amounts (may be unequal), amount paid and paid date per instalment — totals, outstanding balance, last payment, paid-through date and next due are calculated; (4) agreement document (if missing the rental is flagged) and notes. Overlaps and duplicates are rejected.

### Bulk-creating units
*Properties → Units → Bulk create units* creates many identical units at once (e.g. 70 × 1-bedroom, then run it again for 30 × 2-bedroom): choose the property, floors, units per floor and first position (unit number = prefix + floor + 2-digit position, e.g. 307), then the specification and rent once. The preview shows the numbers; if any number already exists nothing is created. Edit single units afterwards as usual.

### Raising a request on a tenant's behalf
Admins (with the matching permission) and Superadmins can start a **New Rental application**, **Renewal request** or **Mid-term request** for a tenant from *Rentals* (buttons at the top) — pick the tenant first. It is exactly what the tenant would have submitted: the landlord still decides, the tenant is notified and signs any agreement themselves, and the audit log records "created on behalf". Cash / bank transfer / cheque payments are entered with *Payments → Instalments → Record offline payment*.

## Superadmin
Everything above plus: create Admin accounts (the very first Superadmin is created from the console: `php artisan prms:create-superadmin you@example.com --name="Your Name"`; there is no public staff registration), **Settings**, **Permissions** (Admin role), **Audit log**, agreement templates, and workflow interventions (reason required).

## Statuses at a glance
Rental: pending agreement → pending start → active → expired / renewed / terminated. Early termination is separate from expiry. Instalment: scheduled → partially paid → paid (overdue is shown when past due). Agreements are never edited once signed; changes create a new version.


## Changes after the first review
- Approvers (landlords, admins) are already signed in with a one-time code, so approving no longer asks for a second code. To require it again set `PRMS_APPROVAL_OTP=true` in `.env`.
- If a sign-in/registration code cannot be delivered, the page now says why (e.g. the mail server is not reachable).
- A landlord-invitation link opened while another user is signed in shows a "sign out and continue" page instead of the home page.
- The rental application form has no document upload; employer and monthly income are always optional.
- "I have pets" is a yes/no note shown to the landlord on the application; it does not change the price or block the application.
- Midterm registration: the dropdowns have a **+** to add a property or unit that is not listed; instalments are generated from the number you choose (no manual "add instalment"), and any whose due date has passed are pre-filled as paid in full on the due date (edit if one was missed).
- Units have no photo upload and Properties/Units have no "Images & documents" tab. "Create & create another" was removed everywhere.
- Landlord verification actions are named *Verify landlord / Request landlord info / Reject landlord* and appear only for accounts holding the Landlord role.
- Wrong sign-in type (e.g. choosing Tenant for an Admin account) is refused as soon as you press "Send verification code"; no code is sent, and the message does not reveal the account's real role.
- Accounts with two or more roles show a role switcher (“Acting as … / Switch to …”) in the top bar.
- Users → New user: a landlord can be marked **verified now** when staff have already checked their documents; otherwise *Verify landlord / Request landlord info / Reject landlord* appear on the user page while verification is pending.
- Bulk create units: **+** beside Property adds one that is not listed. On-behalf forms: **+** beside Tenant creates a tenant account (needs the tenants.manage permission). Unit lists for New Rental show only available units in verified properties (the form explains this).
- **Mid-term request is now a payment request only.** The tenant picks the rental, a **start date and an end date** (the date by which the remaining balance will be fully paid, not after the agreement end), **"How did you pay the rental amount?"** (Monthly or 1–12 instalments) and details. There is no Type, Title or document upload. After the landlord approves and both sign, the unpaid balance is re-split into that plan, finishing by the end date. Agreement pages no longer show Document, Attachments or Amendments, and there is no upload-document button. The other request types still exist in the code but are not offered.
- **End date instead of a duration dropdown.** New Rental applications, Renewal requests and landlord counter-offers ask for an **end date** (the day before the same date in a later month, e.g. 15 Jan 2026 – 14 Jan 2027). The number of months is calculated from it.
- **Payment plan: Fixed or Monthly.** Midterm registration, New Rental applications, Renewals and "change payment plan" mid-term requests ask how the rent is paid. *Fixed* = you choose 1–12 instalments. *Monthly* = one equal payment for every month of the term, for any term length (e.g. 24 payments for 24 months). It is not stored separately: a plan whose number of payments equals the number of months is shown as "Monthly (N payments)". Nothing in the database changed for this.
- Receipts are downloadable only from the confirmation shown right after a successful payment; the Payments list and Dashboard no longer show a Receipt button.
