# Field Service App for Appliance Repair — Technical Specification

Version 0.2 · October 2026 · Owner: Alex (Doctor Appliance, Greater Vancouver, BC)

## 1. Goal

A field-service management app (Housecall Pro–style) built specifically for appliance repair companies, with
handyman as a second vertical.

- **Phase A:** used by the owner's own companies (Doctor Appliance, Duct Works).
- **Phase B:** sold as a monthly subscription to other appliance repair (and handyman) companies.

Therefore the system is **multi-tenant from day one**: every company is an isolated account, and every company can run several brands.

### 1.1 Markets and localization

The product is **international**. First markets: **USA and Canada**; later the whole world. Nothing in the code
assumes a particular country.

- **Country** is chosen when a company is created. It sets the defaults below; each of them can be changed.
- **Currency** per company (ISO 4217 code). Every amount is stored together with its currency (documents and payments
  keep the currency they were created in). Amounts are stored in the currency's minor units. The currency symbol and
  number format follow the company's currency and regional format; no "$" is hard-coded anywhere (discounts included).
- **Taxes** are configured by each company, with no fixed count limit: several named rates (e.g. GST + PST, state + county sales tax, VAT),
  **compound** taxes (charged on top of the previous taxes), and prices entered **with or without tax** (tax-inclusive
  pricing, as common in the UK/EU/Australia). Nothing like GST/PST is hard-coded.
- **Time zone** choices display UTC offsets, familiar cities and countries with search; IANA IDs remain stored to apply daylight saving rules. **Regional format** (date, time and number format, e.g. en-US, en-CA, en-GB) and **address format**
  (labels and order of state/province/county and ZIP/postal code) are company settings derived from the country.
- **Phone numbers** are stored in **E.164** (+15551234567) and shown one way on every screen, in texts, emails, PDFs, the
  morning summary and the backup: US and Canadian numbers `+1 (604) 555-0142`, other countries `+44 20 7946 0958`.
  Any input is accepted: with "+", 011, 00 or without a prefix. Without "+", a real number of the company's country comes
  first, then ten digits are read as a US or Canadian number, then the digits are tried as an international number. A
  number that cannot be read is saved as typed (no "+" added), without an error, and never stops a save. A phone field
  formats the number with its tenth digit or when the field is left; deleting and editing keep the caret. The rule is
  `PhoneNumber` on the server and `lib/phone.ts` on the screens (one shared test file). `tel:`, `sms:` and WhatsApp links
  use E.164.
- **All UI strings** live in translation files; English is the default (and the only language in v1). The spelling
  follows the company's regional format: American for en-US (Labor, Check), Commonwealth elsewhere (Labour, Cheque).

### 1.2 Verticals

A company picks its **vertical** when it is created. The vertical sets its job types and the
starting set of services (price book items) created with the company.

- **Appliance repair** — the main vertical (appliances, rating plates, manufacturer warranty, vent cleaning).
- **Handyman** — the second vertical: repairs, installation, assembly, mounting, maintenance, inspection.

**Out of scope** (for any vertical): full construction and renovation projects — multi-phase projects, change orders,
progress (staged) billing, subcontractor management for projects. The product stays a service-call app.

## 2. Tech stack

- **Backend:** Laravel (latest stable), PHP 8.3+
- **Frontend:** React + TypeScript via Inertia.js, Tailwind CSS
- **Database:** PostgreSQL
- **Queues/cache:** Redis (SMS, emails, PDFs, reminders run as queued jobs)
- **Mobile:** Progressive Web App (installable on Android/iOS home screen, camera, geolocation). No native app in v1.
- **File storage:** S3-compatible object storage (photos, PDFs, logos)
- **Hosting:** Linux VPS (Contabo), Nginx, Let's Encrypt SSL
- **Tests:** Pest/PHPUnit for backend; every feature ships with tests

## 3. Multi-tenancy model

- Single database, every tenant-owned table has `company_id`.
- Tenant scoping is enforced globally (Eloquent global scope + policy checks). A user must never see another company's data. This is covered by automated tests.
- Hierarchy: **Platform → Company (tenant) → Brands → Users / Customers / Jobs**.
- **Super-admin panel** (platform owner only): list of companies, status, plan, usage, ability to impersonate for support (logged).
- Company-level settings: country, vertical, timezone, currency, regional format, tax rates (named, compound, prices
  with/without tax), default payment terms, invoice numbering, business hours (see §1.1).
- Subscription billing for tenants (companies paying for the app) is specified in §11 and built as a separate task before the Phase B launch. The data model already includes `plan` and `subscription_status` on Company.

## 4. Brands

A company can have multiple brands (e.g. Doctor Appliance and Duct Works; a friend with 3 repair companies).

Each brand has:

- Name, logo, colors, website, address(es)
- Its own phone number for SMS (Telnyx; Twilio supported) and email sender identity
- Its own invoice/estimate template, footer, terms, tax/business registration numbers (e.g. GST/HST number, VAT
  number, EIN)
- Its own **Google review profiles** (see §8)
- Its own public online booking page

Every customer-facing document and message uses the brand of the job.

## 5. Users and roles

| Role          | Access                                                                                                                     |
| ------------- | -------------------------------------------------------------------------------------------------------------------------- |
| Owner         | Everything in the company, billing, settings                                                                               |
| Office/Admin  | Customers, jobs, scheduling, estimates, invoices, messaging, reports                                                       |
| Technician    | Own assigned jobs, customers/appliances on those jobs, create estimates/invoices on site, take payments; corrects their jobs while "Can edit jobs" is on (§7.34), books for themselves while "Can book jobs" is on (§7.35) |
| Subcontractor | Only jobs explicitly passed to them; no prices/margins unless allowed; their payout share is recorded                      |
| Collector     | Unpaid invoices list, customer contact info for those invoices, messaging and calling from the brand number. Nothing else. |

Permissions are configurable per role later; v1 uses fixed roles above.

## 6. Core data model (summary)

- **Customer:** type (residential / commercial / property manager / strata or HOA), name, phones (E.164), emails, "About the customer" (persistent team notes about preferences and contact/arrival expectations, shown in booking and assigned jobs), optional name-suggested icon with a saved manual override,
  tags, lead source, payment terms (empty = the company default; see §7.6). The customer is the one who pays and has a
  **billing address** (empty = the primary property's address).
- **Property:** address in the format of its country (Google Places autocomplete, geocoded), access notes, gate/buzzer code. A customer can have many properties. A strata building can have many **units**.
  The first property is primary; an empty address is never saved. A property may have a **tenant** (on-site contact:
  name, phone, email, access note) when a landlord or property manager pays. The customer stays the landlord (payer,
  booking owner, billing address); the tenant stays with the address and is filled in on the next booking there (it
  can be changed or removed). Job cards show "Tenant: name · phone"; Call rings the tenant, "Call landlord" the
  customer. The booking confirmation SMS (without the cancellation policy), On my way and visit reminders go to the
  tenant; estimates, invoices, receipts, reports and review requests go only to the landlord. Job search covers the
  tenant's name and phone; an SMS from the tenant's number joins the job, shown "Tenant of {landlord}".
  In the US and Canada a unit is written first with a dash: "67-9715 161 St" is unit 67, house 9715, street "161 St"
  (also read: "#67 …", "Unit 67, …", "Apt / Suite / TH 67 …", "… #67", "… Unit 67"); code checks the AI's answer.
  A time named in a booking is kept exactly (window end = start + 2 h unless named); no time named = "No time".
- **Appliance** (appliance repair vertical): property, type (washer, dryer, fridge, range, dishwasher, etc.), brand, model number, serial number, photo of the rating plate, install/purchase date, warranty info, full repair history.
- **Job:** brand, customer, property, appliance(s), job type (per vertical — appliance repair: repair / warranty /
  maintenance / inspection; handyman: repair / installation / assembly / mounting /
  maintenance / inspection), source, assigned user(s), scheduled window, estimated duration, status, notes, photos, signatures. **A job is one booking**: the interface shows no separate visits. A second trip (diagnosis → parts → repair) is a new time for the same job; the times are stored as visits internally (calendar, On my way / Start / Finish, time on job) and earlier times stay in the job history.
- **Estimate**, **Invoice**, **Payment**, **Price book item**, **Parts order**, **Warranty claim**, **Service plan**, **Inspection report**, **Message**, **Attachment**, **Activity log**.

### Job statuses

`new` → `scheduled` → `on_the_way` → `in_progress` → `need_to_order_parts` → `waiting_for_parts` → `completed` → `invoiced` → `paid`, plus `waiting_for_customer`, `cancelled` and `on_hold`. Every status change is logged with user and time.

**Need to order parts** (`need_to_order_parts`): the technician pressed "Part needed" when finishing a visit; the office
orders the part and presses **Parts ordered** on the job page, which moves the job to **Waiting for parts**. Both are
groups of the unfinished-jobs bar.

A booking saved with **Save as draft** has the status **Draft** (`booking_draft`): no confirmation has gone to the
customer yet. Drafts are orange with a "Draft" chip in My Jobs, the calendar and the Jobs list, are counted as
"Drafts" in the unfinished-jobs bar, and the job page shows an orange "Booking not finished" strip with **Finish
booking** (→ Scheduled, and the confirmation goes by itself). Draft is never picked from the status list.

All unfinished jobs remain in a date-independent queue, reached from a compact persistent top bar with a job
counter. It includes overdue visits, work needing scheduling, parts to order, waiting for parts/customer, on-hold work and future
scheduled work. Completed, invoiced, paid, cancelled, outcome-closed and deleted jobs are excluded. Reopened jobs
return. Each job counts once; access follows company, brand and technician assignment permissions.

## 7. Feature list

### 7.1 Customers (CRM)

- Customer card with all properties, appliances, jobs, estimates, invoices, payments, messages.
- Search by name, phone, address, model/serial number, and by anything the job search finds (§7.26).
- A phone is found by its last 4 digits, by 10 digits and in any format, international and unreadable numbers included.
- Duplicate detection on phone/email. A "new" customer with a saved phone (in any format) and the same or no name goes to
  the saved customer: a new email or address is added, nothing saved is lost. Another name on the same phone is another
  person.

### 7.2 Lead intake and online booking

- Public booking page per brand + embeddable widget for websites: customer picks service, appliance type, describes problem, chooses time window.
- Manual job creation from a phone call in under 1 minute (phone lookup auto-fills existing customer).
- Lead source tracking (Google profile, website, referral, manufacturer, property manager, etc.).
- Simple lead pipeline: new → contacted → estimate sent → won/lost.

### 7.3 Scheduling and dispatch

- Calendar: Week (the default), Day and Map; drag-and-drop; one schedule per person (§7.31).
- Arrival windows, durations, travel buffer.
- Map view of the day's jobs. A **Map** tab in the bottom bar for every role and menu: the chosen day's jobs (today by
  default) as pins numbered in the day's order and coloured by status, a technician filter for the office (a
  technician sees only their own jobs). A pin opens a card: customer, address, arrival window, technician, status,
  Navigate, Call, Open job; the office moves the job to another technician from it. **Route** draws the day in its
  order with the driving time and distance; **Optimize** offers a better order that keeps the arrival windows and says
  how much time it saves; **Apply** saves that order (the calendar and My Jobs follow it); **Open in Google Maps** sends
  the day's route to Google Maps.
- Completed, invoiced and paid jobs are greyed out in every list and hidden from the calendar by default
  ("Show completed" brings them back, greyed out).
- Assign to own technicians or pass to a subcontractor.
- **Tasks**: personal to-dos without a customer (title, date, a time or all day, note, for oneself or — for Owners and
  Admins — a teammate, an optional reminder by push and email). Shown in the calendar and on My Jobs in their own
  color; ticked done in one tap. Technicians see their own tasks; Owners and Admins see everyone's.
- **Overdue** is shown only after a visit's arrival window has ended; inside the window a job is not overdue.

### 7.4 Technician mobile view (PWA)

- Today's jobs list: customer, address, appliance, status, ticket size. My Jobs shows one day at a time (‹ › to
  other days), a Completed tab and the person's tasks of the day.
- A round **"+"** above the bottom bar on every screen (hidden on screens with their own pinned actions) opens, from
  the bottom up: **Job** (book a customer), **Expense** (a new business expense; a technician's goes to My expenses),
  **Trip** (the mileage form: from, to, distance) and **Task**. The bottom bar has no Book item; it has Map (a
  technician's My expenses is in More). For office roles a day also lists the jobs nobody is assigned to yet
  (marked "Not assigned") and says how many jobs other people have that day, with a link to the calendar.
- One-tap navigation (opens Google Maps).
- Status buttons: On my way (sends SMS with ETA), Started, Waiting for parts, Completed. Time on job is tracked automatically.
- Photos before/after with upload retry when signal is weak.
- Scan/photograph rating plate → store model & serial (manual entry in v1; OCR later).
- Customer signature on screen.
- After a deploy the app shows "New version available" with **Update** (checked when the app opens and every 30
  minutes); it waits while a form with unsaved changes is open.
- Create estimate or invoice on site and take payment.

### 7.5 Estimates

- Line items from price book or custom.
- One set of lines per estimate (Good / Better / Best options were removed by the owner on October 19, 2026; lines
  saved with an option count as ordinary lines). Optional lines the customer may add stay.
- Each line is one row (name, qty × price, amount); a tap opens a small sheet (name, quantity, price, Done) with the
  note, taxes and the line's own warranty under "More". Taxes come from the company's default rates; the warranty is
  set for the whole document (labour and parts, from the company's settings).
- Send by SMS/email as a link; customer approves and signs online; approved estimate converts to job/invoice.
- Estimate expiry and follow-up reminders.

### 7.6 Invoices and payments

- Invoice from job in one tap; line items, taxes, discounts, deposits, partial payments.
- Each estimate/invoice item can inherit enabled document taxes or select its own subset, including no taxes.
  Each tax rate sets the line types it is charged on by default (labor / parts / materials, e.g. BC PST on parts and
  materials only); it can still be ticked or unticked on a single line.
- Line warranty applies to labor and parts only; materials carry no warranty (not shown, printed or counted).
- Manual "Mark as paid" from the job and the invoice: E-transfer (Bank transfer outside Canada) / Card / Cash (§7.24.3;
  one must be picked), amount = balance, date = today; a partial payment leaves the balance visible. When an
  invoice is paid in full the app asks "Send Google Review request?" (§8) and then offers "Complete job" in one tap.
  Named rates can be activated/deactivated. Existing documents retain their tax names, rates and selections.
- Configurable taxes per company (§1.1): several named rates, compound taxes, prices with or without tax. Examples:
  BC — GST 5% + PST 7%; a US city — one combined sales tax rate; UK — VAT 20% with tax-inclusive prices.
- **Payment terms:** company default (Due on receipt, Net 7, Net 15, Net 30), changeable per customer (stratas and
  property managers usually need Net 30). The invoice due date = invoice date + the customer's terms (editable on the
  invoice).
- Send by SMS/email as a link with PDF.
- **Square integration (required):** each company connects its own Square account via OAuth. Money goes directly to the company.
    - Tokens are stored encrypted; the Owner can disconnect the account at any time.
    - **Square is not available in every country** (at the time of writing: USA, Canada, UK, Ireland, Australia,
      Japan, France, Spain). The provider is offered only to companies in those countries. For other countries the
      **next provider is Stripe**, built behind the same interface.
    - Online: a Square payment link for the invoice balance (and a QR code of it on the technician's screen).
    - On site: QR code / payment link on the tech's screen; investigate Square Point of Sale API hand-off from the PWA to the Square app for card-present payments.
    - Payments recorded back to the invoice automatically (webhooks), as a payment through the provider. A repeated
      webhook never creates a duplicate payment.
    - Partial and manual payments keep working next to the provider.
    - Tips taken by the provider are stored on the payment apart from the amount applied to the invoice (invoice
      revenue = invoice total; amount + tip = provider payout). Refunds made at the provider come back by webhook and
      reopen the invoice balance (status Refunded when everything was refunded).
    - Square keys (application ID/secret, webhook signature key, sandbox/production) come only from `.env`.
- **Payment providers are pluggable.** Build a provider interface; Square is the first implementation. Others (Stripe, Moneris, Helcim, Clover) can be added later without changing invoice logic. Each company picks its provider in settings, or none.
- A company with no provider records all payments manually.
- Manual payment methods: cash, check/cheque, bank transfer (e-Transfer, Zelle, ACH, BACS …, with reference), card on
  own terminal (with transaction reference), other (with note). Available in every company regardless of provider.
- Marking an invoice paid manually is a normal flow, not an exception.
- Automatic reminders for unpaid invoices; aging report.
- **"Send Google Review request?" after every invoice send** (see §8).

### 7.7 Customer communication

**SMS mode** (company setting; new companies start on *From technician's phone*):

- **Automatic** — the app sends texts itself. The platform holds one provider account (**Telnyx** by default,
  Twilio also supported); every company gets its own **messaging profile / subaccount and local number** in its
  country (one per company for now), so companies never sign up with the provider. The SMS provider is pluggable
  (`SmsProvider` interface), like payment providers; a company keeps the provider its number came from. Keys only in
  `.env`.
- **From technician's phone** — buttons ("Send SMS", "On my way", "Send by SMS" on documents, the review request after an invoice)
  open the phone's messages app (`sms:` link, iOS and Android formats) with the number and the text ready; the job
  history records "SMS opened from technician's phone". No automatic texts: day-before reminders
  go by email.
- **Off** — everything that would be a text goes by email.

**Booking confirmation**: the bottom of Book customer has **Finish booking** (main) and **Save as draft**. Finish
booking saves the job and sends the confirmation by itself as the SMS mode says — Automatic: a text from the company
number; From technician's phone: the phone's messages app opens with the text ready; when a text cannot go (no phone,
opted out, no SMS account) it is emailed if the customer has an address; Off: nothing is sent. The sheet after
booking says how it went. The booking is saved whatever happens to the text, and the email goes on its own. A number that
cannot be read is never texted: the job shows "SMS not sent: check the phone number". A finished booking whose day or arrival window changes asks **"Notify client?"** (Yes sends
the updated confirmation). The job's "…" has **Resend confirmation** for finished bookings only.

Messages: reminder the day before the visit, "On my way" with the arrival window (when the technician taps the
button), estimate/invoice link ("Send by SMS" next to "Send by email"), Google review request (§8), a free text from
the job. Templates per company with placeholders (`{customer_first_name}`, `{customer_name}`, `{brand}`, `{company}`,
`{tech_name}`, `{visit_date}`, `{arrival_window}`, `{number}`, `{amount}`, `{link}`, `{review_link}`); English defaults;
used in every mode.

Rules:

- **USA:** texts to US numbers only after the company's **A2P 10DLC registration** (brand + campaign) is approved.
  The company fills in its business details in settings and sees the status; until approval texts to US numbers are
  not sent and the UI says why (the message goes by email when there is an address). Canada and other countries:
  no such restriction today (other countries have their own sender rules).
- **STOP / START / HELP**: a customer who replies STOP gets no more texts to that number (shown on the customer card);
  START turns texts back on; the provider answers STOP/HELP itself.
- **Quiet hours** in the company time zone (default 21:00–08:00): texts due at night go out in the morning.
- All texts, emails and the customer's replies are kept on the customer and job timelines with their status
  (scheduled, sent, delivered, failed, not sent + reason).

Later: automated "parts arrived", "payment received", payment reminders (Stage 2), click-to-call
from the company number (provider voice).

### 7.8 Appliance-specific features (appliance repair vertical; not in Housecall Pro)

- Appliance card with model, serial, plate photo and full repair history across jobs.
- **Parts orders:** part number, description, supplier, supplier order number, cost, sell price, status (to order / ordered / shipped / received / installed / returned), ETA. Job automatically moves to `waiting_for_parts`; when part is marked received, office is notified and customer optionally gets an SMS.
- **Manufacturer warranty jobs** (e.g. Equator, Midea, Hisense, Haier): manufacturer, claim/authorization number, model/serial, proof of purchase upload, billed to manufacturer (not the customer), claim status (submitted / approved / paid / rejected).
- Price book with typical repairs per appliance type and brand.

### 7.9 Strata / property manager features (for Duct Works)

- Property manager customer with many buildings; building with many units.
- One job covering many units; per-unit status (cleaned / inspected / issue found), per-unit photos and notes. No checklists (removed by the owner, UX-REDESIGN §20).
- **Inspection report PDF** per building for the property manager, branded.
- Recurring service (e.g. yearly vent cleaning) auto-creates future jobs.

### 7.10 Service plans and recurring jobs

- Recurring jobs on a schedule (every N months/years).
- Maintenance plans with a price and included visits.

### 7.11 Price book and materials

- Services and parts catalog with cost and price, categories, per-brand availability.
- Add to estimates/invoices quickly. Parts and materials use a manually entered customer price and a separate private purchase price. Only the person who entered the purchase price sees it or its generated difference; other technicians, Owners/Admins and customer documents do not. Exception: the Owner's profit totals (§7.13) include everyone's costs without showing any line. No markup scale or automatic selling-price calculation.

### 7.12 Team

- Roles as in §5.
- Companies say when they register whether they work alone or with a team (changeable in settings; adding the first
  team member switches to "with a team"). Working alone there is no technician to choose anywhere and every job is
  the Owner's. With a team the technician of a job is chosen in one tap (job page, its header, "Not assigned" on My
  Jobs), with each person's jobs that day and "free" / "busy 11–1" for the job's window; "Transfer" in the calendar
  (per-person view) and on a Team card moves ticked jobs to another person. A person who goes on calls (Field menu)
  books to themselves by default; the office picks.
- Time on jobs per technician. Owners/Admins can transfer unfinished visits to active team members; completed history keeps its original identity. A company-only technician login can be reassigned with a new password and a new person identity while preserving the old history. Shared cross-company identities cannot be replaced by one company.
- Subcontractor payout share per job (percentage or fixed), payout report.

### 7.13 Reports

- Revenue by brand, technician, job type, lead source, period.
- **Profit** for a day / week / month / year (or any period): revenue without taxes − cost of parts and materials −
  card processing fees − business expenses (price plus non-recoverable taxes) − mileage at the company rate, with the
  margin in %. Parts/materials without a cost count as 0 and are listed.
- Average ticket, estimate conversion rate.
- Accounts receivable aging.
- Jobs waiting for parts.
- Warranty claims outstanding.

#### Mileage log

- Trips: date, from, to, distance, purpose, type (customer / parts store / supplier / other), driver.
- Trips to customers are created when a job is started: from the job started before it that day (or the person's
  start address, e.g. home) to the job's address; road distance from Google Distance Matrix (server key in `.env`),
  editable. Other trips: "+ → Trip" opens the form by hand (from, to, distance); "Add trip" in Mileage's "…" —
  only the destination is typed; "Navigate" saves the trip
  and opens Google Maps turn-by-turn to it ("Save only" for a trip already driven); the start is the phone's GPS
  position (or the last point of the day), and the next job's trip starts from that stop. "Enter by hand" on the
  same sheet adds a trip with any date and distance; trips are edited on the Mileage page.
- Distances in the company unit (km or mi; miles by default in the US/UK), a company rate per unit, month and year
  totals, CSV export of the month or year (date, route, purpose, distance). Technicians see their own trips;
  Owners/Admins see everyone's.

#### Business expenses (bookkeeping)

- Expenses independent of jobs and customer invoices: fuel, meals, tools and other overhead.
- Company members create shared custom categories. Each record has a date, description, merchant, price before
  tax, actual tax paid, original currency, notes and an optional private receipt photo/PDF. Select any number of
  company taxes per receipt and adjust their actual amounts. Historical undivided tax entries remain editable.
- Show price, tax and total beside each category for the chosen period, with separate rows for currencies.
  No combined expense counter or overall amount. Filter/search/pagination and CSV export for bookkeeping.
- Owners/Admins can filter company expenses by employee and see price/tax/total per employee and currency; technicians see and manage their own entries. Members manage categories
  they created; the office manages all categories. Archive categories without losing historical records.
- Expenses do not change a job's margin or appear on customer documents (they are part of the company profit). Receipts and removed records are
  retained privately; changes are audited.

### 7.14 Integrations

- Square (required, v1)
- Telnyx SMS (v1; Twilio supported) + voice later
- Google Maps / Places (v1)
- Transactional email provider (v1)
- QuickBooks Online (later)
- Anthropic API for the AI features of §7.15 (v1)
- Square import of customers and invoice history (§7.15.3)

### 7.15 AI features and Square import (owner's task of November 15)

Built in five PRs, in this order. Each one waits for the owner's "ok" before the next.

**Common AI service.** Every AI request goes through one service (`app/Services/AI`) on the Anthropic API. It
supports tools (tool use). Each feature always uses its own model, set in `.env`, with no automatic switching between
models: `AI_MODEL_BOOKING` (reading the text of a booking only), `AI_MODEL_ASSISTANT` (the assistant and Find
problems), `AI_MODEL_REVIEW` (App review only). Every request is logged: company, user, feature, model, tokens, cost,
time. A daily request limit per company is set in `.env` (`AI_DAILY_LIMIT_PER_COMPANY`). The API key
(`ANTHROPIC_API_KEY`) never reaches the browser. The AI never saves, sends, changes or deletes anything by itself.

#### 7.15.1 Quick booking (PR 1)

- "Quick booking" only in the "+" menu (see §7.22); Owner and Office only.
- One big multi-line text field and Parse. Voice is the phone keyboard's microphone (no own recording); an SMS from
  the customer can be pasted; the text can be edited before Parse.
- Parse sends the text (Russian, English or mixed) to `AI_MODEL_BOOKING` and gets: first and last name, phone, email,
  address, unit, buzzer, appliance, brand, model, problem, date, arrival window, notes. Field values in English, names
  and addresses as written. "Today", "tomorrow", "on Monday" count in the company's time zone. The phone is stored in
  E.164; a country code that is said or written is kept. A phone that is dictated, pasted or read from a photo is never
  dropped: one that cannot be read goes into the field as it is, marked "Check". Anything not in the text stays empty.
- The usual Book customer form opens filled in, with the AI-filled fields highlighted. The customer is found by phone,
  then by name and address; when found, that customer is used and shown (no duplicate). The address is checked with
  the existing address suggestions (Google Places). Without a date or window the free windows of the next days are
  offered by the company's window rules ("Now" for today). Only the person's Save stores the booking. When the AI does
  not answer, a message is shown and the text stays.
- "Paste from message" in the booking form goes through the same service and model.

#### 7.15.2 AI assistant (PR 2)

- "Assistant" in More: a chat screen like the SMS screen; questions typed or dictated. Owner only for now (Office
  later). Always `AI_MODEL_ASSISTANT`.
- Read-only tools, strictly inside the user's company: unpaid and overdue invoices (amounts, days overdue); jobs on a
  date or period; jobs by status (Need to order parts, Waiting for parts, Overdue, Not completed); customer search by
  name, phone, address; customer history (jobs, estimates, invoices, payments, including invoices imported from
  Square); estimates waiting for approval; revenue and payments for a period; free windows on a date.
- Actions, only after confirmation: SMS payment reminder for an invoice; move a booking to another date or window;
  create a booking (the text goes to the Quick booking parser and the same filled form opens). Before any action the
  assistant shows a "what I will do" card with Confirm and Cancel; nothing runs without Confirm. Every action goes to
  the change log marked "AI assistant". The assistant cannot delete anything.
- The composer sits right above the bottom bar, and right on top of the keyboard while typing (the bar hides). A
  microphone next to Send dictates with the browser's speech recognition (EN / RU, remembered per user); nothing is
  sent by itself. The same composer and microphone are used in the SMS chat and Quick booking.
- Invoice from photos: up to 5 photos or screenshots (shrunk on the phone to 1600 px) go to `AI_MODEL_ASSISTANT` with
  the text. Tool `create_invoice`: the AI passes the customer (name, phone, email, address), work lines with amounts
  and whether the amounts include tax; code calculates the company's taxes and the total. A preview card (Confirm &
  send, Edit, Cancel); nothing is stored before a button. Confirm & send: customer found by phone or email (else
  created), invoice on the customer's open job (else a Completed job for today), photos saved as invoice attachments,
  link by SMS and by email when mail is set up. Edit: saved, not sent, the invoice editor opens. Without a phone or an
  amount the assistant asks; it never invents them. A phone that cannot be read is kept and marked "Check" on the card.

#### 7.15.3 Import customers and invoice history from Square (PR 3)

- "Import from Square" in the integration settings; Owner only; uses the connected Square account and asks for the
  missing read permissions (customers, invoices, orders, payments) when pressed. No AI.
- Customers: first and last name, company, phone (E.164), email, address, notes, Square customer ID. Duplicates by
  Square ID, phone, email.
- Review screen before import: new customers, matches with existing ones, customers without phone and email. For each
  match: merge, skip or create new; "Merge all". The import starts only with Import.
- Invoice history for all time: number, date, status, items, amounts, taxes, payments, payment method; linked to the
  customer; marked "Imported from Square", read-only, left out of the tax reserve, shown in the customer's history.
- Runs in the background with progress on screen. Running it again brings only new and changed records (no
  duplicates). Imported customers get nothing (no SMS, no email). The whole import can be undone with one button
  (everything imported goes to Deleted items for 30 days). Each import is written to the change log (who, when, how
  many customers and invoices).

#### 7.15.4 Find problems (PR 4)

- "Find problems" on the Assistant screen, or asking the assistant "what needs fixing". Owner only. Never on a
  schedule, never in the background.
- Collected by code: overdue invoices; jobs in Waiting for parts / Need to order parts longer than N days (company
  setting, default 7); estimates without an answer longer than M days (default 3); unclosed jobs with a past date;
  technician schedule overlaps; customers without a phone or address; duplicate customers. Technical, last 7 days:
  grouped Laravel log errors, failed queue jobs, SMS not sent, Square sync failures, failed backups.
- One request to `AI_MODEL_ASSISTANT`: problems by importance, each with what to do; business problems link to the
  job, customer or invoice; technical problems come with a ready task text for Claude Code in one copyable block. "No
  problems" when there are none. The AI fixes nothing.

#### 7.15.5 App review (PR 5)

- Action log: screen opens, time on screen, button taps, form start / save / abandon, "back", searches and their result
  (found / not found), errors the user saw; for the main flows (booking, Quick booking, estimate, invoice create and
  send, customer search, moving a booking) time and taps from start to end. No customer data (names, phones,
  addresses, amounts): only actions, screens, the user's role and time. Kept 90 days; written in the background.
- "Inconvenient" button on every screen (header or More), every role: a text field (voice via the keyboard) and Send;
  stored with the screen and the user's last 20 actions.
- "App review" on the Assistant screen, Owner only, only by this button: period since the last review (default), 1,
  3, 7 or 30 days. Code builds the summary (flow times and taps, average and worst; abandoned forms; frequent "back";
  failed searches; errors; all "Inconvenient" notes) and sends it with the earlier reviews' suggestions and their
  statuses to `AI_MODEL_REVIEW` in one request. Answer: what is inconvenient and why (with numbers), what to fix by
  importance, and a final task for Claude Code in one copyable block (direct orders, plain Russian headings). The AI
  changes nothing.
- Every review is kept (date, period, text, cost); each suggestion has Done / Not needed / Later; a screen lists the
  past reviews.

### 7.16 Texts with AI, auto replies, voice, photos, booking edits and the morning summary (owner's task of November 18)

Built in three PRs. Common rules: every AI action except the auto replies (§7.16.3) and On my way (§7.16.4) runs only
after the person's Confirm or Save; the AI deletes nothing. Taxes and totals are always calculated by code. Every AI
call counts in `AI_DAILY_LIMIT_PER_COMPANY`. Words like "tomorrow" or "on Thursday" become a date in the company's
time zone (by code when the AI returns the word). A function whose service is not set up (Telnyx voice, web push keys,
Google Maps key) is built, stays off, and says what is missing.

#### 7.16.1 Incoming texts read by the AI (PR 1)

- Every incoming SMS goes to `AI_MODEL_BOOKING` with the latest messages of the conversation and the customer's open
  jobs. Answer: urgency (urgent / normal), proposed actions (book, move to another day, change the time, cancel) and a
  reply draft.
- In the SMS chat a card under the message lists the actions; each opens a preview (what will change) with Confirm and
  Dismiss. Book opens the filled Book customer form (saved only by Save). Moving or cancelling never texts the
  customer. The reply draft goes into the reply box (and "Use reply draft"); only the person sends it.
- Urgent: a red label on the message and the conversation; urgent conversations are always first in the list until
  someone replies or presses Done.
- A text from a customer with an unfinished job is linked to that job; the job's card in the calendar and in My Jobs
  shows a new-message badge with the count until the chat is read (a technician reads it on the job page).
- MMS photos are kept (private files) and added to the open job's photos. They go to `AI_MODEL_ASSISTANT`; a rating
  plate gives brand, model and serial, attached to the job's appliance only after Confirm.

#### 7.16.2 Reminders about unanswered texts (PR 1)

- An incoming text nobody answered and not marked Done: a reminder (push + the notification list) to the Owners and
  Admins after N hours (Settings → Auto messages, 2 by default since §7.17.2), repeated every N hours, at most 3 times, only during
  business hours (a reminder due after closing waits for the next opening). A text that came outside business hours
  gets one reminder at the start of the next business day.
- "Done" in the chat (no reply) stops the reminders; a reply from a person stops them too.
- Web push uses the existing VAPID keys and service worker (Settings → Notifications turns it on per device).

#### 7.16.3 Auto messages (PR 1)

- Settings → Auto messages (Owner). Auto reply to texts: on/off (off by default), the text, a delay of 0 / 5 / 15 / 30 /
  60 minutes (15 by default). Sent only when no person replied within the delay, at most once per 24 hours per number,
  only during business hours (never outside them), only in Automatic SMS mode.
- Text after a missed call to the company number: on/off and its own text, same rules (shared 24-hour limit per
  number). Needs calls to the company number to go through a Telnyx voice app with the webhook
  `/webhooks/voice/telnyx` and `TELNYX_VOICE_ENABLED=true`; off until then. The customer's answer comes in as §7.16.1.
- The company's own staff (their profile phone numbers) never get auto messages.
- The "Possible warranty" window (§7.16.13) is set on the same page.

#### 7.16.4 On my way with the drive time (PR 2)

- On my way (Automatic SMS mode) texts the customer at once. The phone's position (when the browser gives it within a
  few seconds) and the job's address go to Google Distance Matrix (the app's server maps key, with traffic); the text
  is the company's "On my way (with ETA)" template: "… On my way, ETA about {eta_minutes} min." Without an address, a
  position or a route, the usual On my way text goes (arrival window, no ETA). From technician's phone mode is
  unchanged (the phone's messages app opens with the usual text).

#### 7.16.5 Review request after payment (PR 2)

- Two hours after an invoice is marked paid: a notification "Send a review request?" (push + list) to the person who
  took the payment (else the Owners). It opens the invoice with the review request ready; the text can be edited and
  nothing goes before Send. Never sent automatically; skipped when the job already had a request, the company has no
  Google profile or texts are Off.

#### 7.16.6 Invoice from photos in the assistant

- Already built in §7.15.2 (November 16).

#### 7.16.7 Close by voice (PR 2)

- "Close by voice" on the job page (work in progress): a text field with the microphone (browser speech, EN / RU).
  `AI_MODEL_ASSISTANT` fills the note about the work, invoice lines (work / part, amounts as said, never invented),
  whether the amounts include tax, the payment (card / cash / e-transfer / not paid) and the status (Completed, or Need
  to order parts with the part). Code calculates taxes and the total (since November 24 also My expenses and Confirm &
  send / Save only, §7.24.6). Preview → Confirm: the note is added to Work done,
  the invoice is created, the payment recorded (card terminal / cash / bank transfer), the visit finished and the job
  closed as repaired (or moved to Need to order parts).

#### 7.16.8 Quick edit of a booking by voice (PR 2)

- The job's edit sheet (pencil on the job page) starts with "Quick edit": text + microphone (EN / RU). The booking as
  it is and the text go to `AI_MODEL_BOOKING`; only the fields named come back (date, window or "Now", technician,
  name, phone, email, address, problem, notes). They are filled in and highlighted; nothing is saved until Save. When
  the AI cannot tell what to change, a short message and the form stays as it was. The sheet now also edits phone,
  email, problem and notes.
- "Edit by voice" on job cards in My Jobs and in the calendar's job details opens the job with the sheet open and the
  cursor in Quick edit (office).

#### 7.16.9 Parts (PR 2)

- When a job moves to Need to order parts, `AI_MODEL_ASSISTANT` suggests a possible part number from the appliance,
  the part and the problem; it is shown marked "check" with Use (fills the field; Save stores it). The job page has the
  part: name, number, supplier, order date.
- In Waiting for parts the office has "Part arrived": a text to the customer with the three nearest free arrival
  windows (from tomorrow, business days), editable, sent only on Send. The answer comes into the SMS chat (§7.16.1).

#### 7.16.10 Receipt from a photo (PR 3)

- A camera button in Expenses and My expenses (and "Read receipt" at the top of a new expense): the photo (shrunk to
  1600 px on the phone) goes to `AI_MODEL_ASSISTANT`, which reads the merchant, the date, the total, the taxes printed
  (GST, PST, …) and a category. Code fills the form: printed taxes matched to the company's tax names, the amount
  before tax = total − taxes (taxes not matched go into the tax total); an unknown category becomes a new one. My
  expenses gets only the amount paid. The filled form is the preview; Save stores the expense with the photo as its
  receipt.

#### 7.16.11 Morning summary (PR 3)

- Every day at each person's time (07:00 by default; Settings → Notifications, on/off, per company): a push and a
  notification opening **Today**: the day's jobs in order, open jobs without an address, unanswered texts (night ones
  too), unpaid invoices (count and sum per currency) and parts to receive. The office sees the company; a technician
  their own jobs. Code only, no AI. More than three hours late it is skipped.

#### 7.16.12 Mileage of the day (PR 3)

- At 20:00 company time, for each person with a start address (Mileage → Start address, e.g. home) and jobs of their
  own started that day: start → the jobs in the order they were started → start, by road through the app's map
  service, saved as a **draft** trip in the mileage log. Drafts are not in the totals, CSV, profit or the expenses hub
  until the Owner (or an Admin) confirms or corrects them. Without a route the draft has no distance to fill in.

#### 7.16.13 Possible warranty (PR 1)

- When the customer had a job finished within the last 90 days (setting) and texts in, or a new job is created for
  them, the job page and the chat show "Possible warranty" with a link to the earlier job: date, what was done, parts.

### 7.17 Reminders, morning SMS, Drive backup, debtors, actions from notifications, translation, self-booking, nearby windows (owner's task of November 19)

Built in several PRs. Common rules as in §7.16: the AI sends nothing to customers by itself and deletes nothing (the
only exceptions are written below); taxes and totals are calculated by code; every AI call counts in
`AI_DAILY_LIMIT_PER_COMPANY`; dates and times are in the company's time zone. A function whose key or service is not
set up is built, stays off and says what is missing.

#### 7.17.1 Fixes (PR 1)

- "Edit by voice" on My Jobs cards is shown to everyone who may edit the job, also in a one-person company
  (`works_alone`).
- The morning push (§7.16.11) and the morning SMS are checked every minute, so they arrive at the set time (at most
  one minute late).

#### 7.17.2 Reminders: I did not answer / the customer is quiet (PR 1)

- **I did not answer** (§7.16.2): a reminder 2 hours after an unanswered incoming text that is not marked Done (Settings →
  Auto messages, 2 hours by default; companies that kept the old default of 3 move to 2), repeated every 2 hours, at
  most 3 times.
- **The customer is quiet**: a text a person typed (a reply, a new text, later a payment reminder) that got no answer
  within N hours (Settings → Auto messages → Customer is quiet, 2 by default) gives the person who wrote it (else the
  Owners and Admins) one reminder "{name} has not answered for 2 hours" with the beginning of the text and the buttons
  **Text again** (the chat opens with a short follow-up written by `AI_MODEL_BOOKING` in the reply box; one tap on Send),
  **Call** (the chat and the phone's dialer) and **Not waiting**. Still unanswered the next morning: a line in the
  morning SMS (once). Never for auto replies, On my way, review requests or texts marked **Not waiting for a reply**
  (an action under each of our texts in the chat). A text from the customer ends the wait.
- All reminders: push + the notification list, only in business hours; a reminder due outside them comes once at the
  start of the next business day.

#### 7.17.3 Morning SMS instead of the morning push (PR 1)

- Company → Morning SMS & backup (Owner): **My personal number**, time (06:30 by default), on/off. The SMS goes from the
  company number (Telnyx or Twilio, whichever the company uses) to that number, once a day at the set time; it is not
  stored in any customer chat and replaces the morning push for Owners (other people keep their push).
- Content (code only): the day's jobs in order — time, name, phone, address, what is broken; jobs without an address;
  unanswered texts (night ones too); quiet customers; unpaid invoices (count and sum); Completed jobs without an
  invoice; parts to receive; "Backup failed" when the night's Drive backup did not go through. The page shows today's
  text as a preview. The **Today** screen is unchanged.

#### 7.17.4 Nightly backup to Google Drive (PR 1)

- Company → Morning SMS & backup → **Connect Google Drive** (OAuth, scope `drive.file`: the app sees only the files it
  creates). Needs `GOOGLE_DRIVE_CLIENT_ID` / `GOOGLE_DRIVE_CLIENT_SECRET` (redirect `{APP_URL}/settings/google-drive/callback`);
  without them the button says it is not set up.
- Every night at 03:00 company time two CSV files go to the folder "{company} Backup" ("Doctor Appliance Backup"):
  all customers (name, phones, email, address, date of the last job, appliances, balance) and the jobs of the next 7
  days (date, window, customer, phone, address, problem, technician). The 30 newest copies are kept; older files are
  deleted from that folder (code, not the AI). A failed upload: a notification to the Owners and a line in the
  morning SMS.

#### 7.17.5 Actions right from a notification (PR 1)

- Every incoming SMS gives the Owners and Admins a push: one line from the AI (who writes and what they want) and the
  Android buttons: the **main proposed action** (e.g. "Book Thu 10:00–12:00", "Move to Thu 10:00–12:00", "Cancel #1005"),
  **Draft**, **Later**. The text of the notification says what the main button will do; the tap is the confirmation
  and it is done at once (a booking needs a known customer with an address, a day and a window, and sends the usual
  booking confirmation; moving and cancelling never text the customer). **Draft** opens the chat with the reply draft in
  the box. **Later** shows the same notification again an hour later. The reminders of §7.17.2 come with buttons too.
  Android shows two buttons under a notification; all of them are in the app's notification list.
- A button's token belongs to one person and works once (3 days at most).

#### 7.17.6 Home-screen shortcuts (PR 1)

- The PWA manifest has two shortcuts (long press on the icon): **By voice** (the assistant with the microphone on) and
  **Quick booking** (with the microphone on).

#### 7.17.7 Debtors and invoices not sent yet (PR 2)

- Import page (Owner only): a CSV with the columns name, phone, email, address, date, work, amount (optional), note.
  Preview of the list → Confirm. Confirm finds the customer by phone or email (else creates one) and creates a
  Completed job on that date and an invoice "open, not sent". Without an amount the invoice line is marked "amount
  needed".
- **Unpaid** screen: all open invoices with the filter "not reminded yet / reminded / answered". **Soft reminder** for
  one or several chosen invoices: preview → Confirm. The template is in Prices and answers (placeholders
  {first_name}, {my_name} = the sender's first name, {company} = the brand, {appliance}, {month}), by default "Hi
  {first_name}, this is {my_name} from {company}." — for Alex at Doctor Appliance: "Hi {first_name}, this
  is Alex from Doctor Appliance. Just a quick note: our records show the invoice for your {appliance} repair from
  {month} is still open. Could you take a look when you get a chance?" — no amount and no link in it.
- The imported amount is what the customer owes (no tax is added). The job is completed on that date (outcome
  Repaired, a finished visit); its billing status then follows the invoice like any other job (Invoiced).
- When the customer answers such an SMS, the AI prepares a reply draft with the amount and the invoice link; one tap
  sends it. No answer: the "customer is quiet" reminder (§7.17.2); nothing is texted again automatically.
- Completed jobs without an invoice: a counter in the "Not completed jobs" bar and in the morning SMS.

#### 7.17.8 Russian in, English out (PR 2)

- In the SMS chat and in reply drafts: Russian text in the reply box is turned by `AI_MODEL_ASSISTANT` into a short,
  polite English SMS and shown in the box before sending; the person sends it. English text is left as it is. A switch
  in the settings, on by default.

#### 7.17.9 Prices and answers; clarifying questions; a photo of the sticker (PR 2)

- Settings → **Prices and answers**: the diagnostic fee, service areas, business hours (text), free notes. The AI uses
  them in reply drafts and never names a price that is not there.
- A text about a breakdown with few details: the draft has at most 2 short questions (what exactly happens, since when,
  any error code). When the customer's appliance has no model number: always ask for a photo of the sticker with the
  model number (not to type it), with where to find it (fridge — inside on a side wall; washer — on the door rim;
  dryer — on the door frame; dishwasher — on the edge of the door; range — behind the oven door or in the bottom
  drawer).
- Switch "Send clarifying questions automatically" (off by default = a draft). Automatic only in business hours and at
  most once per 24 hours to one number.

#### 7.17.10 Hand a job to a technician (PR 2)

- "Hand to technician" on the job ("Hand over" or "Go together", §7.31): a technician of the app or an outside technician (name, phone — a list in the
  settings). Preview of two texts: to the technician (customer, phone, address, window, problem, model, link to the
  photos) and to the customer ("Your technician {name} will arrive {window}."). Under the preview two switches:
  "Text the technician" (on by default) and "Text the customer" (off by default); a text that is off is not sent and
  its preview is pale. The job is always handed over, whatever the switches: "Handed to: {name}", handed time, a
  technician of the app becomes the job's technician, an audit entry. A technician without a phone does not block the
  handoff: "Text the technician" is off and disabled, labelled "No phone". A job with no visit time: "Text the
  customer" is disabled with "The job has no time yet: the customer is not texted.". The button reads "Confirm" when
  both are off and "Confirm and send" when at least one is on. Toast "Handed to {name}." plus "Texts sent." only when
  something was sent.

#### 7.17.11 Self-booking by link (PR 3)

- A public page `/book/{token}` without sign-in. A link lives 7 days and books once. Free windows of the next 7 days
  (the company's arrival windows minus busy ones), name and phone (filled when known), address, what is broken, a photo
  of the sticker with the model number. After sending: the booking is created, marked "Self-booked" in its own colour
  in the calendar, and the Owner gets a push. The AI adds the link to a reply draft when the customer asks about times
  or asks to come (a new link per draft, for that number; the customer's name, phone and address are filled in).

#### 7.17.12 Windows by area (PR 3)

- Addresses of jobs and customers are geocoded by the app's map service. When a window is picked (Book customer, Quick
  booking, the AI's proposals from texts, the self-booking page), windows on days that already have a job near the
  customer's address come first, labelled "Nearby: job in {city}, {N} km" (straight-line distance, within 15 km).
  Without a known address: the usual order.

#### 7.17.13 Jobs and To Do on Today (PR 4)

- The header of Today (My Jobs) has two toggle buttons instead of the title: **Jobs** and **To Do**; the date stays.
  Jobs only: the jobs as before. To Do only: the tasks. Both: two columns, jobs on the left (compact card: window,
  name, short address, appliance; a tap opens the job), tasks on the right.
- Both cannot be off (the last one on stays on). The choice is kept per person (`company_user.today_panes`); with no
  choice yet, screens from 768 px wide start with both, phones with Jobs.

#### 7.17.14 To Do (PR 4)

- A task: title, date, a time or all day, address (optional, geocoded by the app's map service), type (Parts,
  Materials, Home, Business, Call), a linked job (optional), note, repeat (none / every week / every month).
- **Home** tasks are seen only by the one who made them (the Owner and Admins included) and are always their own.
- The To Do column: "+" and a field with the microphone; "tomorrow buy an element at Marcone on Kingsway" goes to
  `AI_MODEL_BOOKING` and fills the task form (days by code in the company time zone; a supplier named gives its saved
  address); the person saves.
- All-day tasks first, then by time. A task with an address shows "On the way: near the job at {time}, {N} km" when an
  open job of that day is within 5 km (straight line).
- The round tick marks a task done. Undone tasks move to the next day at the end of the day (company time) and show
  "carried over {N} days". A repeating task makes its next one when that day comes (one at a time). A Parts or
  Materials task ticked done offers **Add a receipt?** (photo → expense, as in §7.16.10).
- Automatic **"Buy at {supplier}: {N} parts"**: one task for today per supplier with parts in the Order list, for the
  Owner, with the supplier's address. It updates its count and closes by itself when none of that supplier's parts is
  left to order; ticking it done marks those parts bought.

#### 7.17.15 Parts page (PR 4)

- A job can need several parts (`job_parts`): name, number, quantity, supplier, status to order → ordered (with the
  order date) → on hand. Added with **Part needed** on the job, "+" on the Parts page or Close by voice (Need to order
  parts with the part's name). A job moved to Need to order parts without a part gets a row "Part (name needed)".
- **Parts** (More → Parts; the "Need to order parts" and "Waiting for parts" counters of the bar open its tabs):
  **Order** grouped by supplier (parts without one in their own group) and **Waiting** (order date, days waited, more
  than 7 highlighted), each with its count. A row: part, job number, customer, appliance and model, number, quantity,
  supplier; number, quantity and supplier are edited in the row. A number from the AI is marked "check" until it is
  corrected or confirmed ("Number is right").
- Order: **Bought** (on hand, off the list, then "Add a receipt?") and **Ordered** (to Waiting with today's date).
  Waiting: **Arrived** (on hand, off the list).
- The job's status follows its parts: a part to order → Need to order parts; all ordered or on hand but not all on
  hand → Waiting for parts; all on hand → new status **Parts ready**, and the office gets a notification and the text
  to the customer with the three nearest free windows, sent only after Confirm (the answer goes to the SMS triage).
  A job on site, completed, invoiced, paid or cancelled keeps its status; a job already booked again stays Scheduled
  when its parts arrive.
- Suppliers with addresses: Company → Suppliers (Owner, Admin).
- The morning SMS (§7.17.3) also lists the day's tasks of the Owners and the parts to buy (by supplier) and to
  receive.

### 7.18 Card payments on site with the Square reader, receipts and reviews (owner's task of November 21)

#### 7.18.1 Square connection

- OAuth as before (keys only in `.env`: `SQUARE_APPLICATION_ID`, `SQUARE_APPLICATION_SECRET`, `SQUARE_ENVIRONMENT`);
  the permissions now include `PAYMENTS_WRITE_IN_PERSON` (companies connected earlier press Disconnect → Connect).
- Settings → Payments: Connect Square, status, Disconnect, and the **Square location** card reader payments go to.
  Tokens are stored encrypted and refreshed automatically (daily command and before use).
- Webhook `payment.created` / `payment.updated`: a completed card reader payment (its `reference_id` is our charge)
  marks the invoice paid, once per Square payment ID; FAILED / CANCELED leave it unpaid.
- Square never gets the customer's email or phone (no Square receipts): payment links have no pre-filled email; the
  reader payment carries only the amount, our reference and a note. Automatic customer receipts are also turned off
  in the Square Dashboard (server hand-off).

#### 7.18.2 Android app

- Capacitor shell (`android/`, `capacitor.config.ts`) that loads the live site (`server.url`); updates come from the
  server. Same name and icon as the web app.
- Own Capacitor plugin in Kotlin (`SquareReaderPlugin`) around the Square Mobile Payments SDK: authorize with the
  company's access token and location from the server (`GET payments/reader/session`, Owner / Admin / Technician),
  pair / list / forget readers (state, battery), take a payment (tap, chip, chip + PIN, Interac). Online only.
  Bluetooth and location are asked on first use.
- Signed APK built by GitHub Actions (`.github/workflows/android.yml`, signing key in GitHub Secrets), published to
  the release `android-latest` and copied to the server; served at `/download/android.apk`.
- In a browser everything works as before; Charge reader is hidden and Cash / E-transfer stay.

#### 7.18.3 Card reader in settings

- Settings → Payments → Card reader: Pair reader, the readers found (connected, battery), Forget reader, Square's own
  reader settings. The paired reader connects by itself when Take payment opens. A browser shows the APK link.

#### 7.18.4 Take payment

- One screen for a booking, an invoice and the "+": the amount on top (the invoice balance, can be changed), then
  Charge reader (main button with the glow), Cash, E-transfer (Bank transfer outside Canada).
- Charge reader: the amount goes to the reader, the customer pays, the phone reports the Square payment, the server
  checks it with Square (reference, amount, currency, COMPLETED) and records it → Paid. A failure shows a plain
  message and Try again; nothing is recorded.
- Cash / E-transfer (after a confirm): the payment with that method → Paid. The method is stored on the payment
  (`card_reader`, `cash`, `bank_transfer`) and counts in the tax reserve and reports like every payment.
- The invoice page's Take payment opens this screen; "Other ways to pay" keeps the earlier link / QR / Mark as paid.

#### 7.18.5 Paid screen and receipt

- Amount, method, invoice number; the invoice is Paid (or the balance left).
- Send receipt: SMS and / or email; missing phone, email, name, property and billing address (with "same as
  property") are typed right there and saved to the customer and the invoice (a Walk-in invoice moves to the real
  customer, found by phone or new). "Request review" with a location, ticked by hand, shown for every customer: the
  review request text (and in the email the review picture) goes inside the receipt message, one message. Nothing
  goes before Send.
- The receipt: company (brand) name, date, invoice number, lines, taxes by name (GST, PST …), total, method, Paid.
  In "From technician's phone" mode the phone's messages app opens with the receipt.

#### 7.18.6 Online payment of a sent invoice

- A payment by link that pays the invoice → push + bell "Invoice #N paid — $X" to the Owners (and the person who made
  the invoice); the tap opens the same Paid screen with Send receipt and Request review. Nothing is sent by itself.

#### 7.18.7 Take payment on a job

- Job page and invoice: Take payment. A job without an open invoice gets a quick invoice first (lines; taxes by code),
  then Take payment.

#### 7.18.8 Charge without a booking ("+" → Charge reader)

- New charge: what was done (one line, voice through the keyboard), amount with a "with tax / without tax" switch
  ("with tax" takes the company's default taxes out of the amount, "without tax" adds them), quick amounts (the
  diagnostic fee and price list items), the taxes and total in large type, the customer collapsed (phone first, name,
  email, property and billing address; a phone already in the database fills in that customer). Charge → Take payment.
- After the payment: the customer (if a phone or a name was typed; a known phone links to that customer), a job
  Completed now with the person as its technician ("Me"), and the invoice, Paid. Nothing typed but the amount → the
  company's one "Walk-in" customer; details typed later on the Paid screen replace Walk-in with the real customer.
- In a browser the item is called New charge (Cash / E-transfer only).

#### 7.18.9 Today

- Quick booking and Book customer are no longer on Today; they live only in "+" (§7.22).

### 7.19 Push in the Android app; invoices, receipts and reviews by email only (owner's task of November 22)

#### 7.19.1 Push in the Android app

- Native push through Firebase Cloud Messaging (`@capacitor/push-notifications`). Every push the browser / PWA gets
  (Invoice paid, incoming SMS, "I did not answer", "the customer is quiet", the morning summary, all others — every
  `AppAlert`) also goes to each app install of the person (`fcm_tokens`, one row per install; a phone signed in by
  someone else moves to that person). Signed in both in the app and a browser: once on each device.
- A tap opens the page in the app (Invoice paid → Paid screen). Buttons on the notification work as in the browser:
  a page button opens its page, a server button runs `push-actions/{token}/{action}` with the app's session.
- Permission asked on the first start; the token is sent after sign-in and dropped on sign-out.
- `google-services.json` from GitHub Secrets (`GOOGLE_SERVICES_JSON_BASE64`); the Firebase service account key from
  `.env` (`FCM_SERVICE_ACCOUNT_BASE64`, FCM HTTP v1). Without the key only browser push goes.

#### 7.19.2 Invoices, receipts and review requests: email only

- Invoices, receipts and Google review requests are sent by email only; no SMS anywhere (Paid screen, invoice page,
  job page / inbox templates, the review request after sending or after payment, the assistant's Confirm & send).
- Paid screen → Send receipt: the email field (the customer's email filled in; empty when there is none, typed there
  and saved to the customer); Send is off until there is a valid email. "Request review" with a location stays,
  ticked by hand, for any customer: the review block (text and picture) goes inside the receipt email.
- Sending an invoice: by email with the same field; a typed email is saved to the customer when they had none.
- The review request (after an invoice is sent or paid): email field instead of phone; the email gets the review
  block with the picture.
- The soft SMS payment reminders on open invoices stay as they are (§7.17.7).

#### 7.19.3 "Booked" sheet

- The "Booked #… · Today" sheet after a booking no longer gets lost when a background request (the nearby windows
  lookup) reaches the server between the booking and the next page: background JSON requests keep the page's flash.

### 7.20 Lines and taxes on New charge (owner's task of November 22)

- New charge (and a job's quick invoice) is a list of lines, each a card: Description (voice through the keyboard's
  microphone), Amount, and a large tick per company tax (e.g. GST 5 %, PST 7 % — the company's own default rates,
  never hard-coded). A new line has only the first of the company's taxes ticked; the person changes the ticks on
  each line. No line types and no automatic ticks. A trash button (top right) removes a line when there is more than
  one; "+ Add line" adds an empty line and puts the cursor in its Description. The screen opens with one empty line.
- "With tax / Without tax" applies to all lines: without tax, each line's ticked taxes are added on top; with tax, the
  line already contains its ticked taxes and code takes them out (the total is what was typed).
- All money is worked out by code in minor units; each tax is rounded once, on the total, not line by line.
- Totals: Subtotal, each tax only when at least one line has it, Total; the Charge button always shows the Total,
  which is the amount sent to Square.
- Empty lines (no description, no amount) are left out; a line with an amount and no description is "Service".
- The invoice keeps each line (description, amount, its taxes) and the tax amounts; the receipt email lists every
  line, then Subtotal, the taxes and Total; the tax reserve counts the taxes from them.
- Close by voice: the AI makes one line per piece of work, part or material with its amount; each line gets the first
  company tax ticked; the ticks are changed in the preview.

### 7.21 Android app and the Square reader inside it (owner's task of November 22)

- The Android app (Capacitor, `android/`) opens the live site inside itself: same sign-in, screens and design; name
  "Doctor Appliance", the PWA's icon and splash colour; minimum Android = the Square Mobile Payments SDK's (API 28).
- Everything the PWA does works in the app: push through Firebase Cloud Messaging (the server sends each alert to
  the browser / PWA and to the app; a tap opens the screen), voice input with Android's own speech recognition
  (EN / RU as in the browser), camera and photo picking, Call, Navigate, location for On my way. The Android back
  button does what the ← arrow does (an open sheet closes first; on a main screen the app goes to the background).
- Every merge into `main` builds a signed APK (GitHub Actions; key in GitHub Secrets) and puts it on the server: page
  `/android` (Owner only) with Download and the version; the app checks the version on start and shows "Update
  available" with Download.
- Square: the server gives the app the company's Square access token and location only through a signed-in endpoint
  for the company's people who take payments. A connection without the in-person permission shows "Reconnect
  Square" in Settings → Payments. Settings → Payments → Card reader: pair (Bluetooth search), status, battery, Forget
  reader; Bluetooth and location are asked when needed.
- Take payment: "Card" is the first and most visible button (the only one with the glow), before Cash and E-transfer,
  only in the Android app; a browser / PWA shows a small "Card reader works in the Android app" line (a link to
  `/android` for the Owner). The same Card comes from New charge (Charge) and from a job's invoice.
- Card: the SDK takes the Total (company currency) by tap, chip or swipe; "Tap, insert or swipe card" and Cancel.
  Square gets `reference_id` = the invoice number (a charge without a booking takes the next invoice number at Card;
  Try again keeps it) and `note` = the job description; never the customer's email or phone (no Square receipts).
- Success: the server reads the payment from the Square Payments API by its ID and marks the invoice / job paid
  (method Card) only when it is COMPLETED and for exactly the Total; one payment ID pays once. It keeps the payment
  ID, card brand and last 4 digits. Then the same Paid screen as Cash / E-transfer (receipt email, optional review
  request with a location).
- Declined card or reader error: a plain message and Try again; the invoice stays unpaid. A Square error never
  changes the invoice.
- No internet: Card stays pressable and says "No internet — card payment needs connection"; no offline payments.

### 7.22 Booking buttons only in "+" (owner's task of November 23)

- Quick booking and Book customer are shown only in the menu of the round "+" (on every screen, phone and computer;
  Book customer opens on the day the calendar shows).
- No screen shows them itself: not Today, not Jobs, not Calendar (Day, Week, Map), not the sidebar or More.
- The freed space is not filled: on the calendar the Day / Week / Map row and the date navigation sit right under
  the header.
- Unchanged: the N key (Book customer on a computer), a tap on an empty calendar slot, New job on a customer's page.

### 7.23 Jobs without tabs (owner's task of November 23)

- Jobs has no Open / All / Deleted tabs. It opens on the open (unfinished) jobs sorted by urgency; search and the
  filter chips (No time, Overdue, Drafts, No address and the rest) are unchanged.
- "⋯" in the Jobs header holds the sort and two modes: **All jobs** (every job) and **Deleted** (the trash, with the
  number of deleted jobs when it is above 0).
- In All jobs and Deleted a line under the header names the mode; its ✕ goes back to the open jobs.
- The count under the header ("1 job") is the count of the mode shown.
- The trash is unchanged: deleted jobs are kept 30 days and restored with one tap. Only the Owner and Admins delete and
  restore jobs (December 28).

### 7.24 Deleting jobs, no Cash on hand, Statistics, My expenses, Close by voice (owner's task of November 24)

#### 7.24.1 Deleting a job

- Any job in any status (test, completed, with an estimate, invoice, payment, texts, parts) is deleted with one
  Delete: one confirm "Delete this job?" → Delete; no reason is asked.
- The job goes to Deleted (Jobs → "⋯" → Deleted) for 30 days. Its estimates, invoices, payments, cost lines, parts,
  trips (mileage), tasks and job expenses go to the trash with it at the same moment and come back with it on Restore;
  they are not listed separately in Deleted items. Records deleted on their own earlier stay deleted. Texts stay in the
  customer's conversation (they belong to the thread). Nothing blocks the delete any more.
- Deleted jobs and everything deleted with them are out of Statistics, the tax reserve and "Not completed jobs".

#### 7.24.2 No Cash on hand

- The Cash on hand line and page are removed from My Jobs, More and Expenses & taxes. Since December 26 (§7.33) cash is
  shown in the job, on the Technicians screen, in the technician's cabinet and on the technician's card on Today; no
  other screen gets the line back. The cash of a period is in Statistics (money by payment method).

#### 7.24.3 Fields for Statistics

- Payment method: Mark as paid offers E-transfer (Bank transfer outside Canada), Card, Cash; one must be picked.
  The card reader and online payments are Card by themselves; Close by voice fills the method from what was said.
  Older check / crypto / other payments are counted as "Other".
- Job appliance type (optional): Washer, Dryer, Dishwasher, Refrigerator, Freezer, Range/Oven, Cooktop, Wall oven,
  Microwave, Range hood, Other. Job brand (optional, the appliance manufacturer). Both are taken from the job's
  appliance (quick booking, texts read by the AI and the rating plate photo fill the appliance), read from the
  problem text when the words are clear, filled by Close by voice, and set by hand on the job page ("For
  statistics"). A value chosen by hand is never overwritten.
- Customer source (optional, on the customer): Google, Website, Repeat, Referral, Other. A customer with an earlier
  job becomes Repeat by itself when no source was chosen. Older finer sources stay and are counted in these groups
  (Google Business Profile / Google Ads → Google; directories, Facebook, manufacturer, property manager → Other).
- "Only diagnostic" on the job (diagnosed, not repaired): set by itself when the job is closed as Customer declined
  or Unable to repair; changed on the job page.
- City: from the job's address.
- Existing jobs got the type and brand from their appliance, or from the description, notes and model where the
  words are clear; the rest stays empty.

#### 7.24.4 Statistics

- More → Statistics, the Owner only. It replaces Reports (the old address opens it); the earlier reports (company
  profit, revenue by brand / technician / job type, estimate conversion, callbacks, no-charge jobs, expenses CSV,
  receipts ZIP, tax reserve CSV) are under "More reports". Sources and the average ticket are not repeated there.
- Period on top: This week (Mon–Sun), This month, Last month, This year, Last year, Custom (from–to). Company time zone.
- Money is counted from payments by the date received (company currency; voided and deleted ones left out; invoices
  imported from Square count as Card). Jobs by the date they were completed (cancelled left out).
- Blocks (volumetric cards; an empty one says "No data for this period"):
  a) Jobs per day: average for weekdays (Mon–Fri), weekend (Sat–Sun) and the whole week, each over the days with at
     least one completed job; the number of completed jobs.
  b) Money by method: E-transfer, Card, Cash and the total; each tax in it by name (e.g. GST, PST); CSV export (one
     row per payment: date, invoice, method, amount, each tax, currency).
  c) Repairs by appliance type (only-diagnostic jobs left out), most first.
  d) Average ticket (invoiced without taxes, jobs with an invoice): overall and by appliance type.
  e) Brands: jobs by brand, most first.
  f) Customer sources: new customers (added in the period) and money received, by source.
  g) Cities: jobs and average ticket by city.
  h) Repeat customers: share of the period's customers who had an earlier job; jobs marked "Possible warranty"
     (§7.16.13, at the time the job was booked).
  i) Revenue by month: 12 bars up to the period's end (payments received), each with the % change to the month before.
  j) Only diagnostic against repair: count and share.
  k) Time to complete: average days from booking to completion, without and with waiting for parts.
  l) Profit per job: invoiced without taxes − the cost of the parts tied to the job (invoice lines, job costs and job
     expenses); average and total.
  m) Busy days: completed jobs Mon … Sun.
  n) Unpaid invoices issued in the period: count and amount still owed.

#### 7.24.5 My expenses of a job

- Every job has a "My expenses" block: what the company paid itself for the job (a part bought on the way, parking).
  Never shown to the customer: not on the invoice, estimate, receipt, texts or PDFs.
- One total without a name, or several lines (name + amount, e.g. "Pump — 60", "Parking — 10"); the block adds them up.
  A line without a name is "Expenses for job #N". Amounts are what was paid (taxes included).
- Each line is an ordinary business expense (Expenses & taxes) with the job's `service_job_id`, in the category
  "Job expenses" (made on first use): one record, seen in the job and in Expenses & taxes, never counted twice. A
  receipt photo expense with a job chosen shows in that job's block. The lines go to the trash and back with the job.
- The Owner sees every line (with who entered it); a technician assigned to the job sees, adds, edits and removes only
  their own lines; nobody else sees the block. The old expenses list under Costs & profit is gone (profit still counts
  the lines).

#### 7.24.6 Close by voice: invoice and My expenses, Confirm & send

- From one voice message the AI fills the note, the invoice lines (what the customer pays: work, parts, prices), My
  expenses lines (what the technician bought themselves and for how much), the status, whether it was paid and how
  (E-transfer, Card, Cash), the appliance type and the brand. A line the AI is unsure belongs to the invoice or to the
  expenses is marked "check" in the preview.
- The preview shows blocks: invoice, my expenses, payment, status (with the part to order, appliance type and brand);
  every field is editable, lines can be added, removed and moved between the invoice and My expenses. Taxes and totals
  are calculated by code (the server), never by the AI.
- One main button "Confirm & send": saves everything; an unpaid invoice is texted to the customer with its online page
  and payment link; a paid one gets the receipt by text (amount, invoice number, link). Beside it "Save only" saves
  without sending. Nothing is saved or sent before one of them is pressed. A text that cannot go (no phone, no SMS
  number) is reported in the message after saving.

### 7.25 Awaiting payment, invoice opens, the review reminder, one Today feed (owner's task of November 25)

#### 7.25.1 Job buttons
- **Problem at the top.** The job's problem stands right under the customer-and-address block, above Parts,
  Instructions and the tabs: an amber volumetric card with a warning icon, "Problem", the text large and bold with its
  line breaks. A tap opens the job's edit sheet with the cursor in the problem field. An empty problem shows the same
  card, paler, with "+ Add problem". The Job tab no longer repeats it. On the Today / My Jobs cards the problem on the
  "Appliance · problem" line is bold and darker.
- At the bottom of the Job tab, after My expenses: one block of five buttons of one size and style (about 44 px), each
  with its icon — New estimate | New invoice, Take payment | Close by voice, Hand to technician. Nothing else on the
  job page offers them. The Job tab ends with room for the round "+", which covers no button and no Total.

#### 7.25.2 Status "Awaiting payment"
- When an invoice is sent (email, or text from Close by voice) and money is owed on it, the job moves to **Awaiting
  payment** by itself; a visit still on the way or under way is finished. A job in the parts flow (Need to order parts,
  Waiting for parts, Parts ready) keeps its status. Sending an estimate changes nothing.
- An awaiting-payment job is not on Today (My Jobs) or the calendar.
- When every invoice of the job is paid in full (balance 0; online through Square, the reader, cash, e-transfer), the
  job becomes **Paid** by itself, with no manual step. While one sent invoice is still owed, it stays Awaiting payment.
  A voided invoice no longer counts.

#### 7.25.3 Awaiting payment in the top strip
- An orange chip "Awaiting payment N" beside the other counters, shown even at 0, for people who see invoices.
- Its list: the sent invoices of those jobs, oldest sent first; each row: customer, invoice number, amount owed, days
  since it was sent ("5 days") and Sent / Opened {date, time} / Paid. A tap opens the job. A paid job leaves the list
  and the counter by itself.

#### 7.25.4 Invoice opened
- The invoice link given to the customer is /i/{token}: it records the first and the last time it was followed, then
  opens the invoice page with Pay online. No open pixels; only a click counts; people signed in to the app are not
  counted. "Opened {date, time}" shows on the invoice in the job and in the Awaiting payment list. Paid / Unpaid come
  from payments in the app and Square webhooks.

#### 7.25.5 Review reminder
- Only for jobs where a review was requested by hand (the review request, or "Request review" on the Paid screen).
- Every review link in the invoice, receipt and review emails goes through /r/{token}/{location}; the first click is
  kept on the job.
- 24 hours after the job was paid in full (and after the request), one separate email with the same text, picture and
  location goes to the customer, only if no review link of that job was clicked in any email. Once; email only; no
  other reminders. The wait is `REVIEW_REMINDER_DELAY_MINUTES` (1440) for tests.
- The job shows Review requested / Review link clicked / Reminder sent.

#### 7.25.6 Today: one feed of jobs and to-dos
- No two columns and no Jobs / To Do toggles. One feed in time order with All / Jobs / To Do above it; All every time
  the screen opens.
- A to-do card: light yellow with a yellow stripe (job cards have a blue one), "TO DO" on top, a round tick (done
  without opening; done ones are crossed out and go to the end of the day), the type icon (🛒 shop / parts, 🏠
  personal, 📞 call; picked when it is made, 🏠 by default), the title, the time or "Anytime", the address with
  Navigate. No customer, phone or amount.
- To-dos without a time are a block at the very top of the day. An undone to-do moves to the next day at midnight with a
  red "Carried over". A tap opens the to-do's own page with every detail (Done, Edit, Delete).

#### 7.25.7 Closed jobs leave Today
- "Close job" writes Completed into the job itself (then Paid / Awaiting payment by its invoices). Today's visit not
  marked as started is marked done with it; visits on later days are called off.
- Today (My Jobs, any day) shows only jobs not closed; closed jobs (Completed, Invoiced, Awaiting payment, Paid, or with
  a close date) show under Completed only; a visit still on the way / in progress stays (for Finish). The open jobs
  list already leaves them out.
- A job whose invoices are all paid in full closes by itself as Repaired, unless a visit is on the way or in progress,
  a visit is booked later, or the job waits for parts / the customer or is on hold. A status set by hand and Finish
  visit (which closes with the technician's outcome) do not trigger it.
- `jobs:close-finished` (once, `--dry-run` first): moves closed jobs whose status stayed open to Completed and closes
  fully paid jobs not closed yet; prints the job numbers.

### 7.26 No required fields, jobs without a time, one search (owner's task of November 25)

**No field is required anywhere. Jobs without a time and without a date are always seen in the calendar and on
Today. The search finds any job.**

- Every create / edit form saves with any fields empty: booking and job, To Do, parts and job cost lines, customer
  (address, phones, emails, appliances), estimate, invoice, New charge, expense (and My expenses), mileage, marking a
  payment (method included), visit. Formats (number, date, phone, email) are checked only when the field is filled.
  Save is always active; there are no required marks.
- Empty values get a stand-in: a to-do, part, line or expense without a name is "Untitled"; a job's customer without a
  name is "Unnamed customer" (texts to the customer use no name); no date is today; no amount is 0 (a payment: the
  balance, method "Other"); no expense category is "Other"; no brand / job type is the company's first ones; a line
  without quantity is 1.
- A save that fails (server error, no network) shows a large red message; the form stays open with what was typed.
  A saved form shows "Saved" with an Open button.
- "No time" = an open job with a day but no visit with a time (`service_jobs.planned_date`). It shows on that day: a
  "No time" strip above the hours in the calendar (day and week; the calendar has no month or list view), first on
  Today and on My Jobs marked "No time". A tap opens the job (set a time there); dragging it onto the hours books that
  time. A visit with a time clears the day.
- "No date" = an open job with neither a day nor a visit (not waiting for parts / the customer, not on hold). It shows
  in a "No date" group at the top of Today and My Jobs (today) and above today in the calendar until it gets a day.
- Both are in the morning summary and the morning SMS and in the counters of Not completed jobs (No time).
- Search (Jobs, Calendar, Customers): every job in any status, with or without a day or a time, and deleted ones
  (marked "Deleted", for people who see the trash). By customer name, phone in any format (spaces, brackets, +1 or
  none), address, city, problem, notes, appliance type, brand, model and serial, job number, invoice and estimate
  number; part of a word, any letter case, from the first letter or digit.

### 7.27 Fix any data, booking confirmation, reports with photos, the app's microphone (owner's task of November 25)

**No field is required anywhere. Any saved field can be corrected at any time; a customer's address is corrected and
deleted. Every booking automatically sends the customer a confirmation (SMS + email) with the cancellation policy; all
texts, the hours and the fee are edited in Settings → Company → Booking confirmation. Jobs without a time and without
a date are always seen in the calendar and on Today. The search finds any job. A report with photos is in the
invoice / estimate (it goes to the customer in the PDF attachment) and separately per job. The app's microphone with
RU / EN, independent of the keyboard.**

- **Fix any data.** Every saved field of every record can be corrected in any status: customer, addresses, job (day,
  time, window, technician, address, problem, appliance, status, notes), estimate, invoice (sent, paid or void),
  payment (amount, method, date; a provider's payment keeps its amount, method and transaction), expense, mileage,
  To Do, part, report, note. Nothing is locked by a status; only what came from the payment provider stays as it came.
  A paid invoice corrected below what was paid owes nothing more. Sending, deleting and taking payments keep their own
  rules (a void invoice takes no payment; a signed or invoiced estimate is not deleted).
- **Addresses.** Each address of a customer has a pencil (with address suggestions) and a bin. A correction changes the
  address on every open job; closed jobs and jobs with a sent invoice keep the address as it was (they move to a
  hidden copy). Deleting an address of an open job puts the job at the customer's one other address, else no address.
  On the job page a tap on the address offers the customer's addresses, "Edit this address" and "+ New address".
- **Resend.** A sent invoice or estimate that was corrected shows a large "Resend" until it goes again.
- **Change log.** Every correction is logged (who, when, field, old → new): customers, phones, emails, addresses, jobs,
  visits, notes, parts, cost lines, reports, estimates, invoices, payments, expenses, trips, To Do.
- **Booking confirmation.** Every new booking (Finish booking, quick booking, the assistant, a booking from an SMS,
  online booking) sends the confirmation by SMS and by email when there is one; Save as draft sends nothing. A
  reschedule sends it again only with "Notify client" ticked. Default text: "Hi {first_name}, this is {company_name}.
  Your appointment is confirmed for {day}, {date}, {time_window} at {address} for {appliance} service.
  {cancellation_policy} Reply to this message or call {company_phone} if you need to make any changes." The policy:
  "We require {cancellation_hours} hours cancellation notice to avoid an {cancellation_fee} service call charge.",
  without a fee "... to avoid a service call charge." No time → "exact time will be confirmed shortly"; no day → "we
  will confirm the date and time shortly"; no address / appliance → that part of the sentence is left out, never an
  empty gap or "null". The fee is shown in the company's currency. The email is in the invoice style: logo, the
  appointment in a block, the policy on its own line. The SMS shows in the customer's SMS chat; how the SMS goes
  follows the company's SMS setting (Automatic / From technician's phone / Off).
- **Settings → Company → Booking confirmation:** Send booking confirmation, By SMS, By email (all on), SMS text, email
  subject ("Appointment confirmed — {company_name}"), email text, the two policy texts, cancellation notice hours (24)
  and fee (85, may be empty), tap-to-insert placeholders, a live preview of the SMS and the email, "Reset to default"
  per text and "Send test to me" (the person's own phone and email). The owner's companies have 24 hours and 85.
- **Job page:** "Confirmation sent: SMS ✓, Email ✓, {time}" with "Resend confirmation"; a red line with the reason
  when it did not go (no phone and email, an SMS or email error).
- **Report in the invoice / estimate:** "+ Add report" under the lines opens a Report block (✕ removes it): text with
  the microphone, "Translate to English" and "Write with AI" (AI_MODEL_ASSISTANT: the job's notes and the text → a
  clean English report: diagnosis, findings, work performed, recommendations), and photos: "+ Photo" (camera or
  gallery, several at once) and the job's photos with ticks, a caption under each, remove and reorder. Photos are
  shrunk to 1600 px JPEG upright (EXIF) and saved among the job's photos too. The PDF gets "Service report" under the
  totals: the text, then photos two in a row with captions, over as many pages as needed; the PDF stays under 8 MB
  (photos are shrunk further when needed). The email carries that PDF attached and the link to the online page,
  which shows the report and photos too. "Preview PDF" and "Download PDF" on the form. An invoice made from an
  estimate takes its report and photos.
- **Job report:** "Report" on the job page (next to New estimate / New invoice): location (the company's locations,
  each with the distance to the job), customer, address, appliance (type, brand, model, serial), date, technician,
  description and photos as above, an optional customer signature. All filled from the job, all editable. PDF in the
  invoice style (logo, the location's address, phone and tax number), under 8 MB; sent by email (PDF attached) or
  SMS (a link to the PDF); kept under the job's Files; a job can have several.
- **The app's microphone** sits under every multi-line text field (Web Speech API; Android's own recognition in the
  app). Tap to record, tap again to stop; words go in at the cursor and nothing typed is replaced. RU / EN next to it
  is saved for the person and used in every field (the owner's companies start on RU). "Translate to English"
  (AI_MODEL_BOOKING) under fields whose text goes to the customer (report, SMS reply, invoice / estimate notes,
  booking confirmation texts) replaces the text; "Undo" puts the old text back.

### 7.28 One window to close a job, receipt and review, Today as the start (owner's task of November 26)

- **Today is the start.** Every start of the app opens Today (the day's jobs, `/today`): the PWA (`start_url`), the
  Android app (it loads the site root, which redirects to Today), sign-in (Owner, Admin, Technician; a page asked for
  before signing in is not reopened) and the logo. `/my-jobs` redirects to `/today`; the morning summary screen moved
  to `/today/summary`. A job is listed once on Today (two visits of one job show one card).
- **Close job window.** "Complete" on the job page and "⋯ → Close job" open the same bottom window "Close job" with big
  one-tap buttons: Paid — Cash, Paid — E-transfer (Bank transfer outside Canada), Take card payment (the Square reader;
  after the payment back in the window on "Receipt & review"), Send invoice (the invoice email opens; as before the job
  moves to Awaiting payment) and No charge. "Declined, unable to repair or another outcome" opens the earlier outcome
  dialog. An optional note with the microphone (RU | EN) goes to Work done.
- **Amount.** A job with an unpaid invoice shows its total; Cash / E-transfer pay it in full with that method. Without
  an invoice: lines as on New charge (description + amount without tax, "+" adds a line, a tick per company tax, all of
  them shown); taxes are added on top and the total is worked out by code; the invoice is created and paid at once.
  The amount is optional: empty closes the job without an invoice.
- **Receipt & review** (after Cash, E-transfer or a card payment): Send receipt (off by default) and Request review (on
  by default) with the location (the one the person picked last time first). With a switch on and no customer email,
  an email field shows; the email typed is saved to the customer. Without an email nothing is sent and the job still
  closes. Both on: one email (the receipt with the review text and picture); Request review only: the review email;
  Send receipt only: the receipt; both off: nothing. No charge shows only Request review. Send invoice has no such step.
  One button: Done.
- **Done.** At once: the payment recorded, the open visit finished, the job Completed (then Paid by its invoices),
  Not completed jobs and Awaiting payment counted again, Today opens. The emails go from the queue afterwards. The
  same Done sent twice (double tap, retry) is applied once (`service_jobs.close_request`): no second payment, invoice,
  email or job.
- **Other ways to pay close the job too.** Take payment on the job page (reader, Cash, E-transfer) → the Paid screen
  shows "Receipt & review" → Done → closed → Today (a Walk-in charge keeps the details form). A payment the customer
  makes online closes the job by itself, even with a visit on the way or in progress (finished at the payment time).
  Close by voice (Confirm & send or Save only) closes the job and opens Today. A reopened job with a visit booked after
  the payment is not closed by the payment of its old invoice. A refund does not reopen a job.
- **Paid jobs left open.** `jobs:close-paid` (also run once by a data migration): every open job whose invoices are all
  paid and that has no visit booked after the last payment is closed, its open visit finished at the last payment's
  time; written to the change log (`job.closed_paid`); no email or SMS. Jobs waiting for parts / the customer or on
  hold are listed, not closed.
- A job closed with No charge is not counted in "No invoice" (nothing to invoice); one closed without an amount is.

### 7.29 Lists, search, sending to several emails and by SMS, keyboard in the line window (owner's task of December 5)

- **Parts never hide a job.** A job in any parts status (Need to order parts, Waiting for parts, Parts ready) stays in
  Jobs (open), on Today / My Jobs on its day, in the "Not completed jobs" counters and in search until it is closed.
  The parts status is a label on the card.
- **Search finds every job** in any status (new, scheduled, in progress, overdue, without a day or a time, parts,
  awaiting payment, paid, closed, deleted) by first or last name, part of a word, address, job / invoice number and the
  phone. A phone is compared on its 10 digits: a leading "+1" / "1", spaces, brackets and dashes are ignored in the query,
  and numbers stored with or without "+1" are found alike. Every job of the matching customer is listed with its status.
- **Booking suggests saved customers** while the name, last name or phone is typed (Book customer, New job; the
  assistant and Quick booking go through the same form): name, phone, address; a tap fills in the customer.
- **Send window** (invoice, estimate, report, receipt, review request): the customer's emails as ticks (the primary one
  ticked) plus "Add email"; channels Email and SMS, both on by default when the customer has an email / a phone (SMS
  only in the Automatic SMS mode). Send goes to every ticked email and / or by SMS. Every email typed is saved on the
  customer (the first one becomes primary); the next send and the next booking fill it in.
- **SMS of a document**: a short text with the link to its online page (invoice, estimate, report, receipt), no
  pictures; the invoice and receipt texts end with a review line and the review link. The review request (and its one
  reminder, when the request went by SMS) is a short text with the location's tracked review link. Sent from the company
  number (Telnyx), seen in the customer's SMS chat. The texts are edited in Messaging settings (Invoice link, Receipt,
  Service report link, Review request).
- **Completed** (My Jobs and the closed statuses in Jobs) is ordered by the time the job was closed, the last one first.
- **My Jobs / map day row**: [Day | Completed] and ‹ day › on one row, no calendar icon; only the calendar page picks any
  date (its separate icon).
- **Line window** (invoice / estimate Part, Labor, Service…): − / + at Qty and taps outside the fields keep the cursor
  where it is, so the keyboard stays up; it closes with Done, ✕ or the keyboard's own key.

### 7.30 Search over every date, "Part needed" at booking, review request in the inbox (owner's task of December 8)

- **Every job search looks at every job of the company**: any date (past, future), without a date or a time, open,
  closed, overdue, with or without parts, and in the trash. On My Jobs (Today) the search also finds to-dos. While the
  field has text, the chosen day, "‹ Today ›", Day | Completed, All | Jobs | To Do and the "Not completed jobs" bar do
  not narrow it; clearing the field brings the chosen day and filters back. The search runs on the server and reads the
  customer's and the tenant's name and phone (any format, last 4 digits), house number, street, address, city,
  problem, appliance, brand, model, notes, job and invoice number — part of a word, any case. Order: open jobs (nearest
  date on top, those without a date last), then closed (newest first), then the trash. Each result: the visit date (or
  "No date"), a status label and the job number; a tap opens the job. Over the results: "N jobs found — all dates".
  The same on Jobs, the calendar and the assistant (`find_jobs`).
- **"Part needed" at booking** (Quick booking, Book customer, New job, assistant, booking from a photo or an SMS, Edit
  by voice): when a part is added ("+ Add part") or the text says a part is needed ("need a part", "part needed",
  "order a part", "нужна запчасть", "заказать деталь"…), the job is saved as **Need to order parts** at once; a part
  named (name, number) goes to the job's parts and to Parts → To order. The status is shown in the form before saving
  and can be taken off. The job keeps its day and time in the calendar and on Today and is counted under "Need to order
  parts" in "Not completed jobs".
- **Review request email** (when and to whom unchanged; email only): a personal note, not a mailing — from
  "{owner's first name}, {brand}" ("Alex, Doctor Appliance"), Reply-To the same address; subject "{first_name}, quick
  favor" (without a name "Quick favor from {brand}"); the owner's text as it is, signed "Alex, Doctor Appliance";
  text/plain plus the simplest HTML (paragraphs and bold only: no pictures, logo, buttons, colours, layout tables or
  footer); one link, the Google review link itself (no tracked link, no click counting in the email); no bulk-mail
  headers (List-Unsubscribe, Precedence, campaign headers), no tracking pixel. When a receipt was emailed to the same
  address, the request is a reply in that conversation ("Re: {receipt subject}", In-Reply-To / References = the
  receipt's Message-ID). The From address is the company's own when it is on the sending domain, else the sending
  address (`MAIL_FROM_ADDRESS`); SPF, DKIM and DMARC of that domain must pass.

### 7.31 Who pays, two addresses, week grid, one schedule per person, jobs together, phones and WhatsApp (owner's task of December 23)

- **Always light.** No dark styles exist in the app. Text contrast is at least 4.5:1.
- **Week** opens first: seven days across and the hours down on a phone (360 px, no sideways scroll) and a computer. A
  job is a coloured block as tall as its time (time, customer); overlapping jobs stand side by side; "No time" jobs are
  thin bars above the hours; today is marked with a line at the current time; a tap on a day opens Day; dragging moves
  a job.
- **Each person apart** (Day, Week, Map): buttons "All", "Me", then every technician. "All" is one grid per person, mine
  first, the others by name, with the name and the number of jobs; people without jobs or tasks in the period are left
  out, "Unassigned" shows only with jobs. A chosen person without jobs: "No jobs". The choice is kept on the device.
  Owner and office see everyone, a technician only their own schedule.
- **Together**: several people on one visit, ticked wherever a technician is chosen; "we go together with {name}" /
  "едем вместе с {имя}" by voice. "Hand to technician": "Hand over" or "Go together". It stays one job (status, notes,
  photos, invoice, payment), seen by each of them, marked "Together: {names}". Each gets a push when assigned, when the
  time changes and on cancellation (not for their own change); the customer is texted once. Transfer changes only the
  chosen person. Company statistics count the job once; payouts list it for each with a share of their own. A company
  with more than one active person is never "Just me" (`works_alone` = false).
- **Who called**: "Owner / Landlord | Tenant" beside the name in Book customer, Quick booking, New job and Edit job. A
  tenant is kept as the tenant of the address; switching the role keeps the customer, their jobs and invoices.
- **Job site address**, then **Bill to** (Customer, Landlord, Company; for a tenant also "Not added yet" and "Tenant
  pays"), then **Billing address** ("Same as job site address": on for the customer, off for a landlord or company), in
  this order and always in sight. The two addresses never change each other. None of it is required. A new company is
  saved and offered later; "Always bill {company}" brings it by itself.
- The payer is kept on the job (`service_jobs.customer_role`, `bill_to_kind`, `bill_to_customer_id`,
  `billing_same_as_site`) and starts every estimate and invoice, where it can be changed. The job page shows "Job site"
  and "Bill to"; without a payer "Landlord not added" and "+ Add landlord or company", and sending a document first asks
  "Add landlord", "Add company" or "Bill the tenant". Estimates, invoices, receipts, reports and review requests go to
  the payer; PDFs show "Bill to" and "Service address". The booking confirmation goes in full to the payer and without
  the cancellation amount to the tenant; Call, On my way and reminders go to the tenant when there is one.
- Quick booking (voice, text, photo, assistant) reads the role, "bill to {company}", "billing address …", "manager …" in
  English and Russian and keeps two addresses apart.
- **Phones** in full right under the address (Today, My Jobs, Jobs, calendar window, job page, booked window): a tap
  calls, a long press copies; tenant, landlord and (job page) company each on their own line. **WhatsApp**: a green
  button beside each number opens an empty chat (`https://wa.me/{digits}`); the Android app opens the installed WhatsApp
  or WhatsApp Business, or says "WhatsApp is not installed on this phone". No button without a whole number.

### 7.32 Technician's cabinet and payouts (owner's task of December 24)

- **Share, %**: each technician has their own percent, 0–100 with decimals, set by the Owner only. It fills itself in on
  every job of the technician at closing. Share = percent of the job's profit (invoices without taxes − the job's
  costs). For one job the Owner types another percent or an amount until it is paid out. A new percent counts for jobs
  closed after the change; "Apply to all unpaid jobs" (with a confirmation) gives it to every unpaid job, typed shares
  too. The first percent also fills the unpaid jobs without a share. A job opened again loses the filled share and gets
  the percent of its next closing. Without a percent the Owner sees "Set share".
- **Shared job**: each technician has a share of the same profit; together over 100% is a warning, never a refusal.
- **Review received** (Owner; a closed job, on the job page and in the technician's Jobs): date, bonus, note, all
  optional; on a shared job who gets it and how much. The bonus is its own line of the payout, can change until paid
  out and, after a payout, goes to the next one. The technician gets one push: "New review! +$20" or "New review!".
- **My cabinet** (technician, view only; second in More, a card with the result on Today; replaces My earnings): the
  settlement (§7.33: My share = shares + bonuses + money back for parts, for all unpaid time), Waiting for customer payment, "Need to close:
  N" or "All done", statistics, My jobs (All, Waiting for customer, Ready, Paid out), Payout history. The server sends
  the technician only their own share, bonuses and money back: no profit, costs, percent or other technicians.
- **Need to close**: a job not closed after its day (Close job), finished without an invoice (Create invoice), an invoice
  not sent (Send invoice) or without an amount (Add amount). Jobs waiting for parts, the customer or on hold are left
  out, and so are jobs closed without a repair or charge.
- **Statistics**: Records (best day, Monday–Sunday week and month: shares of jobs the customer paid, by the closing day,
  without bonuses and money back; a new one is congratulated once), Reviews, Jobs done with medals (10, 25, 50, 100, 250,
  500, 1000) and "7 more to 50", Total earned (shares and bonuses). A block without data is hidden. Never shown:
  comparisons, drops, red, callbacks, ratings between technicians, missed goals.
- **Technicians** (More, Owner only): the total to pay out and a card per technician; inside Overview (what the technician
  sees, and Share, %), Jobs (money of every job; share and bonus) and Payouts (everything unpaid, a period is optional;
  "Paid out" with ticked jobs, date, amount, method). A payout freezes its amounts; the same tap sent twice pays once.
  Team → Payouts opens the same screen.
- A share and the money back for parts are ready when the customer has paid and the job is closed (or its share was
  typed); on a job closed without a charge the money back is ready at once. A bonus is ready at once.

### 7.33 Cash with the technician and the settlement (owner's task of December 26)

- **Every window with Cash** (Close job, Take payment, Mark as paid, Close by voice) has two fields, none required:
  "Cash received" (the balance with taxes, can be changed) and "Who has the cash" (the technicians of the job and the
  Owner; by default the person marking the payment, and the job's technician when the office does it for them). Less
  than the balance is a part payment: the rest stays unpaid.
- **On the job**: "Cash: $315 · Anton", a row per cash payment. A tap changes the amount (the invoice's payment follows)
  and who has the cash, on closed jobs too. The office always can; a technician only their own cash, until it is handed
  over or settled. The old values are in the change log. Cash recorded before without a person says "Choose who has it"
  and counts for nobody until then.
- **Cash in hand** = cash received by the technician − handed over − settled in payouts, also from jobs not closed or paid
  in part. A cancelled payment, another method, a deleted job and a refund in cash change it at once. A refund in cash
  comes out of the payment's cash while its holder still has it, otherwise from the person giving it back. Cash with the
  Owner is not in the settlement.
- **Two amounts, job by job** (owner's task of December 28; they replace the single result). Due for a job = share + bonus
  + money back for parts. Out of the cash of that job the technician keeps what is due for it, never more than the cash.
  "Owes in cash" = the job's cash − what they keep; "By e-transfer" = due − what they kept. On a job that is not closed or
  is paid in part all its cash is owed until it is closed. Both amounts are added up over the unpaid jobs and are never
  taken off each other. One calculation (`TechnicianLedger::settlement`) for every screen and for the payout. Shares,
  records and statistics do not depend on cash.
- **Owner** (Overview and Payouts): "Send to Anton by e-transfer: $214.76" and "Anton owes you in cash: $46.75", the same
  size, always both, also at $0.00; below in small print Technician's share, Parts paid back, Cash collected, Anton keeps
  from cash. A tap on an amount lists the jobs (date, customer, number, cash collected, keeps, hands over, by e-transfer);
  the totals of the list are the amounts of the card. Every card of Technicians shows both amounts.
- **Cash handed over** (Owner only) starts with what the technician owes, not all the cash. The entry records the jobs the
  cash came from: first what is owed, oldest job first; anything over it comes out of what the technician kept and is
  added to the e-transfer. A part is possible, and undo puts everything back.
- **Paid out**: share, parts paid back, kept from cash, "Send by e-transfer", and on a line of its own "Anton still owes
  you in cash". "Deduct cash owed from the transfer" is off by default; on, it takes the debt off the transfer (never more
  than the transfer) and settles it in the same step. A payout settles only the cash kept on its jobs. Jobs with a
  transfer of $0 can be closed by a payout too. History: share, parts paid back, kept from cash, taken off for the debt,
  transferred, method. The same tap sent twice pays once.
- A payment cancelled after it was settled leaves the past payout as it is and is evened out later. Payouts made before
  December 28 keep their amounts; cash handed over or settled before counts and is not asked for again.
- **Technician** (the card on Today and My cabinet): "You will receive by e-transfer" and "You owe the company in cash" with
  the same list, only their own money. No profit, percent or other technicians reach their device; a debt is never red.

### 7.34 Who bought the part, the invoice before payment, corrections by technicians, filters (owner's task of December 28)

#### 7.34.1 Who paid

- "Who paid" replaces the tick "Paid by technician": "Company" or a technician by name (those of the job first). It is on
  every line of its own: My expenses, the cost of a part or material on the invoice, the job's other costs, Close by
  voice, and an expense from a receipt photo linked to a job. Default: the office → Company, a technician → themselves.
  The Owner and Admins choose anybody, a technician only themselves or the company.
- The cost always comes off the job's profit before the shares, whoever paid. Bought by a technician: the full amount with
  tax is paid back to that technician on top of the share, also when they are not on the job (then without a share) and
  whoever entered it. Bought by the company: nothing is paid back.
- One purchase counts once: the same amount in an expense and in a part's cost shows "Same part entered twice?" with
  "Remove one"; saving is never refused.
- Each line on the job says "Paid by Anton" or "Paid by company". The Owner's "Settlement for this job": invoice without
  taxes, parts, profit, percent, share, parts paid back and to whom. The buyer can be corrected until the money is paid
  back; then it says "Paid out". Changes are in the history.
- Older lines: ticked and entered by a technician → that technician; ticked and entered by the office → the job's only
  technician, or with several the Owner is asked "Who paid?" and nothing is paid back until answered; not ticked → Company.

#### 7.34.2 The customer's invoice before payment

- With "Lock until paid" the page and the email show the appliance (type and brand), the job's address, the lines under
  Labour, Parts and Materials (text, quantity, price), discount, subtotal, each tax, total, paid, balance, the warranty of
  each labour and part line, the warranty terms and Pay. An invoice without lines shows the job's description.
- Until it is paid in full the work report, photos, PDF and part numbers are not sent to the customer in any way: page,
  its data, email, receipt of a part payment or direct link. After payment everything opens at the same link. The cost,
  supplier, internal lines and notes and the buyer of a part are never shown.
- It applies to unpaid invoices sent before, by their old links; nothing is sent again. "See what the customer sees"
  before sending opens the same page.

#### 7.34.3 Corrections by technicians, history, notice

- **Can edit jobs** (Owner → Technicians → technician; on for everyone at first, only the Owner changes it): on the jobs
  they are assigned to, open or closed, a technician corrects the customer's name, phones and email, the address, unit
  and gate code, tenant, appliance, problem, notes, and the date and time (on a closed job: of its last visit). It is a
  right of its own (`ServiceJobPolicy::correct`), not `update`: no deleting, restoring, handing over, assigning, shares or
  payouts. With it off a technician still fills in an empty address, brand, model or serial. Nothing goes to the customer
  without its box ticked.
- **History** of a job is open to everyone who can open the job: who, when, the field, old and new value; also the
  customer's name, contacts, address, tenant and appliance when they were changed from this job (not from another one).
  Costs, the company's expenses, profit, percent, shares, bonuses and payouts are for the Owner only (a technician sees
  their own expenses); the server leaves them out. Entries cannot be changed or deleted. The company's change log and the
  history of other records stay the Owner's.
- **Notice**: "Anton changed job #1107 (Shez): phone, address", a push and a notification to the Owner that opens the job's
  History. Corrections of one job by one technician within 5 minutes are one notice. Filling in what was empty on the
  rating plate and the Owner's own corrections send none.

#### 7.34.4 Filters of the job search

- "Filters" with the number of filters on, next to the search field of My Jobs, Jobs and the calendar: Status (Open /
  Closed / All), City, Brand of the appliance, Appliance type, Technician (office only), period From – To. They work
  together, with the text or without it. City and Brand are lists of what is in the jobs the person may open, with a
  search. Each one is a chip over the results; "Clear all"; the number of jobs found.
- A misspelt brand is found ("Bloomberg" → "Blomberg"), after the exact matches.

#### 7.34.5 Warranty and tax on parts

- Defaults of a new company: labour 12 months, parts 3 months. "3 months · 12 months · Custom" (days, weeks, months) for
  parts stands on the invoice and estimate as soon as there is a part, on each part line and in the settings. A price
  book item's own warranty comes first; an invoice from an estimate takes the estimate's; saved documents keep theirs.
- New lines get the default taxes of their type on every path (form, price book, the job's parts, Close by voice,
  assistant, "+"): a tax can apply to parts by default and not to labour (Settings → Taxes). Changing a line's type
  brings the defaults of that type unless the taxes were ticked by hand. Lines without a type (New charge, Close job)
  start with the first tax, as before.

### 7.35 Booking by a technician, one customer per phone, payment by phone and in parts (owner's task of December 29)

#### 7.35.1 Can book jobs

- **Can book jobs** (Technicians → technician next to "Can edit jobs", and Team → technician): off for every technician,
  existing and new; the Owner and an Admin change it. A right of its own (`ServiceJobPolicy::book`), checked by the server
  on every step: Quick booking, reading a text or photo, looking up a phone, the form, saving. It gives no `update`, no
  dispatch and no Jobs list. With it off the buttons are hidden and the server refuses.
- With it on the technician has Quick booking and Book customer in "+", and a tap on an empty place of their calendar opens
  Book customer at that time. No Assistant.
- A technician's booking is always theirs: no choice of a technician, another one sent in the request is refused; without a
  time or a date it stays theirs and is in My Jobs. After saving they land in My Jobs on the day of the booking.
- The customer gets the usual confirmation; Save as draft sends nothing. The Owner gets one push and notification, "Anton
  booked job #1120 (Shez): Tue, Dec 29, 10–12", which opens the job. History says who created the job.

#### 7.35.2 A customer who is in the base already

- As soon as the number is complete it is compared with every phone of the customers and of the tenants, in any format
  (`PhoneMatches`). "Already a customer" under the number: name, addresses, number of jobs, the last job. **Use this
  customer** keeps everything typed, shows all the addresses and "+ Add another address" (a new address joins the same
  customer; the old ones stay). **Different person, same phone** makes a customer of their own. Several customers on a number:
  all of them, a button each. A tenant's number: "Tenant at {address}", booked there with the same landlord.
- Saved without a choice, the booking asks in a window with the same buttons and is saved at once after the answer. The
  server never makes a second customer on a known number without that answer. Everywhere a person books or adds a customer:
  Book customer, Quick booking, New job, Add customer, "New invoice — new customer". New charge asks after the payment.
- Nobody is asked in self-booking, the booking API, SMS and the Assistant: the same number with another name is saved and
  marked **Possible duplicate** for the Owner and Admin, until "Not a duplicate".
- A technician finds a customer by the full number only. A customer that Quick booking finds by name and address is not
  shown to a technician; the job is marked "Possible duplicate". No customer list, companies or search by name.

#### 7.35.3 Previous jobs

- A folded block in the booking form after the customer is chosen, and on the job: day, address, appliance, brand, problem,
  what was done; the jobs at the chosen address first. For a technician it is to read only and without money: the server
  leaves out totals, invoices, payments, expenses, shares and amounts typed in the texts. "Possible warranty" (90 days) stays.

#### 7.35.4 Tap on this phone

- In the Android app every card payment (Take payment, Close job, New charge) offers **Tap on this phone** (Tap to Pay of the
  Square Mobile Payments SDK, reader model `TAP_TO_PAY`) and **Card reader**, for the Owner, Admin and Technician. Without a
  paired reader the phone is the main button. With one: "Card reader will be disconnected from this phone", then it is
  forgotten, also when its battery is flat; Pair reader brings it back.
- Before the payment: Android version, NFC (a button opens its settings), internet, the phone itself. When it cannot be used
  the reason is in plain words, with the other ways. Settings → Payments: "Tap on this phone: Ready / Not available", the
  reason and Check again.
- `/android` is open to the Owner, Admin and Technician (More → Android app): steps, and checks of the app, NFC and the
  phone. In a browser on Android the payment screens show "Install the app to take cards".

#### 7.35.5 Payment in parts

- Total, Paid and Left to pay on every payment screen. **Split payment**: Half, 200, 250 (in the company's currency) or any
  amount up to what is left. After a part: "$200.00 paid · $300.00 left", **Next payment** and Finish later. Any number of
  parts, each its own way: phone, reader, Cash, E-transfer, payment link. The link is always for what is left now; an older
  one is withdrawn. Every part is recorded at once and stays whatever happens to the next.
- A declined card: "Card declined. The tap limit is often $250" with Split payment, Another card, Card reader, Send payment
  link, E-transfer and Cash.
- When the answer of a card payment is lost, "Checking payment" asks Square for it (now and at the next opening) and records
  what it finds; until then nothing else is taken on that invoice by card or otherwise. Each tap carries one key, so a double
  tap is one charge.
- The job and the invoice list the payments: date and time, amount, way, last four digits, who took it; Paid and Left to pay
  under them. Until the balance is 0 the invoice is Partially paid, the job is not closed as paid and waits among the unpaid;
  "Lock until paid" stays. At 0: Paid, the job closes, Receipt & review. One receipt after the last part with all the
  payments; a receipt for a part only by its button.
- Refund: choose the payment; never more than it. Taxes, statistics and shares count the invoice once, as before; a cash
  part is with the person who took it.

## 8. Google review requests

- A company can have **several Google profiles (locations)**, named by the company itself (e.g. Surrey, Burnaby).
  Each location: name, direct review link, optional brand. Each brand may pick a **default location** (preselected).
- The **only** ways to send a request: after every invoice send (email or SMS), and after an invoice is paid in full,
  the app asks **"Send Google Review
  request?"** with **Yes** and **No**, nothing preselected. No closes it. Yes shows a **Location** dropdown, a
  **Phone** field (the customer's phone, editable) and **Send**, which sends the chosen location's review link as a
  **separate SMS** (Automatic mode) or opens it on the technician's phone (*From technician's phone* mode). In *Off*
  mode it cannot be sent. Nothing is sent automatically, and there are no review buttons or prompts anywhere else.
- Each company writes its own request text (template with `{customer_first_name}`, `{brand}`, `{review_link}`, …).
- Track the job's latest request: sent (when, channel, location) / not sent (why, e.g. opted out).
- The email is a personal note from the owner that lands in the inbox, not in Promotions (§7.30).
- **Forbidden by Google's and the FTC's rules, and not supported by the app:** no discounts, gifts or any reward for a
  review; no review gating — never ask "were you happy?" first and send only happy customers to Google. The same
  request goes to every customer.

## 9. Non-functional requirements

- Mobile-first UI; technician screens usable with one hand. Visible Menu; booking (Quick booking · Book customer) starts from the round "+" on every screen, including Calendar (on the day it shows). Login opens the working company for Owners/Admins and My jobs for technicians. Platform administration/support are separate; persistent sign-in is enabled by default.
- Quick office booking: phone, first and last name, the address (right after the name) and the arrival window create the customer, job and visit atomically; an existing customer can be found by name/phone. No field is required (§7.26): a job without an address keeps an empty one and shows "No address"; a customer's first address is the primary one. Other details can be supplied later. Empty calendar days offer booking. New invoice is available from the invoice list and leads to an existing job or short customer entry, then prices. Full job creation saves with any fields empty, too.
- English UI in v1; all text strings kept in translation files for future languages.
- Localization per company as in §1.1 (currency, taxes, time zone, regional format, address format, E.164 phones).
- Security: hashed passwords, optional 2FA for every user, role-based access, rate limiting, audit log of sensitive actions.
- Privacy: customer data belongs to the company; company can export all its data (CSV); deletion on request.
- Daily database backups, off-server.
- Performance: main screens load in under 2 seconds on 4G.
- Every tenant-owned query is tenant-scoped; automated tests prove isolation.

## 10. Delivery stages

### First-run account setup

Public registration with name, email and password and clear account/company setup. Signed email confirmation is required only after the operator has tested real delivery and enabled `AUTH_EMAIL_DELIVERY_ENABLED=true` with `AUTH_EMAIL_VERIFICATION_REQUIRED=true`. Delivery defaults off: new users create their own company as Owner with a first brand, and existing company users work without a confirmation wall. Their email addresses remain unverified. Setup omits the confirmation step while delivery is off; password recovery and resend explain that mail is unavailable rather than promising a letter. New staff and administrator-created Owners receive a confirmed password entered by the authorized company administrator while mail is off; existing account passwords are never changed by adding a membership. When delivery is enabled, unverified accounts must confirm and receive their first signed link at the confirmation screen. Readiness is an explicit server setting, never a request parameter or an automatic bypass on a delivery outage. Existing memberships keep their company access; suspended accounts cannot bypass restrictions through setup. Two-factor enrollment is optional for all roles, including the platform super-admin. Email confirmation is separate from optional authenticator-based 2FA; email login codes are a future task.

### Stage 0 — Foundation

Project skeleton, auth, companies (tenants), brands, users & roles, super-admin panel, tenant isolation tests, deployment pipeline to VPS.

### Stage 1 — MVP (owner can run the business on it)

Customers, properties, appliances, jobs & statuses, calendar & dispatch, technician PWA view, photos, signatures, estimates, invoices, Square payments, Telnyx SMS (automated messages + inbox), review request after invoice send, price book, basic reports.

### Stage 2

Parts orders, manufacturer warranty claims, online booking page, click-to-call, Collector and Subcontractor roles, payment reminders, AR aging.

### Stage 3

Strata features & inspection PDFs, service plans & recurring jobs, QuickBooks, advanced reports, extended onboarding flow for new companies.

Tenant subscription billing (§11) is a separate task scheduled before the Phase B launch.

### Later (not in scope now)

Other AI features (call answering, plate OCR, estimate drafting), native mobile apps, payroll.

### Out of scope

Construction and renovation project management: multi-phase projects, change orders, progress billing, managing
subcontractors on projects (see §1.2).

## 11. Platform subscription billing

How companies (tenants) pay **us** for the app. Not to be confused with §7.6, where companies take payments from **their customers**: the two modules share no code, settings or credentials.

### 11.1 Provider

- **Stripe Billing** is used for company subscriptions to the app.
- It is a separate module from the invoice payment providers of §7.6 (Square etc.).
- Stripe keys, webhook secret and account come from env config only (`.env`), nothing hardcoded. No Stripe price/product IDs in code either; they are created or looked up from our plan data.

### 11.2 Plans and prices (USD per month)

All subscription prices are in **USD** and are **set in config** (`config/subscriptions.php`, amounts from env, created
when this module is built), not in code. The owner sets the amounts later; the founding price of Pro is configurable
too (it may equal the regular price).

| Plan | Users          | Regular price | Founding member price           |
| ---- | -------------- | ------------- | ------------------------------- |
| Solo | 1 user exactly | (config)      | (config)                        |
| Team | up to 5        | (config)      | (config)                        |
| Pro  | up to 15       | (config)      | (config; may equal the regular) |

- Solo is for exactly one user (the Owner). Adding a second user requires Team.

- **Founding members:** the first 20–30 companies (the exact cut-off is a platform setting). Their price is **locked for life**: later price changes never apply to them while their subscription stays active.
- Prices are stored per company subscription in our database, so a price change for new customers never changes existing subscriptions by accident.

### 11.3 Trial and signup

- Trial: **3 months** for founding members, **2 months** otherwise.
- A card is required at signup (collected by Stripe Checkout / Elements; the card never touches our servers).
- The subscription starts billing automatically at trial end.

### 11.4 Self-service

- Companies update their card, see invoices/receipts and billing history via the **Stripe Customer Portal**, opened from the Owner's billing page.
- We show no bank details and issue no manual subscription invoices.
- Only the Owner sees and manages the company subscription (Admins do not).

### 11.5 Source of truth

- **Our database is the source of truth** for: plan, price (amount and currency), founding member status, trial end date and billing anchor date (the day of month the subscription renews), subscription status.
- Stripe stores the billing objects; our database keeps only references: `stripe_customer_id` and `stripe_subscription_id`. **No card data** (not even last 4 digits) is stored in our database.
- Stripe webhooks update `subscription_status` (active, past_due, cancelled …) in our database; they never change plan, price, founding status or dates. Changes to those are made in our app and pushed to Stripe.
- The super-admin panel shows plan, price, founding status, trial end, anchor date and status per company.

### 11.6 Moving to a new Stripe account

The legal entity that owns the app will change later, so the billing setup must survive a move to a **new Stripe account**:

- Stripe can copy customers and their cards from the old account to the new one. **Customer IDs stay the same; payment method IDs change.** Subscriptions are **not** copied.
- An artisan command recreates every active (and trialing) subscription on the new Stripe account from our database, keeping each company's price, founding status, trial end and billing anchor date, so no customer is charged early, twice or at a different price. It must:
    - read the Stripe keys of the new account from env config;
    - be idempotent (safe to re-run; skips companies already migrated) and support a dry run;
    - attach each customer's copied default payment method on the new account;
    - store the new subscription ID in our database and report every company it could not migrate;
    - leave cancelling the old subscriptions as a separate, explicit step after checking the new ones.
- The full procedure (request the data copy from Stripe, switch env keys and webhook, dry run, run, verify, cancel old subscriptions, rollback) is documented in `docs/BILLING-MIGRATION.md`.

## 12. Open questions

- Product name and domain.
- Object storage provider.
- Transactional email provider.
