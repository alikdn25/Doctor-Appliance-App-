# December 29 — Owner's task: booking by a technician, one customer per phone, payment by phone and in parts (done)

1. **Can book jobs** (SPEC §7.35.1): `company_user.can_book_jobs`, `ServiceJobPolicy::book` / `finishBooking`,
   `TechnicianBooking` (own jobs only, one notice to the Owner), `components/team/book-jobs-switch.tsx`.
2. **One customer per phone** (§7.35.2): `PhoneMatches`, `PossibleDuplicate`, `components/customers/phone-match.tsx`; asked
   after the payment in New charge (`PaidCustomer`).
3. **Previous jobs** (§7.35.3): `PreviousJobs`, `components/jobs/previous-jobs.tsx`; no money for a technician.
4. **Tap on this phone** (§7.35.4): `SquareReaderPlugin.kt` (`phoneReadiness`, `forgetReaders`, `openNfcSettings`),
   `lib/card-reader.ts`, `components/payments/phone-tap.tsx`, `pages/android`.
5. **Payment in parts** (§7.35.5): `PaymentState`, `ChargeCheckout` (request key, amount of the part), `ChargeRecovery`
   ("Checking payment"), `RetirePaymentLinks`, one `components/payments/take-payment.tsx` for every screen, refund by payment.

- Tests: `tests/Feature/December29/*`, `tests/js/card-reader.test.ts`, `tests/browser/zzzz-december-29.spec.ts` (360 and
  412 px). The old tests that refused a technician a booking now check the right.
- Screenshots: `docs/screenshots/december-29/*-{360,412}.png`.
- Migrations, adding only: `2026_12_29_000100`, `2026_12_29_000200`. No customer is changed or merged.
- Not checked here: a real tap on a real phone. Needs the new APK, whose signing certificate is registered in the Square
  Developer Dashboard.
- Next: deploy with `php artisan migrate`, the new APK on the server, a real payment of $1 in two parts of 50 cents.

# December 23 — Owner's task: phone format and international numbers (done)

1. **One format** (`App\Support\PhoneNumber`, `lib/phone.ts`): `+1 (604) 555-0142` for the USA and Canada,
   `+44 20 7946 0958` for other countries; stored in E.164. `tests/fixtures/phone-numbers.json` is read by the PHP and the
   JS tests, so the two rules stay the same (`libphonenumber-js/max`, the server's number ranges).
2. **Phone field** (`components/ui/phone-input.tsx`, `typePhone`): formats with the tenth digit or on leaving the field;
   deleting and editing keep the caret. Now also in Edit job, New job, self-booking, Morning SMS, SMS Inbox → New message,
   Prices and answers, Team and Profile.
3. **Numbers that cannot be read** are saved as typed, without an error: customer, tenant, payer, job edit, customer card,
   invoice, self-booking, bot, imports. Found and compared by `PhoneNumber::key` (`customer_phones.number_normalized`).
4. **AI** (`App\Support\Ai\SpokenPhone`): Quick booking, Paste from message, Edit by voice, the payer and the assistant's
   invoice never drop a phone, keep the country code and mark an unreadable one "Check".
5. **SMS**: a booking and its email do not depend on the text; an unreadable number is never texted and the job shows
   "SMS not sent: check the phone number".
6. **No second customer** (`CustomerFinder::same`): the same phone in any format with the same or no name.

- Tests: `Customers/PhoneNumbersTest`, `tests/js/phone.test.ts`, `tests/browser/zzzz-phone-field.spec.ts` (360 px); old
  tests moved to the new format.
- No migration. Still checked with an error: the owner's Morning SMS number, outside technicians and SMS Inbox → New
  message (they only make sense with a number that can be texted).
- Next: deploy.

# December 28 — Owner's task: settlement in two amounts, who bought the part, the invoice before payment, corrections, filters, warranty and tax on parts (done)

1. **Settlement** (SPEC §7.33): two amounts job by job (`TechnicianLedger::settlement`), the jobs behind them, "Cash handed
   over" from the job it belongs to (`cash_movement_parts`, `CashParts`), "Deduct cash owed from the transfer" off by default.
2. **Who paid** (§7.34.1): `paid_by_user_id` on expenses, invoice lines and job costs; `PartBuyers`, `JobPurchases`,
   `JobSettlement`; "Same part entered twice?".
3. **Invoice before payment** (§7.34.2): `DocumentPrint::locked`, the same in the email; no part numbers, report, photos or PDF.
4. **Corrections** (§7.34.3): `ServiceJobPolicy::correct` and "Can edit jobs"; `JobHistory` (what each role may read);
   `JobCorrections` and `jobs:correction-alerts` (every minute). `technicians_can_delete_jobs` is no longer used (the column stays).
5. **Filters** (§7.34.4): `JobFilters` and `components/jobs/job-filters.tsx` on My Jobs, Jobs and the calendar.
6. **Warranty and tax on parts** (§7.34.5): `components/billing/warranty-length.tsx`, `ChargeLines::kindIds`.

- Tests: `tests/Feature/December28/*`, `tests/js/close-match.test.ts`, `tests/browser/zzzz-december-26.spec.ts` (settlement)
  and `zzzz-december-28.spec.ts` (360 and 412 px).
- Screenshots: `docs/screenshots/december-28/*-{360,412}.png`.
- Migrations, adding only: `2026_12_28_000100` … `000400`. The last one sets the owner's companies: labour 12 months, parts
  3 months, no price threshold, a sentence in the warranty terms, PST on parts by default.
- A calendar opened by a technician has no job search field, so it has no Filters there.
- Next: deploy with `php artisan migrate`; the scheduler must run every minute (notices of corrections).

# December 26 — Owner's task: cash with the technician and the settlement (done)

1. **One ledger** (`cash_movements`, `CashLedger`): `collected` now goes to who has the cash; `follow` moves it with a
   corrected payment; `offset` is the cash settled by a payout. `CashOnHand` counts what is left of each payment.
   `CashHolders` is "Who has the cash" (the list, the default, "Cash: $315 · Anton").
2. **Two fields with Cash** (`components/billing/cash-fields.tsx`) in Close job, Take payment, Mark as paid, Close by voice
   and the payment's pencil; the row and its window on the job (`components/jobs/job-cash.tsx`, `PaymentPolicy::editCash`).
3. **One result** (`TechnicianLedger::settlement`): `components/cabinet/settlement-card.tsx` on Overview, Payouts and My
   cabinet; `today-card.tsx` on Today; a line on every card of Technicians.
4. **Cash handed over** (`CashHandedOverController`, Owner only, undo) and **Paid out** with "Deduct cash in hand"
   (`TechnicianPayouts::payOut`): the payout and the settled cash in one transaction, `request_key` for both.
5. **Fixed on the way**: Close by voice did not record who took the cash; a cash payment edited twice was counted twice; a
   correction gave the cash back to the person who recorded the payment.

- Tests: `tests/Feature/December26/CashSettlementTest.php`; `tests/browser/zzzz-december-26.spec.ts` (360 and 412 px,
  `BrowserSettlementSeeder`).
- Screenshots: `docs/screenshots/december-26/*-{360,412}.png`.
- Migration: `2026_12_26_000100_add_cash_settlement` (adds two columns to `cash_movements`; existing entries stay and
  count).
- Not backfilled: cash payments saved by Close by voice before have no person; the Owner picks one on the job.
- Next: deploy with `php artisan migrate`; the Owner notes "Cash handed over" for the cash already received.

# December 24 — Owner's task: technician's cabinet and payouts (done)

1. **Share, %** (`company_user.payout_share_percent`): fills in on closing (`ServiceJob::updated` →
   `TechnicianPayouts::syncClosed`), "Apply to all unpaid jobs", another share for one job, a warning over 100%.
2. **One calculation** (`App\Support\Payouts\TechnicianLedger`) for the technician's and the Owner's screens, payouts and
   statistics (`TechnicianStats`); `NeedToClose` says what a job misses.
3. **Review received** (`ReviewBonuses`, `technician_review_bonuses`): job page and the technician's Jobs, push
   `review_received`.
4. **My cabinet** (`pages/cabinet/mine.tsx`, `need-to-close.tsx`) replaces My earnings (`/my-earnings` redirects); the
   "Ready to be paid" card on Today. `TechnicianCabinet::view()` is all the technician's device gets.
5. **Technicians** (`pages/cabinet/technicians.tsx`, `technician.tsx`): Overview, Jobs, Payouts. Payouts mark the share,
   the bonus and each expense, so what is added later goes to the next payout; `request_key` stops a second payout.

- Tests: `tests/Feature/December24/TechnicianCabinetTest.php`, `Team/PayoutsTest`, isolation and role tests;
  `tests/browser/zzzz-december-24.spec.ts` (360 and 412 px, `BrowserCabinetSeeder`).
- Screenshots: `docs/screenshots/december-24/*-{360,412}.png`.
- Migration: `2026_12_24_000100_add_technician_cabinet` (only adds columns and a table; marks the expenses of jobs paid
  out before).
- Next: deploy with `php artisan migrate`; the Owner sets Share, % for each technician.

# December 23 — Owner's task: who pays and two addresses, week grid, one schedule per person, jobs together, phones and WhatsApp (done)

1. **Readable**: every `dark:` class and the dark block of `app.css` are gone. Primary, Call and "No address" colours, the
   danger gradient and the muted text are a little darker: at least 4.5:1 on the main screens.
2. **Week** (`components/calendar/week-grid.tsx`): the default view, seven days × hours on phones too; the old phone list
   is removed. On a phone "to schedule" and the search sit under the grid.
3. **One schedule per person** (`person-chips.tsx`, `CalendarController::lanes`): All / Me / names in Day, Week and Map;
   kept in `localStorage` (`calendar.person`). Technicians have a Calendar of their own jobs (`viewCalendar`).
4. **Together**: `AssignJob` takes several people (`join`, `transfer` changes one), `CrewNotifier` sends the pushes,
   `technician-picker.tsx` / `technician-cards.tsx` tick several, Hand to technician has Hand over / Go together.
   `works_alone` turns off with a second active person (`Membership`), also for existing companies (migration).
5. **Who pays** (`JobPayer`, `JobPayerController`, `payer-fields.tsx`, `payer-sheet.tsx`): role, Job site address, Bill to
   and Billing address in Book customer, Quick booking, New job and Edit job; used by documents, receipts, reports,
   review requests and the booking confirmation. `SpokenPayer` reads it from voice, text and photos.
6. **Phones and WhatsApp** (`contact-lines.tsx`, `lib/phone.ts whatsAppNumber`, `AppShellPlugin.openWhatsApp`). The
   WhatsApp button inside the Android app needs the new APK.

- Tests: `tests/Feature/December23/*` (payer scenarios, together, spoken payer), `tests/js/whatsapp-number.test.ts`,
  `tests/browser/zzzz-december-23.spec.ts` (360 and 412 px on a dark phone, contrast); calendar, picker and booking tests
  updated.
- Screenshots: `docs/screenshots/december-23/*-{360,412}.png`.
- Migration: `2026_12_23_000100_add_job_payer_and_fix_works_alone`.
- Next: deploy with `php artisan migrate` and the new APK.

# December 18 — Owner's task: Invoice from "+", Bill to a company, several appliances in one booking (done)

1. **"+" → Invoice** (`create-fab.tsx`): its own item with a document icon; order Trip, Expense, Charge reader, Task,
   Invoice, Quick booking / Book customer, Assistant. Shown to everyone who invoices (`can.createInvoices` =
   `InvoiceController::canStart`: office, sales, technicians on their own jobs). `invoices/create` (`invoices/start.tsx`):
   search on top (every job, as My Jobs), below the open jobs (not invoiced / awaiting payment / paid / cancelled),
   today's visits first with a "Today 2:00 p.m." badge; a tap opens a new invoice of that job. At the bottom
   "New invoice — new customer" (`invoices/new`): an invoice with an empty customer and address; Save creates the
   customer, the address, a completed job and the invoice (`NewCustomerInvoiceJob`, `POST invoices`).
2. **Bill to** (`components/billing/bill-to-block.tsx`, `BillTo`): above the lines of an invoice and an estimate; the job's
   customer by default; "Change" → saved companies with search, "Customer of the job", "New company". A company is a
   Property manager customer (Company name, Manager, Email, Phone, Billing address), picked again on any invoice; every
   field can be changed. The document's `customer_id` is the company, so debt, Awaiting payment, payment reminders,
   receipts and review requests go to it. "Always bill {company} for this customer" (`customers.bill_to_customer_id`)
   makes the next invoices and estimates of that customer start on the company. Send: the company's (manager's) email
   first and ticked, the job customer's second and unticked (`SendTargets::forDocument`). PDF and public page: "Bill to"
   with "Attn: {manager}", billing address, phone, email; beside it "Service address" (job address with unit, tenant);
   billed to the customer itself, Service address only when it differs from the customer's billing address.
3. **Several appliances** (`components/jobs/appliance-cards.tsx`, `JobAppliances`): Book customer, Quick booking, New job
   and Edit job pick several tiles (a second tap removes); a card per appliance in the order picked: name (Other), Brand,
   Model number, Problem (mic RU | EN), "+ Another {appliance}". New tile Garburator before Other. Each appliance is its
   own `appliances` row linked through `job_appliance` with new `problem` and `position`; the job description becomes
   "Dishwasher: loose. Dryer: check." (search, SMS, older screens). Quick booking / SMS / photo / assistant booking
   (`QuickBookingParser`) and Edit by voice (`BookingEditor`) return `appliances: [{type, brand, model, serial_number,
problem}]`, "Check" when no problem is named; notes only parking, access, pets, when to call. Job page Problem card:
   a row per appliance ("Dishwasher — loose"), a tap edits that appliance (problem and name in the appliance dialog).
   My Jobs / Today cards: every appliance comma-separated, "+N" past two, the first one's problem; calendar: the first
   problem too. Booking confirmation SMS/email, report and invoice PDF: all appliances. Statistics: the first
   appliance. Old one-appliance jobs show as before.

- Tests: `tests/Feature/December18/MultiApplianceBookingTest.php` (three appliances by hand, two of a kind, Other
  name, job page rows and per-appliance edit, edit job, another company's appliance not linked, Quick booking
  "Dishwasher loose, also check dryer and garburator" → three entries with own problems and empty notes, Edit by voice
  keeps the existing appliance, cards), `BillToAndInvoiceStartTest.php` (PDF with Bill to, Attn and Service address,
  send order, own customer without Service address, Always bill, another tenant's company ignored, "+" → Invoice
  picker and search, new-customer invoice, technician). Updated `QuickEntryTest`, `JobPageFeedbackTest`.
- Screenshots: `docs/screenshots/december-18/*-{360,412}.png` ("+" menu, invoice picker, Bill to, appliance cards).
- Migration: `2026_12_18_000100_add_bill_to_and_appliance_problems` (`job_appliance.problem`, `job_appliance.position`,
  `appliances.name`, `customers.bill_to_customer_id`).
- Next: deploy with `php artisan migrate`.

# December 16 — Owner's task: always the light theme, the whole day label between the arrows (done)

1. **Always light** (`hooks/use-appearance.tsx`, `app.blade.php`): the app is light whatever the phone or browser uses;
   `prefers-color-scheme` is not read, `.dark` is never put on `<html>`, an old `system` / `dark` in localStorage or the
   cookie becomes `light` before the page is drawn (no dark flash); `<meta name="color-scheme" content="light">` (also
   on the offline pages, their dark styles removed). Settings → Appearance removed (page, route `appearance.edit`,
   `AppearanceToggleTab`, `HandleAppearance` middleware, `settings.appearance` texts). Android: `AppTheme.NoActionBar`
   on `Theme.AppCompat.Light`, `forceDarkAllowed=false`, white status and navigation bars with dark icons;
   `MainActivity.keepLight()` turns off WebView algorithmic darkening / force dark (`androidx.webkit`). Needs a new APK.
2. **Day label whole** (`ui/day-nav.tsx`, `jobs/mine.tsx`): the day between the arrows is never cut (no `truncate`).
   My Jobs: `compact` arrows 48×48 with a 32 px icon; "Day | Completed" side padding 6 px below 400 px width; on another
   day "Today" sits on the next row at the right, under the › arrow (next to All | Jobs | To Do), so the top row fits a
   360 px phone. Map and calendar keep 64×64 arrows and "Today" in the row.
3. **Switches** (`ui/segmented-control.tsx`): chosen option text `#1f2a3d`, others `#3d4b60`, theme-independent (My
   Jobs, calendar, More → Field / Office, settings hub, parts, payouts, refund, tasks and the others).

- Tests: `Settings/AlwaysLightThemeTest` (PHPUnit), `tests/browser/zz-light-theme-day-label.spec.ts` (phone in dark
  mode at 360 and 412 px: no `.dark`, saved `dark` replaced, label whole, 48×48 arrows, switch colours, no Appearance
  in Settings; widths measured with the phone font Roboto / Liberation Sans, not the wider CI default), `mvp.spec.ts` dark test now checks the screens stay light, `zz-day-arrows-sheets` expects 48×48.
- Screenshots: `docs/screenshots/my-jobs-{360,412}-phone-dark-{today,next-day}.png`.
- No migration.
- Next: deploy; build and install the new Android APK.

# December 16 — Owner's task: Problem in plain view, texts by choice on "Hand to technician" (done)

1. **Problem on the job page** (`pages/jobs/show.tsx` `ProblemCard`): right under the customer-and-address block,
   above Parts, Instructions and the tabs; amber `da-card` (`bg-amber-50`, `border-amber-300`, `AlertTriangle`), text
   `text-lg font-semibold`, line breaks kept. A tap opens the edit sheet with the cursor in `edit-problem`
   (`JobEditSheet` `focusProblem`). Empty → same card, paler, "+ Add problem". Removed from the Job tab. Job card
   (Today / My Jobs): the problem on "Appliance · problem" is bold and darker.
2. **Hand to technician — texts by choice** (`handoff-sheet.tsx`, `JobHandoffController`): switches "Text the
   technician" (on) and "Text the customer" (off) under the preview; off → pale preview, not sent. `store` takes
   `text_technician` (default true) and `text_customer` (default false); the job is always handed (handed_to,
   handed_at, app technician assigned, audit entry). No phone → handoff goes through, switch off and disabled,
   "No phone" (`handoff.no_phone` error removed from `plan()`). No visit time → customer switch disabled. Button
   "Confirm" / "Confirm and send"; toast "Handed to {name}." + "Texts sent." only when something was sent.
   `lang/en/handoff.php` updated; `lang/en_GB` needs no change (no Commonwealth spellings in these texts).

- Tests: `Billing/DebtorsAnswersHandoffTest` (Pest): no texts, technician only (default), customer only, both,
  technician without a phone, Problem at the top of the job page.
- No migration.
- Next: deploy.

# December 8 — Owner's task: PR #114 merged, search over every date, "Part needed" at booking, review email in the inbox (done)

0. **PR #114** (tenant, unit-dash addresses, exact time) merged into `main`.
1. **Search over every date** (`JobController::searchJobs`, `jobs/mine.tsx`, `job-search-results.tsx`): with text in
   the field My Jobs shows every matching job of the company on any date (past, future, no date, closed, trash) and the
   matching to-dos (`TaskController::search`); the day, tabs and filters do not narrow it; cleared → back to the day.
   Order: open (nearest date first, no date last), closed (newest first), trash. "N jobs found — all dates" over the
   results on My Jobs, Jobs and the calendar; card shows the visit date or "No date". Assistant tool `find_jobs`
   (tools version 4). Map and the customer card have no job search field (unchanged).
2. **"Part needed" at booking** (`Support/Parts/PartNeeded`, `JobParts::booked`): `need_parts` in the job form
   (Quick booking / Book customer / New job; assistant, photo and SMS bookings open the same form), set by "+ Add
   part" or by the AI / phrase reader ("need a part", "нужна запчасть"…); the chip "Need to order parts" can be taken
   off. Edit by voice returns `need_parts` + the part named; the edit sheet saves it (`JobDetailsController`). The job
   keeps its visit, day and time.
3. **Review request email** (`Mail/ReviewRequestMail`, `Support/Mail/MailThread`): personal note — From
   "{owner}, {brand}", Reply-To the same address, subject "{first_name}, quick favor", text/plain + plain HTML, one link
   (the Google review link itself; no tracked link in the email), no bulk headers; a reply ("Re: …", In-Reply-To /
   References) to the receipt emailed to the same address (receipts now carry their own Message-ID, kept in the receipt
   history). The one reminder uses the same email. Signature "Alex, Doctor Appliance" (no dash).

- Tests: `Jobs/December8Test` (Pest), `Feedback/MyJobsSearchTest` updated, `zz-search-all-dates.spec.ts` (browser).
- No migration.
- Next: deploy; owner checks the review email lands in Primary; SPF / DKIM / DMARC of the sending domain checked by
  Grok.

# December 7 — Owner's task: tenant on the booking, unit-dash addresses, exact time in Quick booking (done)

1. **Tenant** (`components/jobs/tenant-fields.tsx`): "+ Add tenant" under the job address in Quick booking / Book
   customer, New job, job editing and the edit sheet; Name, Phone, Email (new `properties.site_contact_email`), Access
   note. Kept on the landlord's property and filled in on the next booking there. Cards (Today, My Jobs, job page):
   "Tenant: name · phone"; Call rings the tenant, "Call landlord" the customer. `Messenger::sendToSite` sends On my way
   and reminders to the tenant; the booking confirmation also texts the tenant (no cancellation policy); documents go
   only to the landlord. Search by tenant name / phone / last 4. Incoming SMS from a tenant joins the job, labelled
   "Tenant of X" (new `messages.to_tenant`). AI (Quick booking, Paste from message, assistant, photo, SMS) has
   tenant fields and the landlord/tenant rule.
2. **Unit addresses** (`Support/Locale/UnitAddress`): "67-9715 161 St" and the other formats split into unit + street
   on save and before/after the AI; the AI answer is corrected in code; shown "67-9715 161 St, Surrey" in US/CA
   (`config/countries.php` `unit => dash`). Saved addresses are not rewritten.
3. **Exact time** (`Support/Jobs/SpokenTime`): the named time is kept (end +2 h); no time → "No time". Removed the
   substitution of the first window in `quick-book.tsx` and the dropping of a start without an end in the parser.
   Same in Edit by voice, SMS actions and assistant reschedule.

- Tests: `Jobs/TenantAddressTimeTest` (Pest), `zy-booking-customer.spec.ts` updated.
- Migration: `2026_12_07_000100_add_tenant_email_and_tenant_messages` (two nullable / default columns).
- Next: deploy + migrate; owner checks a tenant booking with real SMS.

# December 5 — Owner's task: search, parts in lists, send to several emails and by SMS, Completed order, line window (done)

1. **Parts in lists**: checked and covered by tests — Need to order / Waiting for parts jobs stay in Jobs (open), in the
   day feed (timed and "No time") and in the "Not completed jobs" counters; the status is a label only.
2. **Search**: every status, deleted too, by name, last name, part of a word, last 4 digits. The phone is compared on
   its 10 digits (`PhoneNumber::searchDigits` drops a leading "1" of an 11-digit number), so "+16045551234",
   "16045551234", "(604) 555-1234" and old numbers stored as "6045551234" match each other.
3. **Customer suggestions**: Book customer looks up by name as it is typed (no magnifier needed; a typed phone wins),
   the matches show name, phone and address; New job (new customer) shows matches by phone or name, a tap picks the
   customer.
4. **Send receipt** (done on December 4) now uses the new send window (5, 6).
5. / 6. **Send window** (`components/billing/send-targets.tsx`, `Support/Messaging/SendTargets`): invoice, estimate,
   report, receipt and review request — the customer's emails as ticks (primary ticked), "Add email", channels Email
   and SMS (both on by default when there is an email / a phone; SMS only in Automatic mode). Each email typed is saved
   on the customer. SMS from the company number with the link to the online page; invoice and receipt SMS end with a
   review line (`{review_link}`); the review request SMS uses the new "Review request" template with the tracked link,
   and its reminder goes by SMS when the request did. New editable templates: Receipt, Service report link, Review
   request (Messaging settings). The receipt history shows "Receipt sent to SMS +1…" for an SMS.
6. **Line window**: − / + at Qty and taps outside the fields keep the focus (pointerdown / mousedown preventDefault),
   so the phone keyboard stays up until Done, ✕ or the keyboard's own key.
7. **My Jobs / map**: one row "[Day | Completed] ‹ Today ›" with no calendar icon; the calendar keeps its date icon.
8. **Completed** (My Jobs tab, and Jobs filtered by a closed status) ordered by `closed_at`, last closed first.

- Already done earlier and left as is: 7 (keyboard band), 10 (chip counts), 12 (one mic), 13 (Add part), 14 (window
  length), 15 (locked email), 16 (sheets), 17 (technician form), 18 (report on Invoice for), 19 (Service call), 20
  (Not saved). Still without a Service call chip: Take payment of an existing invoice (it has no lines).
- Tests: `Billing/SendTargetsTest`, `Jobs/PartsSearchCompletedTest` (Pest); `zz-day-arrows-sheets.spec.ts` (My Jobs row,
  Part window Qty keeps focus). No migrations.
- Next: deploy; owner checks SMS sending of an invoice and a receipt on a real phone.

# December 4 — Owner's task: fields above the keyboard, Send receipt at any time (done)

1. **Fields and the phone keyboard** (`hooks/use-keyboard-field.ts`, one shared hook): the visible band is measured
   with `window.visualViewport` (resize + scroll), from the bottom of the header (or the top of the window / sheet the
   field is in) to the top of the keyboard, less a bar docked on it (chat composer, pinned action bar).
    - **Quick booking**: while typing the text field takes exactly that band (`useKeyboardFill`); the hint above it
      hides, the text starts under the header, and the row "paperclip / RU | EN / mic / Parse" sits right on top of the
      keyboard. Long text scrolls inside the field; the page does not.
    - **Every multi-line field** (the shared `Textarea`: Quick booking, assistant, SMS chat, notes, report, Close by
      voice, Edit by voice, task panel, booking form, New job, invoice and estimate): after each typed character, paste
      and dictation the line with the cursor is scrolled into view, inside the field first, then the page or sheet.
    - **One-line fields**: on focus (once the keyboard has opened) the field is scrolled into the band
      (`useViewportKeyboard`, mounted once in the layout).
2. **Send receipt at any time** (`Support/Payments/ReceiptSender`): a "Receipt" button in the header of every job,
   invoice (paid in full or in part) and Paid screen (also for New charge / Charge reader) with at least one payment,
   in any status; none without payments. The window fills in the customer's email (the last one a receipt went to,
   else the primary one); a new one typed there is kept on the customer. Send as many times as needed. The receipt
   lists each payment and refund and shows Total paid. Each send is in the history: "Receipt sent to {email} · {date
   time}" on the job (History tab) and the invoice; the window shows who it already went to and when. Owner, Admin
   and the technician on their own jobs (`InvoicePolicy::sendReceipt`); never Sales. New route `jobs.receipt` (all of
   the job's paid invoices); `invoices.receipt` now open for any invoice with a payment.

- No migrations. Tests: `Billing/SendReceiptAnytimeTest` (Pest), `tests/browser/zz-keyboard-field.spec.ts`
  (Playwright, 390×844 with an emulated keyboard).
- Next: owner checks on a real Android phone (Quick booking with a long SMS, typing in sheets).

# December 3 — Owner's task: technician and payouts, Sales, lock until paid, address, parts, time and days, shopping list (done)

1. **New technician**: Team → "Add technician" (name, phone, email = login, password; only the Owner sets it, no
   invite). A technician cannot change the password (profile hidden + 403, Forgot password refused); the Owner resets
   it in Team. The technician sees only assigned jobs (Field menu), closes their own job; the Owner gets a push "Job #N
   closed by {name} — amount". `works_alone` turns off when another active technician exists.
2. **Payouts**: Team → technician → Payouts (Owner only, `managePayouts`): fully paid jobs of the period (Mon–Sun by
   default), profit = paid without tax − job expenses, a % / amount share per job (empty by default; rows without one
   highlighted and left out of the total), To pay out = shares + expenses "Paid by technician" (new checkbox in My
   expenses). "Paid out" (date, amount, method, E-transfer by default) freezes the rows into History. "My earnings"
   for technicians (view only).
3. **Sales role**: own customers (added, linked by an existing phone without seeing the rest, or invoiced), own
   invoices / estimates (create, edit unpaid, send, resend, reminders, Sent / Opened / Paid), SMS only with own
   customers. No payments, refunds, deleting, Square, payouts, statistics, expenses, settings, team, calendar, other
   jobs. "Created by" on invoices and estimates; the Owner filters Invoices by it.
4. **Notes**: author and time on job notes; all job notes in the customer's Notes tab (date, author, job #, text).
5. **Lock until paid** (`invoices.lock_until_paid`, on for new invoices, existing stay unlocked): the online page shows
   brand, number, date, short description, amount due and Pay only; no PDF / photos (404) and no PDF in the email
   until paid in full; then everything, and the receipt carries the full PDF.
6. **Send receipt** is on by default in "Receipt & review" (Close job window and Paid screen).
7. **"+ Add report"** on Charge reader / New charge: text (mic RU | EN) and photos (camera, gallery), saved on the
   paid invoice (`payments/{payment}/report`) and in the receipt PDF.
8. **Request review** on every closed job and invoice, any number of times; each send has its own tracked link
   (`review_request_sends`), the window shows the history with link clicks. Old links (job token) still work.
9. **Unit / Buzzer**: Buzzer = the property's gate / buzzer code, a field next to Unit in Quick booking (AI and photo
   fill both). Job card, My Jobs and Today show the address without the unit and "Unit · Buzzer" next to it.
   Navigate, day route, map, trips, distance and geocoding get only street, city and region (`Property::navAddress`).
10. **"+ Add part"** in the booking form (name, part number, supplier; several): saved as job parts To order; a
    supplier not in the list is kept by name (`job_parts.supplier_name`). Quick booking / assistant fill it.
11. **Phones** shown as (604) 555-1234 (national format of the company country) on the remaining screens and in the
    fields the AI fills; stored in E.164; last-4-digits search unchanged.
12. **Day switching** on Today and the calendar: 48 px ‹ › change the day at once, swipe left / right on the schedule,
    the date picker only from a tap on the date.
13. **Booking time**: hour (8 AM … 10 PM) and minutes (00/15/30/45) dropdowns in Quick booking, new / edit visit and
    the job edit sheet; the end follows the start +2 h and can be changed; a start without an end is +2 h on the server.
14. **Shopping list** (More): private per person, mic, Enter adds, optional quantity and store, bought items struck
    and moved down, Clear bought, edit, delete; the assistant adds items (`add_to_shopping_list`).

- Migration `2026_12_03_000100` (additive only: new tables and nullable / defaulted columns). Tests in
  `Team/TechnicianAccountTest`, `Team/PayoutsTest`, `Sales/SalesRoleTest`, `Billing/LockUntilPaidTest`,
  `Billing/ChargeReportTest`, `Messaging/ReviewRequestHistoryTest`, `Jobs/UnitBuzzerAddressTest`,
  `Jobs/BookingPartsTest`, `Customers/PhoneDisplayTest`, `Jobs/BookingTimeWindowTest`, `Shopping/ShoppingListTest`.
- Next: deploy with the migration, Owner adds technicians in Team, checks the swipe and the time dropdowns on the phone.

# November 26 — after the deploy check of 79dbb00 (done)

- "No invoice" counter (top strip, morning SMS, Debtors → not invoiced): jobs closed with No charge are left out
  (`MorningSms::completedWithoutInvoice`). Test in `CloseJobWindowTest`. No migration.
- Checked: the logo opens Today (sidebar `Link` to `/today`, not `/`); the raw `<b>` in the review request text box is
  the editable markup (hint under the field), bold only in the email — unchanged.

# November 26 — Owner's task: one window to close a job, receipt and review, Today as the start (done)

1. **Today is the start** (SPEC §7.28): `/today` is the day's jobs (`jobs.mine`); `/my-jobs` redirects there; the
   morning summary screen moved to `/today/summary`. PWA `start_url` = `/today`; `/` (the Android app's start) and
   sign-in (Owner, Admin, Technician) open Today; the logo follows the nav. A job is listed once on Today.
2. **Close job window** (`CloseJobSheet`, `JobCloseOutController`, `JobCloseOut`): "Complete" and "⋯ → Close job" open
   it. Paid — Cash / E-transfer (the open invoice in full, or an invoice made from the lines with taxes on top, or no
   invoice when empty), Take card payment (the reader for the open invoice or one made from the lines, then back in the
   window), Send invoice (`/invoices/{id}?send=1` opens the email; Awaiting payment as before), No charge (no reason
   asked). Note with the microphone → Work done. "Declined, unable to repair or another outcome" opens the old dialog.
3. **Receipt & review** (`ReceiptReviewStep`): Send receipt (off), Request review (on) with the location remembered
   per person (`users.review_profile_id`), email field when the customer has none (saved). Emails from the queue
   (`SendCloseOutEmails`): both → one receipt with the review block; one → that one; none → nothing; no email → nothing.
4. **Done**: payment, visit finished, job closed, redirect to Today; `service_jobs.close_request` makes a repeated Done
   a no-op. The Paid screen after Take payment shows the same step (`payments/{payment}/done`); Walk-in keeps the form.
5. **Online payment closes the job** even with a visit open (finished at the payment time, `PaidJobCloser`); not for a
   reopened job paying an invoice made before reopening. Close by voice → Today. A refund keeps the job closed.
6. **`jobs:close-paid`** (+ data migration `2026_11_29_000200`): closes open jobs paid in full with no visit booked
   after the last payment; change log `job.closed_paid`; no emails or SMS. Parts / customer / on hold are listed only.

- Tests: `CloseJobWindowTest` (every button, the 4 email combinations, no email, double Done, card, online payment with
  an open visit, reopened job, refund, Today after Done and sign-in, the command, isolation); browser
  `zz-close-job-sheet.spec.ts` (390 px: the window fits, buttons in reach). Browser specs moved to `/today`.
- Migrations: `2026_11_29_000100` (2 nullable columns), `2026_11_29_000200` (data fix). Next: deploy, check on the
  phone, confirm #1018 and #1023 are closed.

# November 26 — Owner's task: "+" button, tasks through the assistant, payments and refunds, search and Reopen job (done)

1. **"+" menu** (`create-fab.tsx`): "Booking from photo" removed with its code (`startQuickBookingFromPhotos`, the
   parse-on-open flag) and translation; photos in Quick booking and the assistant stay. Order top to bottom: Trip,
   Expense, Charge reader, Task, the booking buttons, Assistant.
2. **Task sheet** (`TaskSheet`): a new task starts with "✨ Assistant" (violet, with the glow; only with
   `can.useAssistant`) — closes the sheet and opens the assistant with the keyboard up — and "Manually" (cursor in
   Title). Not shown when editing a task.
3. **Assistant `propose_task`** (`AssistantTools`, `AssistantActions::TASK`): the text (and the job the assistant
   found, `job_id`) is kept; Confirm reads it with `TaskParser` (now also `note` and the customer's job by number or
   name) and opens the filled `TaskSheet` on the assistant page; nothing is saved before Save. A named supplier gives
   its saved address. The system prompt sends tasks, errands, reminders, buy / pick up / drop by to `propose_task`.
4. **Search** (`JobController::searchJobs`, `ServiceJob::scopeSearch`): on Jobs (Open and All) and the calendar any text
   searches open and closed jobs together; the Open chips and All's "open" filter do not narrow it. Phone digits
   (last 4 or the full number in any format, any of the customer's phones), house number, street, unit, city, email
   added. Open first, then closed, newest (last visit) first; deleted at the bottom. Row (`JobSearchResults`):
   customer, address, appliance, last visit, coloured Open / Completed / Paid / Cancelled.
5. **Reopen job** (`ReopenJob`, `POST jobs/{job}/reopen`, `ReopenDialog`): full-width blue button under the customer
   on Completed / Invoiced / Awaiting payment / Paid / Cancelled jobs only. Day, arrival windows, Now, No time, No date;
   technician Me; "Notify client" sends the booking confirmation. The job becomes Scheduled (New without a date),
   `service_jobs.reopened_at` keeps `SyncJobBillingStatus` from closing it again by its paid invoice; Complete / Close
   by voice clears it. Status history "Reopened" and change log `job.reopened`.
6. **Invoices**: Unpaid (default) · Paid · Refunded · All; Paid newest payment first, charges without a booking
   included. Paid rows: customer or Walk-in, phone, first line, amount, Card ····1234 / Cash / E-transfer, paid date and
   time, number. Search over every status: name, phone (last 4 / any format), address, amount, number, card's last 4.
   "Add customer" on a Walk-in invoice (`POST invoices/{invoice}/customer`): pick a customer or type one; the invoice
   and its job move to them.
7. **Refunds** (`RefundInvoice`, `RefundAmounts`, `RefundDialog`): Refund button next to the invoice's buttons (no longer
   under ⋯) and on the Paid screen. Full refund = what is left; Partial = amount without taxes + ticked GST / PST
   (company rates, ticked as on the invoice), total worked out by code, never above what is left; reason optional; any
   number of refunds. Square card payments are refunded at Square; if Square says no, its reason shows with "Record as
   cash / e-transfer" (no "Refund on reader": the Android Square SDK cannot refund). Cash / E-transfer / Card refunds
   are recorded only; a cash refund leaves cash on hand. Refund rows keep `refund_taxes` and `refund_status`
   (webhooks `refund.created` / `refund.updated` set it; a failed one is voided). Statistics (money by method, GST /
   PST, tax CSV), the tax reserve and revenue / average ticket / profit per job take the refund's own amount and
   taxes back. Job page shows "Refunded $XX.XX". "Send refund receipt" (`RefundReceiptMail`) only on the button.
8. **Empty invoice**: no lines or $0 and no payments → `draft` (`InvoiceStatus::Draft`); it neither closes nor bills
   the job and is not under Paid.
9. **Microphone**: "RU | EN" two-half switch next to every microphone.
10. "Edit by voice" in My Jobs was already shown when working alone (test added). Done on "Buy at {supplier}" lists its
    parts, all ticked: ticked → Waiting, unticked stay under Order (a new "Buy at" task for them).

- Migration `2026_11_28_000100_add_reopen_and_refund_details`: `service_jobs.reopened_at`, `payments.refund_taxes`,
  `payments.refund_status` (no rows changed).
- Tests: `tests/Feature/Owner/November26Test.php`, `AssistantTest` (propose_task), `TodoPartsTest` (parts list on
  Done), `RefundsAndCallbacksTest` (reason optional).
- Next: Grok Bot deploys and runs the migration.

# November 25 — Owner's task: fix any data, booking confirmation, reports with photos, the app's microphone (done)

Parts 1–7 (no required fields), 24–29 (No time / No date) and 30–33 (search) were done in PR #103; this task adds:

1. **Fix any data** (SPEC §7.27): no status locks for corrections — `InvoicePolicy::update`, `EstimatePolicy::update`
   (new `decide` keeps Mark approved / declined to open, unsigned estimates), `SetJobStatus` (paid / invoiced jobs
   change status by hand), `JobDetailsController` (no "invoiced: cannot be booked again"), `SaveBillingDocument`
   (a total below what was paid is saved). Payments: `PATCH payments/{payment}` (amount, method, date, reference,
   note; a provider's payment keeps amount / method / transaction; cash on hand follows); pencil on each payment.
   Job notes: `PATCH job-notes/{note}` with a pencil. Corrected sent documents get `edited_after_send_at` and a large
   "Resend" until sent again.
2. **Addresses** (`App\Support\Customers\AddressHistory`): a correction moves closed jobs (and jobs with a sent
   invoice) to a hidden copy of the old address; open jobs follow. Deleting an address puts open jobs at the
   customer's one other address, else the empty one. Job page: tap the address → the customer's addresses, "Edit this
   address", "+ New address".
3. **Change log**: `RecordsChanges` on addresses, phones, emails, visits, notes, parts, cost lines, reports, expenses,
   trips, To Do; a job's history includes its visits / notes / parts / reports, a customer's its addresses and contacts.
4. **Booking confirmation** (`BookingConfirmationTexts`, `BookingConfirmation`, `BookingConfirmationMail`): SMS and
   email by Settings → Company → Booking confirmation (`companies.booking_confirmation`; page `company/booking-
confirmation` with placeholders, live preview, Reset to default, Send test to me). Sent after every new booking
   (quick booking with or without a day / time, Finish booking, assistant, SMS booking, online booking); the result is
   on the job (`confirmation_*` columns) with "Resend confirmation" or a red reason.
5. **Reports**: "+ Add report" in the invoice / estimate form (`has_report`, `report_text`, `report_photos`);
   `POST jobs/{job}/report-photos` (1600 px JPEG, EXIF, saved as the job's After photos); PDF "Service report" with
   photos two in a row, kept under 8 MB (`DocumentPdf::PHOTO_STEPS`); online page shows it; estimate → invoice copies
   it; Preview / Download PDF. Separate job reports (`job_reports`, `JobReportController`, page `reports/form`, PDF
   `pdf/job-report`, email with PDF, SMS with `/r/{token}`), listed under the job's Files.
6. **The app's microphone** in every `Textarea` (insert at the cursor), RU / EN saved per person
   (`users.dictation_language`, `PUT settings/dictation-language`; `companies.default_dictation_language` = ru for the
   owner's companies). "Translate to English" (`POST ai/translate`, AI_MODEL_BOOKING) with Undo; "Write with AI"
   (`POST ai/report`, AI_MODEL_ASSISTANT).
7. Migration `2026_11_27_000100_add_booking_confirmation_reports_and_dictation`: new columns and tables; the owner's
   companies (named "Doctor Appliance…" / "Duct Works…") get RU, 24 hours and 85.

- Tests: `EditAnythingTest`, `BookingConfirmationSettingsTest`, `ServiceReportTest`, updated booking / billing tests,
  tenant isolation for `JobReport` and `ReportPhoto`.
- Not built: pencils next to every single field of the job page — fields are corrected through the existing sheets
  (customer card pencil, appliance, status, address, notes); invoice line descriptions (one-line inputs) have no
  Translate button, the document notes have.
- Next: Grok Bot deploys and runs the migration.

# November 25 — Owner's task: no required fields, jobs without a time, one search (done)

1. **No required fields** (SPEC §7.26): `required` → `nullable` in every form request and inline validator of
   booking / job (`JobRequest`, `VisitRequest`, `VisitController`, `JobDetailsController`), To Do (`TaskRequest`),
   parts (`PartsController`, `JobCostController`), customer (`CustomerRequest`, `PropertyRequest`,
   `ApplianceRequest`, `SaveProperty`), estimate / invoice (`DocumentRequest`), New charge (`ChargeController`),
   expenses (`BusinessExpenseRequest`, `JobExpenseController`), mileage (`TripController`), payment
   (`PaymentRequest`, method "Other" allowed). Formats are checked only when filled. Stand-ins: "Untitled",
   "Unnamed customer" (`Customer::buildDisplayName`, texts use no name), today, 0 / the balance, "Other" category.
2. **Front end**: no `required` attributes, Save never disabled (job form, document form, task sheet, payment,
   job edit sheet, quick trip, New charge). A failed save (5xx / no network) shows a large red toast and the form stays
   open (`use-flash-toast.ts`); a saved form shows "Saved" with Open (`App\Support\Ui\SavedToast`).
3. **No time / No date** (`App\Support\Jobs\UnscheduledJobs`, column `service_jobs.planned_date`): a booking with a
   day and no time keeps the day; Calendar (day / week) gets a "No time" strip above the hours (`NoTimeStrip`, tap
   opens the job, drag onto the hours books it) and "No date" above today; Today (`MorningSummary`: `no_date`,
   `no_time`) and My Jobs (`noTime`, `noDate`) show them first; the morning SMS lists them; a visit with a time clears
   the day (`SaveVisit`). They count under No time in Not completed jobs as before.
4. **Search** (`ServiceJob::scopeSearch`): part of a word, any case, from the first character; name, phone in any
   format, address, city, problem, notes (and team notes), appliance type / brand / model / serial, job, invoice and
   estimate number. Jobs (Open and All), Calendar (`search`, `searchResults`) and Customers (a customer whose job
   matches) use it; a search covers every status and the trash (marked Deleted).
5. Migration `2026_11_26_000100_no_required_fields_and_planned_date`: `service_jobs.planned_date` (date, nullable,
   indexed); NOT NULL dropped from the form columns (defaults kept, no rows changed). Existing jobs without a visit
   show under No date by themselves after the deploy.

- Tests: `NoRequiredFieldsTest` (every form saved empty; No time in calendar / Today / My Jobs / SMS / counters; No
  date group; technician scope; search by name, phone formats, part of the address, invoice number, model; deleted
  jobs marked).
- Not built: the calendar has no month or list view (day, week and map only); the strip is in day and week.
- Next: Grok Bot deploys and runs the migration.

# November 25 — Grok Bot notes after PR #101: backup:list, local backup folder, translation keys (done)

1. **`backup:list`** without external storage no longer crashes (S3 bucket null): it says "External backups are not
   set up yet" and lists the local copies (`BackupManager::localList`); `--files` only prints the notice.
2. **Local backup folder** `storage/app/local-backups`: made and repaired as 2770 (deploy user and www-data share the
   group; a 2700 folder made by one stopped the other). Dumps stay 0600.
3. **Translations**: the second `jobs.details` group replaced the first (job page showed `jobs.details.created`); merged
   into one. New test `TranslationKeysUniqueTest` finds a key repeated in one array of a lang file; it also found
   `jobs.all_statuses`, `customers.open`, `customers.owes`, `nav.tab_calendar` (earlier copies removed; the texts on
   screen do not change).
4. No migrations; no new settings.

- Tests: `TranslationKeysUniqueTest`, `BackupTest` (folder 2700 → 2770, dump 0600, backup:list without storage).
- Next: nothing for the owner; the server picks it up with the next deploy.

# November 25 — Owner's task: closed jobs stay on Today (done)

1. **Close job** (`CloseJob`): records outcome, `closed_at`, `closed_by`; finishes a visit on the way / in progress;
   writes Completed into the job, then `SyncJobBillingStatus` moves it to Invoiced / Awaiting payment / Paid by its
   invoices. New: today's visit not marked as started is marked Completed (was Cancelled, so the job vanished from
   both tabs); later visits are cancelled as before.
2. **Today** (`JobController::mine`, day tab and the "others on this day" count): jobs in Completed / Invoiced /
   Awaiting payment / Paid or with `closed_at` are left out (a visit still on the way / in progress stays, for
   Finish); they show under Completed. Calendar and morning summary unchanged.
3. **Auto-close on full payment** (`SyncJobBillingStatus::closesItself`): all non-void invoices settled, at least one
   with a total, no visit on the way / in progress, none booked later, status not parts flow / on hold / waiting for
   customer → `CloseJob` as Repaired. Off for a status set by hand and inside Finish visit.
4. **`jobs:close-finished`** (`--dry-run`): one-off fix of jobs closed earlier with an open status and of fully paid
   jobs never closed (a visit left in progress on an earlier day is finished); prints company, job number, from, to.
5. No migrations; no new settings.

- Tests: `ClosedJobsOffTodayTest` (close → Completed, off Today, under Completed, off the open list; later visit
  cancelled; invoice → payment → close; paid in full by cash / e-transfer / card closes by itself; parts flow and
  visit ahead stay open; Finish keeps the technician's outcome; the command: dry run, real run, every company, rerun).
- Next: Grok Bot backs up the database and runs `jobs:close-finished` on the server; the owner checks a real job.

# November 25 — Owner's task: job buttons, Awaiting payment, invoice opens, review reminder, one Today feed (done)

1. **Job buttons** (SPEC §7.25.1): the "+ New estimate / + New invoice" links and the Hand to technician, Take payment
   and Close by voice buttons above the tabs are gone; one block of five buttons of one size (`min-h-11`) with icons
   at the bottom of the Job tab; the tab ends with `pb-44` so the round "+" covers nothing.
2. **Awaiting payment** (`JobStatus::AwaitingPayment`, SPEC §7.25.2): `SyncJobBillingStatus` moves a job with a sent,
   owed invoice there (finishing an open visit), and to Paid when every invoice is settled; called by `SendDocument`
   and Close by voice's text. Parts-flow jobs keep their status. Off My Jobs (day), the calendar and the morning
   summary. The "Complete job" bar of a paid job is gone (it closes by itself).
3. **Orange chip and list** (`JobBacklog::summary` → `awaiting_payment`, `AwaitingPaymentController`,
   `invoices/awaiting-payment`).
4. **Invoice opened**: `PublicDocument::url` gives invoices `/i/{token}` (`PublicDocumentController::open`):
   `first_opened_at` / `last_opened_at` for guests only, then the invoice page. Shown in the job's invoice row and the list.
5. **Review reminder**: review links in invoice, receipt and review emails go through `/r/{token}/{location}`
   (`ReviewTracking`, `ReviewLinkController`, `service_jobs.review_clicked_at`). `reviews:send-reminders` (every 5
   minutes) sends one email 24 h after full payment where a review was requested by hand and nothing was clicked
   (`review_requests.reminder_sent_at`; wait `REVIEW_REMINDER_DELAY_MINUTES`). Job page: Review requested / clicked /
   Reminder sent.
6. **Today**: one feed of jobs and to-dos (`TodoCard`), All / Jobs / To Do (All on every open), to-dos without a time
   on top, done at the end, "Carried over" in red (carry-over by `tasks:roll` as before). New to-do types 🛒 / 🏠 / 📞
   with 🏠 by default. A to-do opens its page `tasks/{task}` (`TaskController::show`). The saved Jobs / To Do choice
   (`jobs.panes`) is removed (the `today_panes` column stays, unused).
7. Migration `2026_11_25_000100_add_awaiting_payment_and_link_tracking` (new nullable columns; finished jobs with a
   sent, owed invoice move to awaiting_payment). New `.env` key `REVIEW_REMINDER_DELAY_MINUTES` (default 1440).

- Tests: `AwaitingPaymentTest` (send → Awaiting payment, off Today and the calendar, counter and list; estimate changes
  nothing; /i/ opens; paid in full by cash / e-transfer / card → Paid; two invoices; visit finished; parts flow;
  void; tenant and technician), `SquareTest` (online payment closes the job), `ReviewReminderTest` (reminder once after
  24 h, a click in any email stops it, nothing without a request or before payment, short wait, foreign links),
  `TodoPartsTest` (feed, to-do page, carried over, access), browser `zz-job-buttons`, `zz-todo-parts`,
  `zz-plus-draft-tasks`, updated delivery / review / receipt tests.
- Next: the owner checks the flow on a real job (send → Opened → paid → Paid; review reminder a day later).

# November 24 — Owner's task (part 2): My expenses of a job, Close by voice with Confirm & send (done)

Items 1, 2, 5 and 6 of the task (deleting jobs, no Cash on hand, statistics fields, Statistics) were already in
`main` (PR #98); checked by their tests (`JobDeletionTest`, `StatisticsTest`, navigation tests) and left as they are.

1. **My expenses** (SPEC §7.24.5): block on the job page (`JobMyExpensesSection`, `JobExpenses`,
   `JobExpenseController`, `POST/PUT/DELETE jobs/{job}/my-expenses`). One total or several lines; each line is a
   business expense with the job's `service_job_id` (category "Job expenses"), the same record in Expenses & taxes.
   Owner: every line; a technician on the job: their own lines only. The expenses list under Costs & profit was
   removed (duplicate). Lines go to the trash and back with the job (already in `ServiceJob::dependentQueries`).
2. **Close by voice** (SPEC §7.24.6): the AI also returns `expenses` and a `check` flag per line; the preview edits
   note, invoice lines (name, amount, type, taxes), My expenses, payment, status / part, appliance type and brand, and
   moves lines between the invoice and My expenses. "Confirm & send" saves and texts the invoice with its link
   (unpaid) or the receipt (paid); "Save only" saves without sending. Totals from code (`ChargeLines`).
3. No migrations; no new settings.

- Tests: `JobMyExpensesTest` (lines add up and are business expenses of the job, one total without a name, technician
  sees only own lines, unassigned technician / other company refused, receipt expense with a job shows in the block),
  `VoiceAndPartsTest` (AI split of invoice and expenses with "check", Confirm & send unpaid → invoice text, paid →
  receipt text, Save only sends nothing), `JobDeletionTest` (job expenses deleted and restored with the job).
- Next: the owner tries Close by voice on a real job; the receipt text wording can be made a company template later.

# November 24 — Owner's task: deleting jobs, no Cash on hand, Statistics (done)

1. **Deleting a job.** The error was `ServiceJob::deleteBlocker()` refusing jobs with invoices or payments; it is gone.
   Any job in any status is deleted with one confirm ("Delete this job?"). `ServiceJob` events soft-delete its
   estimates, invoices, payments, cost lines, parts, trips, tasks and job expenses with the job's `deleted_at` and
   restore exactly those with it; Deleted items does not list them separately. Texts stay in the customer's thread.
2. **Cash on hand removed**: the My Jobs line, the More / Expenses & taxes rows and the Cash page (`CashController`,
   `pages/cash`, routes) are gone; the cash ledger still records cash payments.
3. **Fields**: Mark as paid offers E-transfer / Card / Cash only (required); `PaymentMethod::statsGroup()`.
   `service_jobs.appliance_category` (`ApplianceCategory`), `appliance_brand`, `only_diagnostic` (migration
   `2026_11_24_000100`, fills older jobs from their appliance or the text via `ApplianceGuess`). Filled from the
   job's appliance (`JobAppliance` / `Appliance` events — quick booking, texts, rating plate), from the problem text
   on booking, by Close by voice (`appliance_type`, `brand`) and on the job page (card "For statistics",
   `PUT jobs/{job}/statistics`). Only diagnostic is set when closing as declined / unable to repair. Customer source
   pickers offer Google / Website / Repeat / Referral / Other (`LeadSource::offered()`, older values grouped by
   `group()`); a customer with an earlier job becomes Repeat.
4. **Statistics** (More → Statistics, Owner only; `StatisticsController`, `Support/Statistics/Statistics`,
   `pages/statistics`): period chips, blocks a–n of SPEC §7.24.4, money CSV. Reports merged in ("More reports";
   `/reports` redirects; duplicates by source / by appliance / average ticket removed; exports Owner only).
5. Docs: SPEC §7.24, §7.6.

- Tests: `JobDeletionTest` (every status, job with estimate + invoice + payment + costs + parts + trip deleted and
  restored whole, earlier-deleted record stays deleted, backlog, tenant), `StatisticsTest` (per day weekdays /
  weekend / week, money by method with tax, voided / deleted / other-month payments left out, average ticket,
  profit per job, months, period presets, CSV, Owner only, tenant), updated report, cash and navigation tests.
- Next: the owner checks Statistics on the live data; the AI SMS / quick booking prompts can name the brand without
  a type (now read from the problem text).

# November 24 — Owner's task: closing a job finishes its visit, Finish visit after payment, button labels (done)

1. **Close job finishes the visit.** `CloseJob::close` no longer refuses a job with a visit on the way or in
   progress: every such visit is finished through `VisitWorkflow::finishForClose` (status completed, finish time now,
   start time stamped if it was still on the way, a "Visit finished" entry in the job history), then the job is
   closed as before. Applies to Complete, Customer declined repair, Unable to repair and No charge; Cancelled is
   unchanged. `jobs.errors.visit_in_progress` removed. "Close job" in "⋯" is shown while a visit is under way.
2. **Finish visit after payment.** A started visit can be finished whatever the job's status except Cancelled
   (`JobStatus::allowsFinishingVisit`): job page (Complete), My Jobs card (`can_finish`), the Finish visit screen and
   `POST visits/{visit}/finish`. On an invoiced/paid job the status stays; the history notes the finished visit.
   Start and On my way are unchanged.
3. **Button labels never leave the button.** Base `Button`: minimum height instead of a fixed one, labels wrap by
   words (`leading-tight`, centred, `py-2`) and the button grows; fixed `h-*` on buttons across the app → `min-h-*`.
   Close job dialog: outcome buttons wrap beside their icons; the Declined / Unable pair sits two per row when the
   labels fit and one per row with a large system font (container width in rem). Job page tabs wrap instead of being
   cut.

- Tests: `JobLifecycleTest` (paid job, visit in progress → Complete / Customer declined / Unable to repair close the
  job and finish the visit; No charge without an invoice, visit in progress or on the way; Finish visit screen and
  finishing on a paid job, refused on a cancelled one), `MyJobsCardTest` (`can_finish` on a paid job), browser
  `zw-button-text.spec.ts` (360 px at 100 % and 130 % font: no button label sticks out or is cut).

# November 23 — Owner's task: Jobs without Open / All / Deleted tabs (done)

1. The tab strip under the Jobs header is gone. Jobs opens on the open (unfinished) jobs by urgency; search and the
   filter chips are unchanged.
2. "⋯" in the header: the sort, then **All jobs** and **Deleted** (count on the right when above 0). In those modes a
   line under the header names the mode; ✕ goes back to the open jobs. The header count is the mode's count.
3. Trash unchanged (30 days, Restore in the row). The URL keeps `?tab=all` / `?tab=deleted`, so old links work.
4. Docs: SPEC §7.23, UX-REDESIGN §7.4.

- Tests: `JobLifecycleTest` (open by default with the deleted count, All, Deleted, restore), browser
  `job-page-feedback.spec.ts` (no tabs, All jobs and Deleted from "⋯", ✕ back to the open jobs).

# November 23 — Owner's task: new Google review text and a larger "+" menu (done)

1. **Review request text** (`ReviewText`, `lang/en/reviews.php` → `request`): with a usable first name
   "<b>Hey {first_name}, would you take 30 seconds</b> to help me grow my small business by leaving a Google review?
   {link}" + "— {owner}, {brand}"; without one "Thanks for choosing {brand}! <b>Would you take 30 seconds</b> …
   {link}" + "— {owner}". First name = first word of the customer's first name, "Josh"-cased; empty, one letter,
   digits/symbols or a placeholder ("test") → the second text. {owner} = first name of the company's first active
   Owner (no owner name → "— {brand}"). {link} = the chosen location's review link.
2. Used in the separate review request email and in the receipt ("Request review" on Paid now has the text field
   with the ready text; changed text is sent as written, the link is added back when removed). In both emails the
   text sits in the review block (picture, stars, link) instead of the standard title/line; only `<b>…</b>` is bold.
3. The single "Review request" template left Company → Messaging (it cannot hold two texts); invoice emails keep
   their standard review block.
4. **"+" menu**: rows 62 px high (48 × 1.3), icons 26 px in 47 px circles; Quick booking / Book customer show the
   icon above the label, the label wraps at 360 px instead of being cut.

- Tests: `ReviewTextTest` (unit), `ReviewRequestTest`, `CardReaderChargeTest` (Paid text → receipt).

# November 23 — Owner's task: booking buttons only in "+" (done)

1. Quick booking and Book customer removed from the screens: Jobs (Open tab), Calendar (Day, Week, Map) and the
   sidebar / More menu. They stay only in the round "+" menu (SPEC §7.22). Today already had none.
2. Nothing fills the freed space: Day / Week / Map and the date navigation move up right under the header.
3. Code search: `BookingButtons` is rendered only in `create-fab.tsx`; no `nav.book_customer` menu item is left.
4. Tests: `zz-quick-booking.spec.ts` checks Today, Jobs and Calendar Day / Week / Map have no booking buttons and
   opens both from "+"; `workflow-feedback.spec.ts` books from "+" on a computer too (no sidebar item).

# November 22 — Owner's task: fix Tap to Pay / card payments (done)

1. **Cause**: `SquareReaderPlugin.charge` read the amount with `PluginCall.getLong()`, which returns null for any
   amount that fits in an Int (Android's JSONObject keeps it as an Integer). Every payment was refused by the plugin
   with "The payment is not complete." before the SDK started. Now `optLong` reads it; a bad parameter is reported
   by name (`INVALID_PARAMETERS`).
2. **Full error on screen**: code, message, debugCode, debugMessage, details under the plain message on Take payment.
3. **Server log** `storage/logs/card-payments.log` (`card_payments` channel): every failed card payment with amount,
   locations, SDK error, SDK version, phone, Android, app build, signing SHA-256, environments, application IDs,
   missing token permissions (docs/ANDROID.md → When a card payment fails). Plugin method `diagnostics()`.
4. Square Mobile Payments SDK stays at 2.7.0 (the latest, October 29, 2026; Tap to Pay on Android since 2.1.0).

- Tests: `CardReaderChargeTest` — a failure is written to the log with the SDK error, phone and build.

# November 22 — Owner's task: Android app and the Square reader inside it (done)

One PR (SPEC §7.21), after PR #85 was merged. The Android shell, the Square plugin and FCM push already existed
(§7.18, §7.19); this task filled the gaps.

1. **Android app** (`android/` — Capacitor's standard folder, kept instead of a new `android-app/`): voice input with
   Android speech recognition (`SpeechInputPlugin.kt`, `native-speech.ts`, plugged into `use-dictation.ts`, EN/RU);
   back button = the ← arrow, sheets close first (`MainActivity.kt`, `native-shell.ts`); camera permission and
   Android 11+ `<queries>` (speech, dialer, maps, camera); `AppShellPlugin.kt` (installed version, open the APK
   download in the browser).
2. **Builds**: `android.yml` builds on every push to `main` (version `1.0.<run>`), writes `android.json` and copies it
   with the APK to the server; pull requests that touch the app build a debug APK (compile check). The signing key
   was generated and handed to the owner (not in the repository).
3. **/android** (Owner only, `AndroidAppController`, page `android/index`): version, build date, size, Download,
   install steps. `GET /download/android.json` (public) → "Update available · Download" in the app on start
   (`AndroidUpdateBanner`).
4. **Card**: "Card" first and with the glow on Take payment (New charge and invoices too); browser line "Card reader
   works in the Android app" (link to /android for the Owner); "Tap, insert or swipe card" + Cancel
   (`SquareReader.cancelPayment`); declined / reader error / no internet messages + Try again; offline notice
   without blocking.
5. **Square**: `reference_id` = invoice number (a charge without a booking reserves it at Card; Try again keeps it;
   `SaveBillingDocument` uses the reserved number), `note` = job description; the webhook matches by invoice number
   (old UUID references still work); one payment ID pays once (a retry for the same invoice returns the earlier
   charge); card brand and last 4 saved on the payment; "Reconnect Square" in Settings → Payments when the token
   lacks the reader permissions (`missingReaderScopes`, token status cached 10 min).

- **Migration** `2026_11_22_000200_add_card_details_to_payments`: new nullable columns `payments.card_brand`,
  `payments.card_last4`, `charges.square_reference` (+ index). Nothing changed or deleted.
- Tests: `AndroidCardTest` (token endpoint: company people only, guest 401, other company never sees the token,
  Collector 403; reference_id / note, no customer data; COMPLETED + exact Total pays with ID, brand, last 4; APPROVED /
  PENDING / FAILED / other amounts do not; a recorded payment ID never pays a second invoice; repeated reports and the
  webhook record once; Square error leaves the invoice unpaid; webhook by invoice number; New charge number kept on
  Try again; Reconnect Square; /android Owner only with version; android.json).
- Not checked here: the APK build (no Android SDK here — the PR's android workflow compiles it) and a real reader
  payment.
- Next: owner adds the GitHub Secrets / variables (docs/ANDROID.md), Reconnect Square if shown, installs the APK from
  /android, pairs the reader and runs one sandbox payment.

# November 22 — Owner's task: lines and taxes on New charge (done)

One PR (SPEC §7.20), after PR #83 was merged.

1. **Lines**: New charge and a job's quick invoice are a list of line cards (Description, Amount, a large tick per
   company tax; trash top right when there is more than one line; "+ Add line" focuses the new Description). A new
   line has only the first company tax ticked (Doctor Appliance: GST on, PST off). Empty lines are left out; an
   amount without a description is "Service".
2. **Taxes per line** (`App\Support\Billing\ChargeLines`): With tax / Without tax for all lines; with tax each line's
   own taxes are taken out and the total is exactly what was typed. `DocumentTotals` (and `money.ts`) now round each
   tax once on the document total instead of per tax combination (same result for documents with one combination).
   Tax ids of another company are ignored.
3. **Totals**: Subtotal, only the taxes ticked on some line, Total; Charge button = Total = Square amount.
4. **Saved**: invoice lines carry their `tax_rate_ids`; the invoice gets only the taxes used, so the receipt email and
   the tax reserve show GST / PST from the lines. No migration (the per-line tax column already existed).
5. **Close by voice**: one line per piece of work / part / material, first tax ticked; ticks changed in the preview
   (`POST jobs/{job}/voice-close/preview`).

- Tests: `ChargeLinesTest` (one line; several lines with different ticks; with / without tax; rounding on the total;
  empty lines; Charge total = Square amount = invoice; receipt and tax reserve; quick invoice; foreign tax ids),
  `DocumentTotalsTest` (rounding on the total), updated `VoiceAndPartsTest`.
- Next: owner checks the screen on the phone.

# November 22 — Owner's task: push in the Android app, invoices / receipts / reviews by email only, "Now" test (done)

One PR (SPEC §7.19), after PR #82 was merged.

1. **"Now" test**: the real cause was not the hour but a race: the address field's background `booking/nearby`
   request reached the server between Finish booking and the calendar and used up the one-time flash, so the
   "Booked #… · Today" sheet did not open. `HandleInertiaRequests` now keeps the flash for background JSON requests;
   the sheet also keeps its state outside React. Tests: "Now" at 00:05, 06:30, 12:00, 18:45, 22:30; flash kept
   across a background request; shown once.
2. **Push in the Android app** (`@capacitor/push-notifications` 8.1.3, `FcmChannel`, `FcmClient` (HTTP v1, service
   account JWT), table `fcm_tokens`, `POST/DELETE settings/notifications/fcm`, `resources/js/lib/native-push.ts`,
   Kotlin `AppMessagingService`, `PushActionReceiver`, `MainActivity` opens the tapped page): every `AppAlert` goes to
   each install once; buttons work as in the browser; permission on the first start; `GOOGLE_SERVICES_JSON_BASE64` in
   the Android workflow; `FCM_SERVICE_ACCOUNT_BASE64` in `.env`.
3. **Email only** for invoices, receipts and review requests: Paid screen (email field from the customer, saved to
   the customer, Send off without it, Request review → review block in the receipt email), invoice page (no Send by
   SMS, route removed; typed email saved), inbox templates (no invoice link), review prompt (email; `CustomerMessageMail`
   with the review block and picture), assistant Confirm & send (email only). SMS payment reminders unchanged.

- **Migration** `2026_11_22_000100_create_fcm_tokens`: new table only.
- Tests: `FcmPushTest` (token register / move / forget; data message with page and buttons; Invoice paid → Paid
  screen URL; once per install, unregistered forgotten; no key = nothing), `BookedNowAnyHourTest`, updated
  `CardReaderChargeTest` (receipt by email with / without review, email kept, validation, never SMS),
  `ReviewRequestTest` (email, picture block, email kept), `SmsTest` (no invoice SMS), `AssistantInvoiceTest`; browser
  `zzz-card-reader-charge.spec.ts` (Send off without email), `money-screens.spec.ts` (no Send by SMS).
- Not checked here: a real FCM delivery to a phone (needs the Firebase project and the APK built with it).

# November 21 — Owner's task: card payments on site with the Square reader, receipts and reviews (done)

One PR (SPEC §7.18).

1. **Square**: OAuth as before plus `PAYMENTS_WRITE_IN_PERSON`; Settings → Payments: Square location
   (`GET payment-providers/square/locations`, `PUT payment-providers/square/location`), status, Disconnect. Tokens stay
   encrypted and refreshed. Webhook: a completed card reader payment (`reference_id` = our charge) pays the invoice
   once; FAILED / CANCELED leave it unpaid. Payment links no longer pre-fill the customer's email (no Square receipts).
2. **Android app** (`android/`, `capacitor.config.ts`, docs/ANDROID.md): Capacitor shell loading the live site, same
   name and icon; Kotlin plugin `SquareReaderPlugin` (Square Mobile Payments SDK 2.7.0): authorize from
   `GET payments/reader/session`, permissions on first use, pair / list / forget, battery, charge (online only).
   GitHub Actions `android.yml` builds the signed APK (keystore in Secrets) → artifact, release `android-latest`, and
   the server (`storage/app/android/android.apk`, served at `/download/android.apk`).
3. **Card reader** in Settings → Payments (Pair reader, readers with state and battery, Forget reader, Square's reader
   settings; a browser shows the APK link). The reader connects when Take payment opens.
4. **Take payment** (`payments/take`, component `TakePayment`): amount on top (balance, editable), Charge reader (main,
   glow; app only), Cash, E-transfer (with a confirm). Table `charges` (pending → paid / failed); the phone's Square
   payment is checked with Square before it is recorded (`POST charges/{reference}/complete`). Method stored on the
   payment (`card_reader` new). The invoice page's Take payment opens this screen; "Other ways to pay" keeps the link,
   QR and Mark as paid.
5. **Paid** (`payments/{payment}/paid`): amount, method, invoice; Send receipt by SMS and / or email, missing details
   typed there (saved to the customer and the invoice; Walk-in moves to the real customer), Request review with a
   location inside the same message (SMS text + review link; email: the review block with the picture). Only on Send.
6. **Online payment**: a payment by link that pays the invoice → push + bell "Invoice #N paid — $X" (once) to the
   Owners and the invoice's maker, opening the Paid screen. Nothing sent by itself.
7. **Job page**: Take payment; without an open invoice a quick invoice first (`jobs/{job}/take-payment`,
   `POST jobs/{job}/quick-invoice`).
8. **"+" → Charge reader** (New charge in a browser; `charges/new`): what was done, amount with / without tax (taxes
   by code, `POST charges/preview`), quick amounts (diagnostic fee + price list), totals large, customer collapsed with
   phone lookup (`GET charges/lookup`). After the payment: customer (by phone / new / Walk-in), job Completed with "Me",
   invoice Paid (`ChargeCheckout`, `PaidCustomer`).
9. **Today**: Quick booking and Book customer removed (still in "+" and on the calendar).

- **Migration** `2026_11_21_000100_add_card_reader_charges`: new table `charges`, `customers.is_walk_in` (default
  false). Nothing changed or deleted.
- Tests: `CardReaderChargeTest` (taxes with / without; quick amounts; Cash new customer + Completed job with "Me" +
  paid invoice + cash on hand; existing customer by phone + E-transfer; Walk-in and its replacement; reader charge
  checked with Square, once with the webhook; Square gets no email / phone; only the charge's person, other company
  404; webhook paid once, failed / cancelled unpaid, unknown sale ignored; invoice partial / over balance; quick
  invoice of a job; receipt SMS with review in one message; without review; email review block; Send validation;
  online push once with the Paid screen and nothing sent; location setting; reader session by role; scope and APK
  download), tenant isolation (`charges`), updated `SquareTest` (no buyer email); browser
  `zzz-card-reader-charge.spec.ts`, updated `zz-quick-booking.spec.ts` and `zz-plus-draft-tasks.spec.ts`.
- Not checked here: the APK build and a real / mock reader payment in the Square sandbox (no Android SDK, Square
  hosts or device in this workspace) — the first `android` workflow run and the sandbox check are on the owner / Grok.
- Next: owner adds the GitHub Secrets / variables for the APK, reconnects Square (new permission), picks the
  location, installs the APK, pairs the reader and runs one sandbox payment.

# November 19 — Owner's task: reminders, morning SMS, Drive backup, debtors, actions from notifications, translation, self-booking, nearby windows

Several PRs (SPEC §7.17).

## PR 4 — Jobs / To Do on Today, To Do, Parts page (done)

1. **Jobs / To Do** (`mine.tsx`, `PUT my-jobs/panes`, `company_user.today_panes`): two toggle buttons in the header of
   Today instead of the title; both → two columns with compact job cards; both off is refused (client and server);
   the choice is kept per person; no choice yet → both from 768 px, Jobs on phones.
2. **To Do** (`tasks` + kind, address, lat/lng, job, repeat, planned_date, supplier): Home tasks only for their maker
   (scope + policy); "+" and the microphone field (`TaskParser`, `AiFeature::TaskParse` = `AI_MODEL_BOOKING`,
   `POST tasks/parse`, counted in the daily AI limit); "On the way: near the job at {time}, {N} km" (5 km); `tasks:roll`
   every 15 min carries undone tasks to today ("carried over N days") and makes the next repeating task; Parts /
   Materials done → "Add a receipt?" (`AfterPartPrompts`, the receipt camera flow); automatic "Buy at {supplier}: N
   parts" (`SupplierTasks`), closed by itself when nothing is left to order there. Addresses geocoded by
   `GeocodeAddress` (needs `GOOGLE_MAPS_SERVER_KEY`).
3. **Parts** (`PartsController`, page `parts/index`, table `job_parts`, `suppliers`, Company → Suppliers): Order
   (by supplier) / Waiting (days, > 7 highlighted) with counts; inline number / quantity / supplier; "check" on the
   AI's number (`SuggestPartNumber` now fills each part); Bought / Ordered / Arrived; "Parts ordered" on the job orders
   every part; the bar's parts counters and More → Parts open it. Status follows (`JobParts::syncStatus`), new
   `JobStatus::PartsReady`: notification + the "Text the customer" sheet with three windows, sent only on Send.
   Close by voice adds the named part. The job page lists the parts with "Part needed".
4. **Morning SMS**: the Owners' tasks of the day, parts to buy (by supplier) and to receive.

- **Migration** `2026_11_20_000100_add_todo_and_parts`: new tables `suppliers`, `job_parts`; new nullable / defaulted
  columns on `tasks` and `company_user`; parts already saved on jobs waiting for a part are copied into `job_parts`
  (the old `service_jobs.part_*` columns stay, nothing deleted).
- Tests: `TodoPartsTest` (Jobs / To Do kept and never both off; task fields, Home hidden from others and the Owner;
  carry-over with days; weekly / monthly repeat once; On the way; microphone fills, saves nothing, AI counted; receipt
  offer; Buy at {supplier} made / counted / closed; Parts tabs, groups, days waiting; inline edit and "check"; Bought /
  Arrived / Ordered; status rules and Parts ready text only after Confirm; Parts ordered; on-site job unchanged; job
  page; suppliers and another company; morning SMS tasks and parts), tenant isolation (`suppliers`, `job_parts`),
  updated `VoiceAndPartsTest` and `QuietMorningBackupTest`; browser `zz-todo-parts.spec.ts`.
- Decisions (no answer in the task): "On the way" radius 5 km; the "Buy at" task is the first Owner's; ticking it done
  marks those parts bought; a repeating task makes the next one on its day (not ahead); Parts page for people who see
  the Jobs list; parts of cancelled jobs are hidden.
- Next: owner checks Today (Jobs / To Do), To Do and Parts on a phone, adds suppliers in Company → Suppliers.

## PR 3 — self-booking by link, windows by area (done)

1. **Self-booking** (`SelfBookingController`, table `booking_links`, public page `public/self-booking` at `/book/{token}`):
   no sign-in, 7 days, one booking (locked row, `used_at`). Free windows of the next 7 days (`NearbyWindows::freeWindows`
   = company windows minus busy, closed days skipped), name / phone / address filled when known, what is broken, photo of
   the sticker (saved as a job photo). Sending: the window is checked again, the job is made (`DirectBooking`, existing
   or new customer), `service_jobs.self_booked = true` (teal edge and a "Self-booked" chip in the calendar day and week),
   push + bell to the Owners. The AI adds the link to its draft when `wants_time` (new triage field).
2. **Windows by area** (`NearbyWindows`, `GET booking/nearby`): geocoded addresses (existing `GeocodeProperty`, Places
   coordinates) → days with a job within 15 km come first with "Nearby: job in {city}, {N} km" — on the self-booking
   page (also re-ranked for an address typed there), in Book customer / Quick booking (free window chips), and in the
   SMS triage prompt ("Nearby days"). No position: the usual order.

- **Migration** `2026_11_19_000300_add_self_booking_links`: new table, one defaulted column.
- Tests: `SelfBookingNearbyTest` (nearby first with label, busy windows hidden, no address = usual order, booking form
  endpoint, AI context, link in the draft and nothing sent, page prefill without sign-in, booking marked Self-booked with
  photo and push, once only, expires after 7 days, busy window refused and new customer, calendar flag, other company),
  tenant isolation (`booking_links`).
- Next: owner checks the morning SMS, Drive backup, notification buttons and the new screens on a phone.

## PR 2 — debtors and soft reminders, Russian → English, prices and answers, clarifying questions, hand to technician (done)

1. **Debtors import** (`DebtorImport`, `DebtorsController`, page `invoices/import-debtors`, Owner only, gate
   `importDebtors`): CSV name, phone, email, address, date, work, amount, note → preview (customer found by phone / email
   or new, problems per row) → Confirm: customer, Completed job on the date (finished visit, outcome Repaired), invoice
   open and not sent; no amount → line `needs_amount` ("Amount needed"; `SyncInvoice` keeps it Unpaid).
2. **Unpaid** (`invoices/unpaid`, link in Company settings and the "No invoice" chip of the unfinished-jobs bar): open
   invoices, filters not reminded / reminded / answered / no invoice; Completed jobs without an invoice with New invoice.
3. **Soft reminder** (`PaymentReminders`, `MessageKind::PaymentReminder`, `invoices.reminder_*`): select → preview →
   Confirm; template in Prices and answers ({first_name}, {my_name}, {company}, {appliance}, {month}); no amount, no
   link. The customer's answer → triage draft with the amount and the link (added by code if the AI left them out);
   push main button "Send reply" (one tap). Unanswered → "customer is quiet" (PaymentReminder counts); never repeated.
4. **Completed without invoice** counter `no_invoice` in `JobBacklog::summary` (bar chip, not in the total) and in the
   morning SMS.
5. **Russian → English** (`Translator`, `AiFeature::Translate` = `AI_MODEL_ASSISTANT`, `POST messages/translate`): Send
   with Russian in the box translates and puts the English text back; second Send sends. Switch in Prices and answers
   (on by default).
6. **Prices and answers** (Company → Prices and answers, `AnswersController`): diagnostic fee, service areas, hours,
   notes go to the SMS triage prompt (`ReplyGuide::facts`); the AI names no other price.
7. **Clarifying questions and sticker** (`ReplyGuide::compose`): about a breakdown → at most 2 questions (cut by code);
   no model number on the customer's appliances → photo of the sticker with where to find it (fridge, washer, dryer,
   dishwasher, range). "Send clarifying questions automatically" (off by default; `Clarifier`): business hours, once
   per 24 h per number (`sms_threads.last_clarify_at`), `MessageKind::Clarifying`.
8. **Hand to technician** (`JobHandoffController`, `HandoffSheet` on the job page): app person or outside technician
   (Prices and answers → Outside technicians); preview of both texts → Confirm sends both (`MessageKind::Handoff`, never
   "customer is quiet"); an app person becomes the job's technician; "Handed to: {name}" on the job; photos by a signed
   link valid 14 days (`shared/jobs/{job}/photos`).

- **Migration** `2026_11_19_000200_add_debtors_answers_and_handoff`: new nullable / defaulted columns only.
- Tests: `DebtorsAnswersHandoffTest` (preview saves nothing, Owner only; Confirm find / create, Completed job, invoice
  not sent, amount needed; reminder text without amount / link, nothing before Confirm; answer → draft with amount and
  link, one tap; unanswered → quiet once, not repeated; Unpaid filters; no_invoice counter; translation and English
  untouched; prices in the prompt, max 2 questions, sticker, no sticker with a model; auto clarify off / on / hours /
  24 h; settings; hand-off preview → Confirm, app technician assigned, signed photos; other company).

## PR 1 — fixes, "customer is quiet", morning SMS, Google Drive backup, buttons on notifications, shortcuts (done)

1. **Fixes**: "Edit by voice" on My Jobs for everyone who may edit the job (`can_edit`, also when working alone);
   `summary:morning` now runs every minute (was every 5), as does the new `summary:morning-sms`.
2. **I did not answer**: default 2 hours (migration moves companies still on 3 to 2); reminders carry buttons (main
   action, Draft, Later).
3. **Customer is quiet** (`SmsThreads::waitForCustomer`, `remindQuiet`, `sms_threads.silent_*`): a person's text
   (General / Reply) without an answer in N hours (Auto messages → Customer is quiet, 2 by default) → one reminder to its
   author with Text again (`NudgeWriter`, `AI_MODEL_BOOKING`, chat `?nudge=1`), Call (`?call=1` opens the dialer), Not
   waiting. Not for auto replies, On my way, review requests, "Not waiting for a reply" (`messages.no_reply_expected`,
   `POST messages/{message}/not-waiting`, a link under each of our texts). Ends when the customer texts. Business hours
   only. Still quiet the next morning → a line in the morning SMS (once).
4. **Morning SMS** (`summary:morning-sms` every minute, `MorningSms`, Company → Morning SMS & backup): personal number,
   time (06:30), on/off; sent from the company number straight through the SMS provider (not stored in customer chats);
   replaces the Owners' morning push. Jobs in order with time, name, phone, address, what is broken; no address;
   unanswered texts; quiet customers; unpaid (count, sum); Completed without invoice; parts; "Backup failed".
5. **Google Drive backup** (`backup:drive` every 5 min, acts from 03:00 company time; `GoogleDrive`, `DriveBackups`,
   table `drive_backups`): Connect Google Drive (scope `drive.file`), folder "{company} Backup", customers CSV and next
   7 days jobs CSV, 30 newest copies kept (older files deleted from Drive), failure → notification + morning SMS line.
   Off until `GOOGLE_DRIVE_CLIENT_ID` / `GOOGLE_DRIVE_CLIENT_SECRET` are set.
6. **Buttons on push notifications** (`PushActions`, `PushOperations`, table `push_actions`, `POST push-actions/{token}/{action}`,
   service worker `notificationclick`): every incoming SMS → push to Owners/Admins with the AI's one line
   (`summary` in `SmsTriage`), main action (move / change time / cancel / book a known customer with an address, a day
   and a window — done on tap, the text says what will happen), Draft, Later (`push:resend` every minute, 1 hour).
   The notification list in the app shows the same buttons.
7. **Shortcuts** in the manifest: By voice (`/assistant?mic=1`) and Quick booking (`/jobs/quick-booking?mic=1`); the
   microphone starts by itself (`MicButton autoStart`).

- **Migration** `2026_11_19_000100_add_reminders_morning_sms_and_drive_backup`: new company columns with defaults,
  `sms_reminder_hours` default 3 → 2 (rows with 3 become 2), `sms_threads.silent_*`, `messages.no_reply_expected`, new
  tables `push_actions`, `drive_backups`. Nothing deleted.
- Tests: `QuietMorningBackupTest` (Edit by voice when alone; schedules every minute; I did not answer 2 h / repeat / max
  3 / Done; quiet reminder 2 h, once, buttons; not for auto reply / On my way / review / Not waiting; ends on answer;
  after-hours → next opening; in the morning SMS once; Text again draft, nothing sent; incoming push with the AI line and
  main action, tap moves the visit, once, other person 404, customer not texted; Book from push; Later after 1 h; Not
  waiting from push; other company token; morning SMS time / once / replaces push / not in chats; content; Backup
  failed; settings; Drive 03:00, two CSV, 30 copies kept; failure alert; CSV formula safety; Connect / callback;
  manifest shortcuts), tenant isolation (`push_actions`, `drive_backups`), updated `SmsAutomationTest`.
- Owner: fill Company → Morning SMS & backup (personal number) and press Connect Google Drive after the server has
  the Google OAuth client.

# November 18 — Owner's task: texts with AI, auto replies, voice, photos, booking edits, morning summary

Three PRs (SPEC §7.16).

## PR 3 — receipt from a photo, morning summary, mileage of the day (done)

1. **Receipt from a photo** (`ReceiptReader`, `AI_MODEL_ASSISTANT`, `POST business-expenses/read-receipt`): camera in
   Expenses / My expenses (`ReceiptCameraButton`) and "Read receipt" on a new expense. The form is filled and
   highlighted (merchant, date, category, description, amount before tax, GST / PST by the company's tax names, other
   taxes into the tax total); the photo becomes the receipt; Save stores it. Nothing saved before Save.
2. **Morning summary** (`summary:morning` every 5 min, `MorningSummary`, `TodayController`, page `today`): per person
   and company (`company_user.morning_summary_*`, Settings → Notifications: on/off and time, default 07:00): push + bell
   "4 jobs today · 1 unanswered text · 2 unpaid invoices ($…) · 1 part to receive" opening **Today**: jobs in order,
   no address, unanswered texts, unpaid invoices, parts. Code only.
3. **Mileage of the day** (`mileage:day-routes` hourly, acts from 20:00 company time): start address → the person's own
   started jobs in order → start, Google Distance Matrix, a **draft** trip (`trips.is_draft`). Drafts show "Draft" in
   the log and are left out of totals, CSV, profit and the expenses hub until the Owner / Admin confirms (button) or
   corrects (Save) them.

- **Migration** `2026_11_18_000300_add_morning_summary_and_day_route_drafts`: new columns with defaults on
  `company_user` and `trips`. Nothing existing changes.
- Tests: `ReceiptSummaryMileageTest` (receipt fields, GST / PST and totals by code, unknown tax and category, My
  expenses, nothing saved, photo saved with the expense, daily AI limit; Today for office and technician; morning
  summary time, once, off, setting; day route draft, only own jobs, not counted until confirmed, roles), AI schemas.

## PR 2 — On my way with ETA, review request after payment, close by voice, quick edit by voice, parts (done)

1. **On my way with the drive time** (`VisitActionController`, `DistanceMatrix::minutes`, `lib/geo.ts`): the phone's
   position (4 s at most) and the job address → Google Distance Matrix with traffic → template **On my way (with ETA)**
   (`MessageKind::OnMyWayEta`, placeholder `{eta_minutes}`, editable in Messaging). No address / position / route → the
   usual On my way text. Sent at once in Automatic mode.
2. **"Send a review request?"** (`invoices:paid-followup`, every 5 min): 2 h after an invoice is paid, a notification to
   the person who took the payment (else Owners), once per invoice (`invoices.review_offered_at`). It opens the invoice
   with the review request open (`?review=1`); nothing is sent before Send.
3. **Close by voice** (`VoiceCloser`, `JobVoiceController`, `VoiceCloseSheet`): microphone + text → `AI_MODEL_ASSISTANT`
   → note, lines, tax included or not, payment, status / part. Taxes and total by code (`InvoiceDraft::prices`,
   `DocumentTotals`). Preview → Confirm: Work done note, invoice, payment, visit finished, job closed (or Need to order
   parts with the part name).
4. **Quick edit by voice** (`BookingEditor`, `AI_MODEL_BOOKING`): at the top of the job's edit sheet; only named fields
   come back (`changed_fields`), are filled and highlighted, saved by Save. "Thursday", "tomorrow", "Now" by code in the
   company time zone; a technician by name; phone in E.164. The sheet also edits phone, email, problem, notes.
   **Edit by voice** on My Jobs cards (office) and in the calendar job details opens it (`?voice_edit=1`).
5. **Parts** (`JobPartsController`, `PartCard`): part name, number, supplier, order date on the job; moving to Need to
   order parts runs `SuggestPartNumber` (`PartFinder`, `AI_MODEL_ASSISTANT`) → "Possible part number … CHECK" with Use.
   **Part arrived** (Waiting for parts, office): text with the 3 nearest free windows, editable, sent on Send.

- **Migration** `2026_11_18_000200_add_parts_and_review_offer`: nullable columns on `service_jobs` and `invoices` only.
- Tests: `VoiceAndPartsTest` (ETA text, no position, editable template; review offer after 2 h, once, nothing sent;
  close by voice preview creates nothing, Confirm saves all, taxes with / without tax, parts status; quick edit only
  named fields, nothing saved, not understood, technician / phone / Now; edit sheet saves contacts; part suggestion only
  as a suggestion; Part arrived windows and Send; roles and another company), AI schemas.

## PR 1 — texts read by the AI, reminders, auto replies, Done, new-message badge, Possible warranty (done)

1. **The AI reads every incoming text** (`TriageIncomingSms` queue job → `SmsTriage`, `AI_MODEL_BOOKING`): the text, the
   last 10 messages and the customer's open jobs go in; urgency, actions (book / reschedule / change_time / cancel) and
   a reply draft come back (stored in `messages.ai_triage`). Days like "tomorrow" / "Thursday" / "завтра" are turned
   into dates by code (`RelativeDate`, company time zone). Actions only for a known open job with a visit that has not
   started. The chat shows a card under the message (`AiMessageCard`): tap an action → preview → Confirm / Dismiss
   (`SmsAssistController`, `SmsActions`). Book opens the filled Book customer form (Quick booking parser; the sender's
   number fills the phone). Moving and cancelling never text the customer; change log "AI assistant".
2. **Reply draft** goes into the reply box (and "Use reply draft"); only Send sends it.
3. **Urgent**: red label on the message, the chat and the conversation; urgent conversations first in the list until
   a reply or Done.
4. **MMS photos** (Twilio `MediaUrlN`, Telnyx `payload.media`): downloaded (`SmsProvider::fetchMedia`), kept private
   (`messages.media`, shown in the chat), copied to the open job's photos; read by `AI_MODEL_ASSISTANT`
   (`PlateReader`): a rating plate's brand, model, serial attach to the job's appliance only after Confirm.
5. **New-message badge** on job cards in My Jobs and the calendar (day, week, details): unread texts from the customer of
   an unfinished job, with the count; gone when the chat is read (a technician reads them on the job page). Incoming
   texts link to the customer's open job first.
6. **Reminders** (`sms:sweep` every minute, `SmsThreads`, new table `sms_threads`): push + bell to Owners and Admins
   after N hours (Settings → Auto messages, default 3), at most 3, business hours only (moved to the next opening); a
   text from outside business hours gets one reminder at opening. A reply or **Done** (new chat button) stops them.
   Web push was already set up (VAPID, service worker, Settings → Notifications).
7. **Auto messages** (Company settings → Auto messages, Owner): auto reply to texts (off by default; text; delay 0 / 5 /
   15 / 30 / 60, default 15) — only when nobody replied in time, once per 24 h per number, business hours only,
   Automatic SMS mode only, never to staff (their profile phone). Missed-call text: same rules; Telnyx voice webhook
   `/webhooks/voice/telnyx` (`VoiceWebhookController`), **off** until `TELNYX_VOICE_ENABLED=true` and the number's calls
   go through a Telnyx voice app.
8. **Possible warranty** (`PossibleWarranty`): a job of the customer finished within 90 days (setting) → amber notice on
   the job page and in the chat with the earlier job (date, what was done, parts) and a link.

- **Migration** `2026_11_18_000100_add_sms_automation`: new company columns with defaults, two nullable JSON columns on
  `messages`, new table `sms_threads`. Nothing existing changes.
- Tests: `SmsAutomationTest` (auto reply delay / reply in time / 24 h / after hours / staff / missed call; reminders
  interval, max 3, next morning, setting, Done, reply; badge appears and goes; nothing moved, cancelled, booked or sent
  before Confirm; plate only after Confirm; tomorrow / weekday dates; daily AI limit; roles; another company; Possible
  warranty inside and outside 90 days; settings), tenant isolation (`sms_threads`), AI schemas.
- Next: owner checks texts, voice and receipts on a phone after deploy; Telnyx voice for the missed-call text.

# November 16 — Assistant: composer on the keyboard, microphone, invoice from photos

1. **Composer right on the keyboard** (assistant, SMS chat, Quick booking): `interactive-widget=resizes-content` in the
   viewport meta; `useViewportKeyboard` (layout) writes `--app-vvh` (visualViewport height, used instead of 100vh),
   `--app-kb-inset` (keyboard over the page, iOS) and `data-keyboard="open"` on `<html>` while a text field is focused
   and the screen has shrunk. `ChatDock` sits right above the bottom bar (`--app-tabbar-h`); while the keyboard is open
   the bar and "+" hide and the composer sits on the keyboard; opening the keyboard scrolls to the last message.
2. **Microphone** next to Send (assistant, SMS chat, Quick booking): browser speech recognition
   (`SpeechRecognition` / `webkitSpeechRecognition`), no paid service. Tap = record (red, pulsing), tap again = stop;
   `continuous`, restarted when the browser stops by itself; words are added to the typed text, words in progress show
   at once; nothing is sent by itself. EN / RU switch, remembered per user on the device (English by default). Hidden
   without browser support; a blocked microphone shows how to allow it (Chrome and the installed app).
3. **Invoice from photos** in the assistant: paperclip, up to 5 photos or screenshots (gallery or camera), shrunk on
   the phone to 1600 px, thumbnails with a remove cross. Sent to `AI_MODEL_ASSISTANT` as images with the text (stored as
   private files; the chat keeps their paths). New tool `create_invoice` (tools version 3): the AI passes name, phone,
   email, address, work lines with amounts and "amounts include tax"; code (`InvoiceDraft`) checks the phone (E.164)
   and amounts (missing → the AI must ask), finds the customer by phone then email, takes the company's default taxes
   (e.g. GST/PST) and calculates taxes and total with `DocumentTotals`; amounts with tax on a company without tax in its
   prices are turned into amounts without tax from the total (the total stays as given). Nothing is stored before a
   button: a preview card (customer, phone, email, address, lines, taxes, total) with **Confirm & send**, **Edit**,
   **Cancel**. Confirm & send (`AssistantInvoice`): customer found or created, invoice on the customer's open job, else a
   job for today (finished visit, Completed); photos saved as invoice attachments (shown on the invoice page); link texted
   from the company number (Automatic SMS mode) and emailed when mail is set up. Edit: same, nothing sent, the invoice
   editor opens. Requests count in `AI_DAILY_LIMIT_PER_COMPANY`; change log "AI assistant".

- **Migration** `2026_11_16_000200_create_invoice_attachments` (new table only; nothing existing changes).
- Tests: `AssistantInvoiceTest` (customer by phone / email, other company never matched, GST/PST with and without tax,
  company with tax in prices, nothing created or sent before Confirm, Cancel, missing phone/amount, Confirm & send to an
  open job with SMS and email, new customer with a Completed job for today, Edit, photos to the AI as images and to the
  attachments, daily limit, max 5 photos), tenant isolation (invoice attachments); browser `zz-assistant-composer`
  (composer on the bottom bar and on the keyboard, photo thumbnails, EN / RU).
- Next: check on a real Android phone in Chrome and in the installed app (keyboard, microphone permission, camera).

# November 16 — Booking saves with any data, two booking buttons, new technician choice

1. **Book customer saves with any data** (`JobRequest` with `quick_booking`): no required field; Finish booking is
   always active and the "To save, add: …" line is gone. No customer chosen = a new one (name and phone optional; a
   phone, when given, must be a real number). Brand and job type fall back to the company's first active brand and
   Repair. The full job form ("⋯", New job) keeps its old rules.
2. **No address**: migration `2026_11_16_000100_allow_bookings_without_address` makes `properties.line1` and `city`
   nullable. A job without an address keeps its customer's empty address (`SaveProperty::empty`), filled later in
   place. `Property::hasAddress()`; `fullAddress()` is "" then. Orange "No address" tag (`NoAddressBadge`) on My Jobs
   cards, in the calendar (day, week, list, details) and on the job page; Navigate and On my way open the address entry;
   the Map leaves such jobs out; the strip and the Open list have a "No address" counter/filter (`JobBacklog::FILTERS`).
3. **No time**: a "No time" chip in When saves the job without a visit; the "Needs scheduling" counter is now "No time".
4. **Job page**: Add address and Paste from message (`jobs.fill-from-message`: fills only empty name, phone, email,
   address and problem).
5. **Confirmation**: the Address line is left out when there is no address (`MessageTemplates::render`); without a phone
   (and email) nothing goes and no error is shown.
6. **AI model number**: only when it looks like one (`QuickBookingParser::modelNumber`: capitals and digits, ≥ 3
   characters, a digit); "YG.Y" is dropped. Website booking bot: name, address and problem optional (phone, date and
   window stay required). The assistant uses the same form.
7. **Two booking buttons** (`BookingButtons`) in "+", My Jobs, Jobs (Open) and the calendar: Quick booking (violet
   gradient, ✨, glow — the only violet in the app; Waiting for parts is now teal, Refunded slate) and Book customer
   (white raised, pen).
8. **Nothing kept after closing**: Quick booking text and the AI result live in memory only (`lib/quick-booking.ts`), no
   sessionStorage/localStorage; ✕, back, save and draft clear them; no "Discard?" prompt; "Back to the text" keeps it.
9. **Technician** (`TechnicianCards`) above When: horizontal raised cards (initials + name), "Me" first with a gold
   ring and a star (default unless My menu = Office → Unassigned), the team by name, Unassigned last; green/red dot =
   free/busy in the chosen window; free windows follow the chosen technician. Hidden in a one-person company, where
   the job goes to that person (`SaveJob`).
10. Tests: `BookingAnyDataTest` (no address, only phone, no data, no time, default technician, one-person company,
    confirmation, map, paste on job page, model filter); browser `zz-quick-booking.spec.ts` (two buttons, text and
    form empty after closing, technician row); older specs updated.

- Next: owner checks the new booking flow on the phone after deploy.

# November 16 — Quick booking understands Russian dictation

1. **Prompt** (`QuickBookingParser`, `AI_MODEL_BOOKING`): every field in English whatever the language (Russian,
   English, mixed); Cyrillic names written in Latin letters ("бобби чан" → Bobby Chan); numbers in words (also mixed with
   digits) become digits; the phone as digits (the app turns it into E.164); letters of model/serial numbers said in
   Russian or English become Latin letters, written as one word in capitals ("уай джи пять ноль два эс" → YG502S);
   Russian appliance words mapped to the app's types (духовка → Oven, плита → Range, …); filler and command words
   ("смотри", "значит", "забронируй", "пиши на английском") never go into fields. The Bobby Chan example is in the prompt.
2. **uncertain_fields**: a new required array in the answer (field names from `QuickBookingParser::FIELDS`); unknown
   names are dropped, a missing list becomes `[]`. The model number is also upper-cased without spaces on the server.
3. **Form**: fields the AI is not sure about are yellow with a raised "Check" tab (amber stays for the other filled
   fields).
4. Tests: `QuickBookingTest` (the Russian example, uncertain_fields filtering and schema, missing list).

- Next: try real dictation on a phone after deploy; "Paste from message" (`BookingTextParser`) still keeps names as written.

# November 16 — Fix: installed app showed "No connection" with the internet working

1. **Service worker** (`resources/pwa/sw.js`, served by Laravel at `/sw.js` with the running version written in, so
   every deploy installs a new worker; `public/sw.js` is gone). Page loads are fetched with `redirect: 'follow'` and
   `cache: 'no-store'` and never cached; a followed redirect (e.g. `/my-jobs` → `/login`) is handed to the browser as a
   redirect to the final address. Server answers (redirects, 4xx, 5xx, maintenance) are shown as is; "No connection"
   only when `navigator.onLine` is false or the request itself failed (a redirect to another site falls back to the
   browser's own handling). On install: `skipWaiting()`; on activation: every older cache is deleted, then
   `clients.claim()`. Registered with `updateViaCache: 'none'`; `/sw.js` is sent with `no-store`.
2. **Try again** on the offline page: `registration.update()`, waits for a new worker if one installs, clears the
   caches, then reloads.
3. **Manifest**: `start_url` `/my-jobs`, `scope` `/` checked: signed out → `/login`; Owner, Admin and Technician → 200.
4. Tests: `ServiceWorkerTest` (version per deploy, headers, update/cleanup code, offline page, start page per role).

- Next: after deploy, phones pick up the new worker on the next app open (or Try again on the offline page).

# November 15 — Fix: AI schemas the API accepts, basic paste parser, saved-customer prompt, Square import message

1. **AI schemas** (`BookingTextParser`, `QuickBookingParser`, `ProblemFinder`): no node combines `enum` with an array
   `type` and no enum contains `null` (the Anthropic API rejected the old `appliance_type`). All text fields are plain
   strings: the AI returns `""` for anything missing and `"unknown"` for an appliance that is not stated; both become
   `null` before the form is filled. Addresses are always objects (empty strings when absent → `null`).
   `AiSchemaNullableEnumTest` walks every schema and tool schema recursively.
2. **`php artisan ai:schema-smoke`**: one real minimal request per AI feature (claude-haiku-5-5, 256 tokens, the feature's
   exact schema/tools), prints OK or the API error. Not run in CI; not logged as AiRequest.
3. **Basic paste parser** (when the AI is down): one-line messages — name = words before the phone, address = text after
   the phone up to the first period when it starts with a house number, problem = the rest.
4. **Phone of a saved customer, other name**: the pasted person is filled in as a new customer and the form shows
   "This phone belongs to saved customer <name>. Use saved customer?" with a button to switch.
5. **/square-import** shows one message: "Square is not available for your company yet." when Square cannot be connected,
   otherwise "Connect Square first." with the Connect Square button (server prop `notice`).

- Next: the owner registers the Square OAuth redirect URL `https://app.doctor-appliance.ca/payment-providers/square/callback`
  and sets `SQUARE_APPLICATION_ID` when Square is to be offered.

# November 15 — Fix: AI schemas with nullable enums, "Import from Square" always shown

1. **AI schemas**: every nullable field with an enum lists `null` in the enum. `appliance_type` in Paste from message
   (`BookingTextParser`) and Quick booking (`QuickBookingParser`) already had it; Find problems, App review
   (Inconvenient) and the assistant tools have no nullable enums. New test `AiSchemaNullableEnumTest` walks every schema
   sent to the AI (both booking parsers, Find problems, App review, assistant tools) and fails on a nullable enum without
   `null`.
2. **"Import from Square"** is always shown in Company settings → Payments. Without a Square connection the import screen
   says "Connect Square first." with a Connect Square button (asks the import permissions too and comes back to the
   import screen); when Square is not available for the company it says so, without the button.

- Next: the owner registers the Square OAuth redirect URL `https://app.doctor-appliance.ca/payment-providers/square/callback`.

# November 15 — Owner's task: Quick booking, AI assistant, Square import, Find problems, App review

Five PRs, each waits for the owner's "ok" (SPEC §7.15).

## PR 1 — Quick booking (done)

1. **One AI service** (`app/Services/AI`): every AI request goes through `AiService` on the Anthropic API (official PHP
   SDK). Each feature always uses its own model, no switching and no fallbacks: `AI_MODEL_BOOKING` (Quick booking,
   Paste from message), `AI_MODEL_ASSISTANT` (assistant, Find problems), `AI_MODEL_REVIEW` (App review). Tools (tool
   use) are passed through for the assistant. Every request is logged in `ai_requests`: company, user, feature, model,
   tokens, cost (USD, prices in `config/ai.php`), time, status. Daily limit per company
   (`AI_DAILY_LIMIT_PER_COMPANY`, company time zone). The key stays on the server.
2. **Quick booking** (Owner and Office): a button on Today and in "+". One big text field (typed, dictated with the
   keyboard microphone, or an SMS pasted) and Parse. The AI returns name, phone (E.164), email, address, unit, buzzer,
   appliance, brand, model, problem, date, arrival window, notes; English values, names and addresses as written;
   "tomorrow" / "on Monday" by the company's time zone; nothing invented. The text is kept on the screen (also after
   an error, and when going back from the form).
3. **The filled form** is the usual Book customer: AI-filled fields are highlighted; a customer found by phone (then
   by name + address) is used and named ("Existing customer found by phone: …"), no duplicate; the address is checked
   with Google Places (the existing suggestions, same browser key) and the result is said; brand and model go to the
   new appliance; the buzzer goes to "Notes for the team" ("Buzzer: 1234"); without a day or window the free windows
   of the next open days are offered ("Now" for today). Only Save / Finish booking stores anything.
4. **Paste from message** now goes through the same service and model (`AI_MODEL_BOOKING`); without a key or over the
   limit it still uses the basic parser. The old `AI_PROVIDER`, `ANTHROPIC_MODEL` and xAI (Grok) settings are gone.

- **Migration** `2026_11_15_000100_create_ai_requests` (new table only, nothing existing changes).
- Tests: AiServiceTest (own model per feature, log with tokens/cost/time, errors and refusals logged, daily limit per
  company, no key, tools), QuickBookingTest (parsing with a faked AI, time zone, empty fields, customer by phone or by name
  and address, other company never found, nothing saved, guest cannot save, AI error and limit messages, Owner/Office
  only, key never in the page), PasteFromMessageTest (booking model), tenant isolation and role permissions; browser
  zz-quick-booking (390 px).
- Next: PR 2 — AI assistant (after the owner's "ok").
- PR 1 merged (#62) after the owner's "ok".

## PR 2 — AI assistant (done)

1. **Assistant** in More (Owner only; Office later, one line in `useAssistant`): a chat laid out like the SMS screen,
   questions typed or dictated with the keyboard microphone, "New chat" in the header. Always `AI_MODEL_ASSISTANT`.
2. **Read-only tools**, every query inside the user's company and visibility: unpaid / overdue invoices (balance, due
   date, days overdue), jobs on a date or period, jobs by group (Need to order parts, Waiting for parts, Overdue, Not
   completed), customer search (name, phone, email, address), customer history (jobs, estimates, invoices, payments),
   estimates waiting for an answer, revenue and payments for a period, free windows on a date.
3. **Actions only with confirmation**: SMS payment reminder for an invoice (Automatic SMS mode), moving a scheduled
   visit to another date / window (the customer is not texted, like dragging), a new booking (the text goes to the
   Quick booking parser on `AI_MODEL_BOOKING` and the same filled form opens; the person saves it). The AI only
   proposes: a "What I will do" card with Confirm and Cancel; nothing runs without Confirm, a double tap cannot run it
   twice. Each confirmed action is in the change log as "AI assistant" (source `ai_assistant`, type "AI assistant").
   There is no tool that deletes anything.
4. **The chat is kept as sent to the AI and only appended to** (system prompt and tools fixed; the current time goes
   with each question), so earlier answers stay valid; a conversation starts over by itself after 120 messages.
5. **New job status "Need to order parts"** (owner's answer): "Part needed" on the technician's finish screen now
   sets it (the old app value `waiting_for_parts` still works the same way); the office presses **Parts ordered** on
   the job page → Waiting for parts. Its own group in the unfinished-jobs bar and filters, pink colour. No migration
   (the status is a string). The demo seeder follows.

- **Migration** `2026_11_15_000200_create_assistant_tables`: new tables `assistant_messages` and `assistant_actions`
  (nothing cascades; nothing existing changes).
- Tests: AssistantTest (Owner only, assistant model, tool loop, append-only history, isolation of every tool,
  nothing without Confirm, Cancel, confirmed reminder / move / booking, change log as AI assistant, another person's
  or company's action refused, no delete tool), JobStatusTest / MyJobsCardTest / JobLifecycleTest (Need to order
  parts), tenant isolation, role permissions; browser zz-assistant (390 px).
- Next: PR 3 — import customers and invoice history from Square (after the owner's "ok").
- PR 2 merged (#63) after the owner's "ok".

## PR 3 — Import customers and invoice history from Square (done)

1. **Import from Square** (Owner only): a button next to the connected Square account in Settings → Payments opens
   the import screen. It uses the connected account; when the token lacks reading customers / invoices (checked with
   Square's token status), "Allow access in Square" asks for them (`payments.square.import_scopes`) and comes back to
   the import. No AI.
2. **Customers**: every Square customer with first and last name, company, phone (E.164), email, address, notes and
   Square customer id. Duplicates by Square id, then phone, then email.
3. **Check before import**: new customers, matches, already imported, without phone and email; each match has Merge /
   Skip / Create new and there is "Merge all". Nothing is written before **Import**. Merge only fills what the
   existing customer lacks (name parts, notes, another phone / email / address) and never overwrites.
4. **Invoice history**: every invoice of every location (drafts left out) with number, date, status, lines, totals,
   taxes, payments and payment method, linked to the customer. Kept in their own read-only table (`square_invoices`,
   "Imported from Square"): they have no job, cannot be edited, are not in the tax reserve or the app's invoice
   lists, and show on the customer card ("Invoices imported from Square") and to the assistant.
5. **Background with progress**: reading and importing run in the queue; the screen shows the progress. A repeated
   import brings only new and changed customers and invoices (by Square id and Square's update time). Imported
   customers get nothing: no SMS, no email.
6. **Undo this import**: the customers it created (with their addresses and imported invoices) go to Deleted items
   for 30 days, and what a merge added to existing customers is taken back. Restoring a customer brings its imported
   invoices back. Each import and undo is in the change log ("Square import": who, when, how many customers and
   invoices).

- **Migration** `2026_11_15_000300_create_square_import_tables`: new tables `square_imports`,
  `square_import_customers`, `square_invoices`; new nullable columns `customers.square_customer_id`,
  `square_import_id`, `square_updated_at`. Nothing existing changes.
- Square: the app must be allowed `CUSTOMERS_READ` and `INVOICES_READ` in the Square Developer dashboard (OAuth
  permissions of the application); the Owner presses "Allow access in Square" once.
- Tests: SquareImportTest (faked Square: duplicates by phone and email, merge, skip / create new, repeated import
  without duplicates, tax reserve unchanged, nothing sent, Undo to Deleted items and restore, missing permissions
  asked for, Owner only, other company refused), tenant isolation; browser zz-square-import (390 px).
- Next: PR 4 — Find problems (after the owner's "ok").
- PR 3 merged (#64). The owner said "always ok": from now on PRs are merged when CI is green, without asking.

## PR 4 — Find problems (done)

1. **"Find problems"** button on the Assistant screen (Owner only); the same check runs when the owner asks the
   assistant "what needs fixing" (tool `find_problems`). Only on the button or the question: no schedule, no
   background analysis.
2. **Collected by code** (`ProblemCollector`, no AI), inside the company: overdue invoices; jobs in Need to order
   parts / Waiting for parts longer than the company's limit (default 7 days, from the status history); estimates
   without an answer longer than the limit (default 3 days); open jobs whose visit window has passed; technician
   overlaps in the next 14 days; customers without a phone or an address; possible duplicates (same phone or email).
   Technical, last 7 days: texts not sent (this company); for a platform administrator only (they can hold other
   companies' data): Laravel log errors grouped by message, Square errors from the log, failed queue jobs, failed
   backups. The two limits are company settings (Settings → numbering block: "Parts waiting too long after",
   "Estimate without an answer after").
3. **One request to `AI_MODEL_ASSISTANT`** with the findings: problems by importance (Urgent / This week / Later),
   why (with the numbers) and what to do; business problems link to the job, customer, invoice or estimate (only
   records that were found, the AI cannot invent a link); technical problems carry a ready task for Claude Code in
   one block with Copy. "No problems found" without asking the AI when nothing was found. The AI fixes nothing.
   Each run is kept (`problem_reports`) and shown as a card in the chat.
4. A new set of assistant tools starts a new conversation by itself (`tools_version`), so earlier conversations stay
   valid for the AI.

- **Migration** `2026_11_15_000400_add_problem_checks`: `companies.parts_stale_days` (7), `estimate_stale_days` (3),
  table `problem_reports`, `assistant_messages.tools_version`, `assistant_actions.after_message_id` (the card's place
  in the chat). Nothing existing changes.
- Tests: FindProblemsTest (each check, company limits, technical checks and who sees them, isolation, one request on
  the assistant model, links only to found records, Claude Code task, nothing found without AI, the assistant's
  question, Owner only, no schedule), tenant isolation; browser zz-assistant (Find problems button).
- Next: PR 5 — App review.

## PR 5 — App review (done)

1. **Action log** (`usage_events`), every role: screens opened and time on them, button taps (their `data-test`
   key), forms started / saved / abandoned, "back" (browser back and ←), searches found / not found (customer search,
   Book customer phone and name lookup), errors seen (validation, server, network, error toasts). Main flows with
   time and taps from start to end: booking, quick booking, estimate, invoice created and sent, customer search,
   moving a booking. No customer data: only the event kind, the page name (e.g. `jobs/show`), a short key, numbers
   (ms, taps), the role and time; the server drops anything that is not a short key (no spaces, no "@", no runs of
   3+ digits) and keeps only known flags. Sent in batches every 15 s / when the app is hidden and written by a queued
   job, so the app never waits. Kept 90 days (`usage:prune`, daily; it only deletes).
2. **Inconvenient** in More (every role): a text field (the keyboard microphone works) and Send; stored with the
   screen and the person's last 20 actions (`inconvenience_reports`).
3. **App review** on the Assistant screen (Owner only, its own gate `runAppReview`): period since the last review
   (default), 1, 3, 7 or 30 days, only on the button — no schedule, no background analysis. The code builds the summary
   (flows: average and worst time and taps; abandoned forms; frequent "back"; failed searches; errors; slow screens;
   every Inconvenient note) and sends it with the earlier suggestions and their statuses to `AI_MODEL_REVIEW` in one
   request. The answer (in Russian): what is inconvenient and why with the numbers, what to fix by importance, and a
   task for Claude Code in one block to copy (plain Russian headings, direct orders). The AI changes nothing.
4. **History**: every review is kept (date, period, text, cost); each suggestion has Done / Not needed / Later; a
   screen lists past reviews.

- **Migration** `2026_11_15_000500_create_app_review_tables`: new tables `usage_events`, `inconvenience_reports`,
  `app_reviews`, `app_review_suggestions`.
- Scheduler: new `usage:prune` daily at 04:41 (the existing `schedule:run` cron runs it).
- Tests: AppReviewTest (no customer data in the log, Inconvenient keeps the screen and last 20 actions, 90 days,
  review model, summary numbers, earlier statuses sent, periods, statuses, Owner only, no schedule), tenant
  isolation, role permissions; browser zz-app-review (390 px).
- Next: the owner's tasks are done; nothing left from the November 15 task.

# October 24 — Owner's task: Map tab, route, estimates, app update

1. **Map tab** in the bottom bar for every role and menu (Field: Today · Calendar · Map · Invoices; Office: Today ·
   Calendar · Map · Jobs; technician: Today · Map · Mileage, My expenses moved to More and its group opens by
   itself). The bar had 4 items, so Invoices stayed. The calendar keeps its Map view; More has no Map item.
2. **What the map shows** (`/map`): the chosen day's jobs (today by default, ‹ › and a date picker), pins numbered
   in each person's order and coloured by job status, a technician filter for the office. A technician sees only
   visits assigned to them.
3. **Pin card**: customer, address, arrival window, technician, status; Navigate, Call (occupant, else customer),
   Open job. Owner / Office: "Move to another technician" (the existing transfer).
4. **Route**: Route draws the day (by road when Google Directions answers, otherwise straight lines) with driving
   time and km/mi; Optimize suggests a better order that keeps the arrival windows (every order up to 8 stops,
   step-by-step improvement above; started jobs stay first) and says how much time it saves; Apply saves the order
   (`job_visits.route_position`), and the calendar and My Jobs follow it; Open in Google Maps sends the day's route
   (split in parts of 4 stops on a phone). Road times come from Google Distance Matrix when the key allows,
   otherwise they are estimated from coordinates (marked "Approximate"). Moving a visit to another time or person
   clears its saved position.
5. **Good / Better / Best**: the last mentions are gone from the code (model, revise, save, print). The unused
   `estimate_items.option_name` column stays: dropping it removes data and needs the owner's approval
   (database/approved-destructive-migrations.php). "Mark approved" now always recalculates the total.
6. Checked: online estimate approval is Approve (with signature) / Decline only, the office has "Mark approved" —
   already there, a test now pins it. Square-style receipt, sent only by "Send receipt" — already there. "Now" first
   when booking for today, started windows hidden — already in Book customer; added to the full job form.
   My expenses — own entries only already; now without taxes (amount paid only; taxes the office split off stay).
7. **App update**: "New version available · Update" after a deploy, checked on opening, on returning to the app and
   every 30 minutes (`GET /app-version`); the version is the deploy commit (`storage/app/release`, written by
   deploy.sh) plus the built assets. Update refreshes the service worker and reloads. While a form or sheet with
   typed changes is open the banner waits.
8. Everything works in the installed app (same pages, no new service worker rules).

- Fix found by CI: `/app-version` and the route planning have their own rate limits (a plain `throttle:N,1` shares
  one counter per person across routes, so frequent version checks used up "Paste from message").

- **Migration** `2026_10_31_000100_add_route_position_to_job_visits` (nullable column, nothing changes for existing
  visits).
- Tests: DayMapTest (technician sees only own jobs, office filter, Apply order, calendar/My Jobs follow, isolation,
  move to another technician, plan and planner), AppVersionTest, BusinessExpenseTest (My expenses without taxes),
  OnlineEstimateApprovalTest (no Good / Better / Best, Approve / Decline only, Mark approved), RoleAccessTest;
  browser zz-map-update (Map tab, card, technician, update banner waits for a form), navigation.
- Next: PR 3 — estimates, company locations and logo, the job report, who gets what.

# October 24 — Owner's update: job page editing, Costs & profit, keyboard, More menu

- **Costs & profit** on the job page: only the Owner, only on a closed job.
- **"+" → Expense → Job** (optional): an expense for a job counts in that job's Costs and profit (listed there, opens
  the expense) and no longer in the company overhead of the profit report. Only jobs the person may see can be
  chosen. Migration: `business_expenses.service_job_id` (nullable, existing expenses stay overhead).
- **Job page editing:** the Schedule block and "Change address" are gone. A pencil on the customer card opens one
  sheet: customer name, address (another address of the customer or a new one), date, arrival window, technician,
  then Save. "Notify client" at the bottom, off by default: ticked, the updated confirmation goes after Save;
  unticked, nothing is sent. The "Notify client?" Yes / No question is removed everywhere; the calendar's visit
  sheet has the same box, and dragging a visit on the calendar never texts. The customer card shows the day once:
  "Tue, Oct 20 · 3:00–5:00 p.m.".
- **Keyboard:** every bottom sheet rides above the phone keyboard and scrolls the field being typed in into view.
- **More menu** scrolls to its last item (profile, notifications, log out were squeezed to nothing). Hints under
  the switch: Field "Today · Calendar · Invoices", Office "Today · Calendar · Jobs".
- Tests: JobEditSheetTest (sheet, Notify client, address, validation, tenant isolation, Costs visibility, expense
  for a job), BookingDraftTest (Notify client box), browser zz-job-edit-sheet (sheet, day once, keyboard, More,
  expense Job field), job-without-visits.
- "Remove time" (a booked time not started yet) moved from the removed Schedule block to the bottom of the sheet.

# October 24 — Fix after the 7ecb0de deploy check: badges cut off on job cards

- My Jobs (and every list with job cards): the top row (arrival window, status, Overdue) now wraps to a second line
  on a narrow phone instead of running past the card's right edge. Found by Grok at 390 px.
- No migrations.
- Tests: browser zz-plus-draft-tasks (every badge stays inside its card at 390 px).

# October 24 — Fixes after the a46f263 deploy check

- A text waiting for the end of quiet hours no longer goes out when its job or customer was deleted meanwhile: it
  is marked "Not sent: the job or the customer was deleted" (restoring does not send it). Found by Grok: the queued
  booking confirmation of the deleted TEST job #1012.
- Job page → Notes: "Delete note" moved to its own line on the left, under the author and time, so the round "+"
  never covers it; phones get extra room at the bottom of every page to scroll the last row clear of the "+".
- No migrations.
- Tests: SmsTest (job or customer deleted while a text waits), browser zz-plus-draft-tasks (Delete note not under "+").
- Open: the time in the job's main block opens the technician choice; the time is changed with the pencil on the
  Schedule card (owner to decide if a tap on the time should edit it).

# October 24 — Owner's task: the "+" button, finishing a booking, the Messages tab, Overdue

1. **"+" button**: Book left the bottom bar (Field and Office) and the car button left My Jobs. A round, volumetric
   "+" with the blue glow sits above the bottom bar on every screen (hidden on screens with pinned actions, like the
   bar). It opens, from the bottom up: **Job** (Book customer, on the calendar's day), **Expense** (new expense; a
   technician's lands in My expenses), **Trip** (the mileage form: from, to, km; Mileage → "…" keeps the trip with
   Navigate) and **Task**.
2. **Tasks**: title, date, a time or all day, note, for me or (Owner/Admin) a teammate, reminder (none, at the start,
   15 min, 1 h, 1 day; all day counts from 8:00). Shown in pink in the calendar (day and week, whose task it is) and on
   My Jobs (own tasks), ticked done in one tap, edited and deleted in the same sheet. The reminder goes once by push,
   email (when delivery is on) and the bell (`tasks:send-reminders`, every minute).
3. **Finishing a booking**: Book customer ends with **Save as draft** and **Finish booking**. Finish booking saves the
   job and sends the confirmation by itself by the SMS mode: Automatic — a text from the company number; From
   technician's phone — "Text from my phone" opens the messages app with the text; a text that cannot go (no phone,
   opted out, no SMS account) is emailed when there is an address; Off — nothing. The "Booked #…" sheet says how it
   went. Save as draft → status **Draft** (orange, "Draft" chip in My Jobs, the calendar and the Jobs list), a
   **Drafts** counter in the unfinished-jobs bar, an orange "Booking not finished" strip with Finish booking on the job
   page (→ Scheduled + the confirmation). A finished booking whose day or window changes (edit, drag, a new time) asks
   **"Notify client?"** (Yes / No). "Send booking confirmation" left the job page; its "…" has **Resend
   confirmation** for finished bookings.
4. **Messages tab**: the job page's tabs are Job · Notes · Messages · Files · History. Messages has the texts, their
   statuses, Send SMS and Open chat. Notes has About the customer (editable) and the team's notes on the job (author
   and time; the author or the office deletes one).
5. **Overdue**: only after the arrival window ends — every place already compared with the window's end; a test now
   pins it (inside the window: Scheduled; a minute after: Overdue).

- **Migration** `2026_10_29_000100_create_tasks_and_job_notes`: new tables `tasks` and `job_notes` (nothing cascades,
  soft deletes). No changes to existing data. Job status `booking_draft` needs no migration (a string column).
- Scheduler: new `tasks:send-reminders` every minute (the existing `schedule:run` cron runs it).
- Tests: BookingDraftTest, BookingConfirmationTest (auto channel, email fallback, Off), TaskTest, JobNotesTest,
  JobBacklogTest (Overdue after the window), tenant isolation for tasks and job notes; browser spec
  zz-plus-draft-tasks (390 px) and updated navigation / booking / job page specs.
- Next: PR 3 — estimates, company locations and logo, the job report, who gets what.

# October 24 — Fix after the 8cb60d8 deploy check: arrival window one hour early in texts

The booking confirmation said "Arrival window: 12:00 p.m. - 2:00 p.m." for a 1:00–3:00 p.m. visit on Dec 22. PHP's
time zone database knows that British Columbia keeps daylight time from November 2026; the server's ICU (intl) data
is older and still moved Vancouver back to UTC−8. Texts, print-outs and strict-arrival reminders let ICU convert the
time zone, so they were an hour early; the chips and the job page (Carbon) were right.

- New `App\Support\Locale\LocalTime`: Carbon works out the wall-clock time, ICU only spells it in the regional
  format. Used by message placeholders (`{visit_date}`, `{arrival_window}`), estimate/invoice print dates, strict
  arrival reminders and the "Booked …" sheet.
- No migrations.
- Tests: LocalTimeTest (hour and date follow PHP in summer, winter, past midnight UTC and other zones).
- Next: PR 3 — estimates, company locations and logo, the job report, who gets what.

# October 24 — Owner's update, PR 2: job page, technician, Solo / Team, Transfer, Field / Office

Sections 1, 2, 3, 4 and 17 of the owner's task of October 24.

1. **Job page**: a main block at the top — status, customer, job address, the day and arrival window, the technician
   line, the gate code and access notes, then four buttons of one size: Navigate (light blue, to the job address),
   Call (green), Text (white), On my way (white). Call and Text go to the occupant when the address has one,
   otherwise to the customer; "Call the customer: name" is a small link under them. Start / Complete (and Waiting
   for parts) sit in the main block; the bottom bar keeps payment and invoices. Change address and Send booking
   confirmation are links in the block.
2. **Instructions** for the technician right under the main block, always shown: the office writes them (saved by
   themselves, `PUT jobs/{job}/instructions`, the job's `notes`), the technician reads them.
3. **Tabs** Job (problem, bring list, appliances, Work done, schedule, estimates and invoices, signature) / Notes (the
   job's texts) / Files (photos) / History (status history, details, change log), by a tap or a swipe.
4. **Technician**: "Technician: name" under the customer; a tap (also on "Not assigned") opens the list with each
   person's load that day ("2 jobs, free" / "busy 11–1") — kept from October 19.
5. **Solo / Team**: the first row of More → Settings, for the Owner only (`PUT company/work-mode`). Solo hides the
   technician choice, Transfer (calendar and Team) and the Team section (menu and settings); switching to Solo gives
   open unassigned visits to the Owner. Companies with more than one active member are Team (data migration of
   October 19); a new company starts as Solo (preselected at registration).
6. **Transfer**: in the calendar day lanes and on a Team card — tick one or more jobs, Move to…, pick the person with
   their load; the rest can go to someone else one by one (kept from October 19, hidden in Solo).
7. **Field / Office**: the menu now changes with the switch. Field: Today · Calendar · Book · Invoices, More has
   customers, map, invoices, mileage, expenses and the company settings. Office: Today · Calendar · Book · Jobs,
   More has the Jobs list, reports, expenses & taxes, team and every company page.

- No migrations.
- Tests: WorkModeTest (Owner-only switch, Solo gives visits to the Owner), JobPageFeedbackTest (instructions: office
  writes, technician reads, other company refused); browser specs for the job page at 380 px, Field / Office menu.
- Next: PR 3 — estimates, company locations and logo, the job report, who gets what.

# October 24 — Owner's update, PR 1: booking, customer, addresses, occupant

Sections 5 and 6 of the owner's task of October 24.

1. **Book customer**: "Pick date" opens a month calendar in the page under the day chips (never a pop-up over
   them). The customer is the one who pays: first and last name, phone, email. The job address is required, with
   suggestions; a customer from the book picks one of their addresses or "+ New address" (saved to the customer).
   The switch "Not at the customer's address / someone else lives there" opens the occupant's name and phone, an
   access note and the payer's billing address. The occupant is saved with the address and filled in by itself the
   next time that address is booked (switching it off clears it).
2. **Paste from message**: any text (SMS, email, call notes) fills the form — customer, occupant, phones, email,
   address, appliance, problem — for the person to check. A phone already in the book brings that customer. The AI
   provider is set in `.env` for now (`AI_PROVIDER=anthropic|xai`, `ANTHROPIC_API_KEY` / `XAI_API_KEY`; Claude via
   the official PHP SDK, `claude-opus-5-5`, structured outputs); without one, or if it fails, a basic parser reads
   phones, email, a street address and the appliance. Settings → AI per company comes in PR 5.
3. **Send Booking Confirmation** (Email or SMS): opens right after a booking is saved ("Booked #1005 · Tomorrow 9–11",
   Open job, the text, Email / SMS — one sheet instead of the toast), and on the job page (⋯ menu). It goes to the
   customer (the payer), never the occupant. New template "Booking confirmation" (Settings → Messaging) with the
   new `{address}` placeholder. From technician's phone the SMS opens the phone's messages app.
4. **Customer card**: a main block (name, balance, Call, Text) and tabs Client / Work / Notes / Files, switched by a
   tap or a swipe left / right (`SwipeTabs`, also for the job page in PR 2). Client: phones, emails, billing address,
   the properties with their occupant, add / edit / delete. Work: totals, New job, job history, estimates and
   invoices, messages. Notes: "About the customer" edited in place, notes of the jobs. Files: photos of the jobs.
5. **Customer form**: email (already there) and the billing address.
6. **Addresses**: jobs, estimates, invoices and appliances on an empty address move to the customer's **primary**
   address (before: only when the customer had exactly one); empty addresses left without jobs go to the trash.

- Migration `2026_10_28_000100_add_billing_address_and_relink_empty_addresses`: adds `customers.billing_*` columns and
  moves records off empty addresses (soft delete only, nothing removed). Back up before deploying.
- Occupant uses the existing `properties.site_contact_name` / `site_contact_phone` / `access_notes` (no new table).
- Tests: BookingOccupantTest, PasteFromMessageTest, BookingConfirmationTest, CustomerCardTest, NoEmptyAddressTest
  (primary address); browser `zy-booking-customer.spec.ts` at 380 px (calendar under the days, paste, occupant,
  confirmation, customer tabs and swipes); older specs updated for the tabs and the sheet.
- Next: PR 2 — job page, technician, Solo / Team, Transfer, Field / Office.

# October 18 — Live check of PR #46: SMS confirmation, pinned Save in platform admin

- "Send by SMS" on an estimate or invoice (Automatic mode) now asks first: "Send Invoice INV-1 by SMS?" with the
  number and the exact text; Send / Don't send. In technician's-phone mode the messages app is the confirmation, so
  nothing extra is asked. The Google Review prompt still follows a text that really went out.
- Platform → company: Save is outside the form, so it stays pinned at the bottom of the window over the whole page.
- Test: `tests/browser/money-screens.spec.ts` (Don't send sends nothing).
- Live check: the long document link now wraps inside the SMS dialog (no sideways scroll, Send fully visible);
  the test checks the dialog never scrolls sideways.

# October 18 — Leftovers of phase 11: Google review default, platform admin, profile

1. **"Default for <brand>" on Google review locations** (UX-REDESIGN §12.7, SPEC §8): a tick on each location with a
   brand (or on every location when the company has one brand) makes it that brand's preselected location in review
   requests; one per brand, unticking clears it. Stored in the existing `brands.google_profile_id` (no migration);
   the brand form keeps its own picker.
2. **Platform admin** (§12.11): the plan is chosen from Solo / Team / Pro (SPEC §11.2; names only, prices stay with
   the billing module) — a plan name saved before the list exists stays until it is changed; Support access is in
   the member row's "⋯"; Save is pinned; dates in one format (date and short time, the company's time zone).
3. **My profile and Security** (§12.9): already in the common shell; Confirm password reads "Confirm your password
   to continue" with Confirm and Cancel (no dead end) — checked, nothing to change.

- No migrations.
- Tests: ReviewRequestTest (default per brand, one-brand company, unticking), SuperAdminPanelTest (plan list, older
  plan name kept).
- The UX redesign plan (§16.1) is complete.

# October 18 — Desktop fixes, round 2 (live check of PR #44)

1. **The header no longer slides under the unfinished-jobs strip**: both were sticky at the top of the window, so
   the strip covered most of the header while scrolling. The header now sticks just below the strip.
2. **The job's right column keeps its top in view to the very end of the page**: the action bar (On my way / Start
   job) sits after the columns on a computer and pushed the column up near the bottom. The strip, the header and
   the action bar publish their heights (`--app-bar-h`, `--app-header-h`, `--app-action-bar-h`); side columns and
   table headers stick at `--app-sticky-top` and the side columns fit between the header and the action bar.
3. **The whole column-title cell sorts a table**, not only the title text.

- No migrations. Tests: browser desktop.spec (short window scrolled to the bottom; a click beside the title sorts).

# October 18 — Desktop fixes after the live check of phase 12

1. **Jobs table sorts by every useful column** on the All tab: #, Status (in workflow order), Date / window,
   Customer and Total (invoiced, void invoices left out; only for people who see invoices); a second click turns
   the order around (?sort=&dir=). Address, appliance and technician stay unsorted.
2. **Kept-in-view parts sit below the app header**: the job page's right column, the invoice / estimate side column
   and table headers used to stick 16 px from the top of the window, under the sticky header (about 60–120 px of
   them hidden). The header now reports its height (`--app-header-h`) and they stick just below it; a side column
   taller than the window scrolls on its own. Table headers stick again (the table no longer scrolls sideways).

- No migrations.
- Tests: JobTest (sorting both ways, totals without void invoices); browser desktop.spec (column below the header,
  Status and Customer sorting).

# October 18 — UX redesign, phase 13: final pass on texts, accessibility, speed

UX-REDESIGN.md §14–15. This closes the redesign plan (§16.1, phases 1–13).

1. **Accessibility check in the test suite**: `tests/browser/accessibility.spec.ts` runs axe (WCAG 2.1 A/AA) on 20
   screens on a phone and a computer: My Jobs, Jobs, Job page, Book customer, Calendar, Customers, Customer, Invoices,
   Invoice, Reports, Settings, Messages, Expenses & taxes, Business expenses, Tax reserve, Cash, Mileage, Team,
   Profile and the customer link page. All pass.
2. **Contrast**: the link blue is darker (#055bd6, at least 4.5:1 on the light blue backgrounds); the menu section
   titles and the profile initials pass 4.5:1.
3. **Choice chips** (date, arrival window, technician, trip type, "no visit yet") are proper radios (no
   `aria-pressed` on `role="radio"`); the selected style follows `aria-checked`.
4. **Less motion**: people who ask the system for reduced motion get no animations or transitions.
5. **Speed**: appliance pictures and avatars are WebP (about 940 KB → 100 KB; the PNGs stay for old links); avatars
   and brand logos load lazily; a job card starts loading the job page on hover or press (5 s cache).
6. **Texts**: counters in the platform admin use plural forms ("1 company", "1 brand", "1 active member"); the invite
   email says "1 minute" / "60 minutes"; the platform company search is live (no Search button); numeric keyboard on
   the booking-bot fields.

- No migrations.
- Next: what is left from earlier phases (profile and security §12.9, platform admin polish §12.11, "Default for brand" on
  Google review locations) and the owner's walkthrough of the redesign.

# October 18 — UX redesign, phase 12: desktop layouts

UX-REDESIGN.md §13 (from 1024 px).

1. **Tables** for Jobs (# · Status · Date / window · Customer · Address · Appliance · Technician · Total), Customers
   (Name · Type · Phone · Address · Jobs · Owes · Last job) and Invoices (# · Customer · Issued · Due · Total · Balance ·
   Status): the header stays at the top, a tap on a column title sorts on the server (?sort=&dir=, whitelisted
   columns), the whole row opens the record; lists use the full width up to 1440 px. Phones keep the card lists.
   Jobs sort by # or date on the All tab (the Open tab keeps its urgency order).
2. **Job page**: two columns — the customer, problem, appliances, photos and Work done on the left; status, money,
   the schedule and Activity on the right, kept in view while scrolling. On a phone the order is unchanged.
3. **Invoice / estimate**: the document as an 800 px sheet on the left, payments and history in a 320 px column.
4. **Keys**: N — Book customer, / — the screen's search, T — today in the calendar (not while typing).

- No migrations. New fields in lists: customers' jobs count and last job; a job row's invoiced total (only for people
  who can see invoices).
- Tests: invoice and customer sorting (MoneyScreensTest, CustomerDossierTest); browser desktop.spec (tables, two
  columns, keys) and specs updated for the tables.
- Next: phase 13 — final pass on texts, accessibility, speed (§14–15).

# October 18 — UX redesign, phase 11: settings, sign-in; checklists removed

UX-REDESIGN.md §12 and §20.

1. **Checklists removed** (§20, the owner's decision): the job-page section (already gone in phase 6), Company →
   Checklists, the hub item, the default checklists per business type, the code, routes and SPEC mentions.
   Migration `2026_10_26_000100_drop_checklists` drops `checklist_templates` and `job_checklist_items` with their
   data (approved by the owner on October 16; listed in database/approved-destructive-migrations.php). Back up first.
   The price book and Google reviews keep their access (Owner and Admin) through a `manageCatalog` gate.
2. **Company settings hub** (§12.1): a list of short pages — Company & region, Invoices & estimates, Business hours &
   scheduling, Jobs, Warranty, Mileage, Payments — each row with what is set now ("Canada · Vancouver · CAD",
   "Due on receipt · next INV-2", "Mon–Fri 8–5", "Diagnostic fee: none", "30 days / 90 days", "km · rate not set",
   "Manual only"), then Taxes, Services, Messaging, Google reviews, Brands, Team with a short status. Each page shows
   "Unsaved changes · Discard · Save" only after a change and asks before leaving with changes.
3. **Taxes** (§12.3): what each tax applies to (Labour · Part · Material), Default as a chip, Edit / Delete under ⋯.
4. **Price book** (§12.4): search, type chips with counts, "Price not set" in grey.
5. **Messaging** (§12.6): the SMS mode as three cards with what happens; quiet hours only in Automatic; each
   template folds open, with placeholder chips that insert at the cursor, a preview on sample details in the
   company's format, and the character and SMS-part count.
6. **Google reviews** (§12.7): labelled fields, "Test link", the rules behind (i).
7. **Brands** (§12.8): the logo, or initials on the brand colour, and a colour dot.
8. **Sign-in** (§12.10): email fields use autocomplete=username.
9. **Fixes reported by Grok Bot**: `app:reset-password --generate` now makes a password the production rules accept
   (mixed case, number, symbol); the visit length field takes any 5-minute value (60 was refused).

- Not done in this phase: the platform admin polish (§12.11, low priority) and "Default for brand" on Google review
  locations.
- Tests: the settings hub and section saving (CompanySettingsTest), checklist routes gone (FieldWorkTest), tenant
  isolation list, generated password rules (ResetPasswordCommandTest); browser specs updated.
- Next: phase 12 — desktop layouts (§13).

# October 16 — UX redesign, phase 10: reports, expenses, cash, mileage, tax reserve

UX-REDESIGN.md §11, §17 and the content of §23. Migration approved by the owner on October 15.

1. **Tax reserve** (§17): Expenses & taxes → Tax reserve (Owner only). Settings: on/off, income and dividend tax %
   (default 21), take off the recoverable sales tax paid on expenses, count by invoices paid (default) or issued,
   reminder day (1–28). The month card "Move to the tax account for September": each sales tax by its name (no tax
   names or countries in the code), income tax = rate × net profit as in Reports (0 on a loss), total; Mark transfer
   (amount, date, note); earlier months still short; the transfers; CSV by month (also under "For the bookkeeper").
   Paid basis: each payment carries its share of the invoice's taxes; refunds take theirs back; void payments do not
   count. Reminder: `tax-reserve:remind` hourly, from 9:00 on the chosen day, once a month, push + bell to Owners.
2. **Reports** (§11.1): Day · Week · Month · Year · Custom with ‹ ›, applies at once (no Show button); From / To only
   in Custom. Four figures: Revenue · invoices issued ("Based on 1 invoice issued Oct 1–9"), Profit · jobs closed with
   margin ("Based on 0 jobs closed Oct 1–9"), Average invoice, Estimate conversion. Sections that open on tap:
   Profit breakdown, By brand, By technician, By job type, By lead source, By appliance type, Warranty callbacks,
   No-charge jobs, For the bookkeeper. Rows read "Doctor Appliance — 1 invoice · $95.00 · avg $95.00"; methods behind
   (i); empty figures say "No data for this period". Calculations unchanged.
3. **Business expenses** (§11.2): the same period control; Category / Employee / Search in a "Filters (N)" sheet with
   active filters as chips with ✕; Export CSV under ⋯; "+" as a FAB; Expenses by employee folded (Owner/Admin).
   No grand total (SPEC). New expense: receipt first, the last 3 categories as chips, the price hint under Price,
   "Save · Total $X" pinned at the bottom.
4. **Cash on hand** (§11.3): one row per person with initials, the amount large, Record deposit only when there is
   cash to hand in; the hint behind (i).
5. **Mileage** (§11.4): the person chips from phase 4 already cover it.

- Migration `2026_10_25_000100_add_tax_reserve`: six `companies.tax_reserve_*` columns and the
  `tax_reserve_transfers` table (no cascading deletes). Nothing removed.
- Tests: TaxReserveTest (paid basis, refunds, issued basis with expense tax, transfers and months short, CSV, Owner
  only and tenant isolation, reminder once); tenant isolation list; browser profit.spec and updated expense scenario.
- Next: phase 11 — settings, sign-in, admin (§12) with the rest of §20 (checklists).

# October 15 — UX redesign, phase 9b: Good / Better / Best on estimates

SPEC §7.5, UX-REDESIGN §10.4, §21.2. Migration approved by the owner on October 15.

1. **Migration** `2026_10_24_000100_add_option_name_to_estimate_items`: `estimate_items.option_name` (nullable:
   good / better / best). Existing lines keep no option; nothing is removed.
2. **Estimate form**: each line has an "Options" chip row (All options · Good · Better · Best); a Good/Better/Best
   switch above the totals shows the total of each option (the shown one is saved as the chosen one).
3. **Estimate page**: one card per option with its total and "Chosen"; the lines follow the card; Mark approved
   approves the option shown.
4. **Customer's online page**: option cards with live totals; Approve requires a choice; the estimate total, deposit,
   PDF and the invoice (Create invoice, New invoice from the approved estimate) take only the chosen option's lines.
5. PDF: each option line is tagged, with a line "Options: Good $150 · Better $250 (Chosen) · Best $950".

- Tests: option totals, online choice and the invoice lines, Mark approved with an option (OnlineEstimateApprovalTest).
- Next: phase 10 — reports, expenses, cash, mileage (§11) with §17 (tax reserve, migrations approved) and §23.

# October 15 — UX redesign, phase 9: invoices, estimates, payments, inbox

UX-REDESIGN.md §10 with §18, §19, §21 and §26.

1. **Invoices** (§10.1): Outstanding and Overdue (red) totals on top, chips Outstanding · Overdue · Paid · All, live
   search, + in the header; rows "INV-12 Jane Cooper / Oct 8 · due Nov 7" with the amount owed and one badge (Paid,
   Due in 5 days, Due today, Overdue 3 days); empty states "No outstanding invoices." with [Show all invoices]. There
   are no draft invoices in the product, so there is no Drafts chip.
2. **Invoice and estimate page** (§10.2, §10.4): status in large type on top ("Paid · $106.40", "Due Nov 8 ·
   $106.40", "Overdue 3 days · $X"), sent/viewed under it; PDF is an icon in the header; "Send ▾" (Email, SMS, Copy
   link) replaces the three buttons. Invoice: Take payment is the main button (a sheet with the provider's QR/link and
   Mark as paid when a provider is connected, otherwise Mark as paid directly); Edit (with the "This invoice is paid"
   warning), Refund and Void are under ⋯. Estimate by stage: Draft → Send ▾ + Edit; Sent (draft with sent_at, no new
   status) → Mark approved + Mark declined; Approved → Create invoice; Declined → Invoice diagnosis only (when a
   diagnostic fee is set); Delete, Revise, Send again under ⋯. "Copy link" makes the customer link on first use.
3. **New invoice** (§10.3, §21.2): the short warning "This job already has INV-1 (Paid). You are creating a second
   invoice." with links; a job with an approved estimate opens with its lines (saving links the estimate and marks
   it invoiced, a deposit counts towards the invoice, as with Create invoice); Add item has "From estimate EST-1
   (N lines)"; due date "Due Nov 8 (Net 30)"; Subtotal/Taxes pinned above Save; "Add at least one item" only after
   Save.
4. **Estimate decisions** (§21.1): when a customer approves or declines online, everyone in the company (owners,
   admins, technicians, collectors; not subcontractors) gets a push and a line in the bell list; owners/admins keep
   the email.
5. **Review request** (§18): the dialog shows the Review request text filled in for the customer, editable for this
   customer only; Send / Don't send; the review link goes back at the end if removed; the text is saved in the job's
   messages.
6. **Receipt email** (§19): "Send receipt" on a paid invoice (never automatic): brand banner with the logo on the
   brand colour, amount and "Paid", date and how it was paid, lines, taxes, total, brand contacts, "View receipt
   online", "Download PDF" and the PDF attached; one 600 px column of tables for Gmail/Outlook/Apple Mail.
7. **SMS Inbox and chat** (§10.5, §26): the list is its own screen (live search, Unread only chip, empty state by
   SMS mode with a Messaging settings link for the Owner); a conversation opens as a chat screen with ←: customer's
   texts left, ours right, dates between days, status under ours (failed with the reason), earlier messages load on
   scroll up, the reply box pinned at the bottom with Templates (On my way, Reminder, Invoice link, General); call,
   job and customer in the header. In "From technician's phone" mode the texts opened on phones are listed and the
   chat says "Replies go to the technician's phone". The job and customer pages show the last 2 messages and
   "Open chat".

- No migrations. Good / Better / Best estimate options (§10.4, SPEC §7.5) are not built: they need new tables, so
  they wait for the owner's decision.
- Tests: MoneyScreensTest (list totals and days, tenant isolation, invoice from an approved estimate), receipt and
  Copy link (DocumentDeliveryTest), editable review text (ReviewRequestTest), push/bell alerts
  (OnlineEstimateApprovalTest), chat templates, earlier messages, technician-phone mode, Open chat (SmsInboxTest);
  browser scenarios updated.
- Next: phase 10 — reports, expenses, cash, mileage (§11) with §17 and §23.

# October 15 — UX redesign, phase 8: calendar and map

UX-REDESIGN.md §9.

1. **Toolbar** (§9.1): [Day | Week | Map], ‹ › and the date (tap to pick a day; "Today" when away from today) on one
   row; the separate date field is gone. "Show completed", the people shown and the travel-buffer legend are in a
   Filters sheet (remembered per device). The drag hint is shown once, with "Got it".
2. **Booking from the calendar**: "Book on this day" is gone; + Book in the bottom bar (or the sidebar) books on the
   day the calendar shows, and a tap on an empty spot of a lane opens Book customer with that day, time and person.
3. **Day on a phone** (§9.2): lanes only for the people who go on calls (plus anyone else with a job that day);
   people with work first, Unassigned last; lanes 176 px wide with the hour column pinned and a "+N →" chip for
   lanes off screen; blocks "9–11 a.m. · Jane Cooper" with the appliance below, a status-coloured stripe and a red
   frame when late; a red "now" line; "N to schedule" folds above the grid (a column on wide screens).
4. **Week on a phone** (§9.3): an agenda — "Fri, Oct 9 · 3 jobs" per day, opened at today; "⋯ → Reschedule" opens the
   time/person sheet. Tablets and computers keep the grid (all 7 days, status colours).
5. **Map** (§9.4): the person filter is a row of chips; the numbered list and "Open route" stay.

- No migrations (uses the "Goes on calls" flag added in phase 5).
- Tests: lanes and their order, the admin lane only with a job, booking from an empty slot (CalendarTest); browser
  scenarios for Filters/Show completed, + Book with the shown day, a tap on an empty slot, map chips.
- Next: phase 9 — invoices, estimates, payments, inbox (§10) with §21, §18, §19 and §26 (done, see above).

# October 15 — UX redesign, phase 7: customers and appliances

UX-REDESIGN.md §8.

1. **Customers** (§8.1): live search (no Search button), type and tag chips, one row per customer (avatar, name with
   type and tags, phone · address on one line) with "Owes $X" in red when money is owed (only for people who see
   invoices); + in the header.
2. **Customer card** (§8.2): Call · Text · Email · **New job** (opens Book customer with the customer chosen) right
   under the name; Text is off with "SMS off" when the customer replied STOP; Jobs · Paid · Owes on one line (Owes in
   red, jumps to the invoices); order: contacts → about the customer → properties (Navigate) → appliances → jobs →
   estimates & invoices → messages; Edit and Delete (with a confirmation) under "⋯"; the type is a badge by the name,
   the source and payment terms are in the contacts' details.
3. **New customer** (§8.3): the picture on top (tap → Man / Woman / Couple / Automatic, explanation behind (i)), then
   the name (company name first for business types), phones and emails (formatted as typed, a star for Primary, ✕,
   Add phone / Add email / Add second person as links, "Already a customer: … [Open]" right there), the service
   address (one field; the rest opens after a pick or with "Enter manually"; the country is a list of names; label
   chips Home / Rental / Cottage / Office), About the customer and tags (chips), and "More" folded (type, source,
   payment terms with "Net 30 for stratas and property managers"). Save is pinned. No address typed = saved without.
4. **Appliance** (§8.4): "Take photo" right in the empty rating-plate block; model and serial copy with one tap;
   Edit and Delete under "⋯" (Delete with a confirmation).

- No migrations.
- Tests: Owes on the list (and only from the company's own invoices), countries offered by name; browser scenarios
  for the list, the card actions and New job, the new-customer form and the icon sheet.
- Next: phase 8 — calendar and map (§9).

# October 15 — UX redesign, phase 6: Jobs tabs and the office job page

UX-REDESIGN.md §7.4, §7.5 and the job-page part of §20.

1. **Jobs** is one screen with **Open** (the unfinished queue, with its count) · **All** · **Deleted**. The old
   addresses (/jobs/not-completed, /jobs/deleted) open their tabs; the unfinished strip opens Open. Technicians see
   only Open; a link with a list filter (e.g. ?status=completed) opens All.
2. One line of filter chips: Open — Overdue (red) · Needs scheduling · Waiting for parts · Waiting for customer · On
   hold · Scheduled / in progress, zeros muted at the end; All — statuses that have jobs. Live search (number,
   customer, phone, address, model, serial). The other filters of All stay under the filter button.
3. Sorting: Open by urgency (overdue → needs scheduling → waiting → on hold → nearest visit); All by visit date,
   newest first. "⋯" switches to newest first / by job number.
4. **Office card**: compact, no Navigate; Call is an icon; the assignee's initials on the right; Overdue as a red flag
   next to the status.
5. **Deleted**: "Can be restored for 30 days" once at the top; Restore in each row.
6. **Office job page** (§7.5): one status badge (the "Invoice · Paid" chip moved to the money section's rows); Delete
   job under "⋯" with a confirmation and "Job deleted · Undo"; Costs & profit marked internal with a lock, its long
   notes behind (i); on a phone, anchor chips Overview · Work · Money · Activity under the header.
7. §20 (job page): the job page no longer loads or sends checklist items. Removing the Checklists settings screen,
   the code and the tables is phase 11 (the table drop needs the owner's permission).

- No migrations.
- Tests: Jobs tabs, redirects, technician access, urgency order, sort options, Undo after delete (JobBacklogTest),
  updated list/trash/isolation tests; browser scenarios for the tabs, office cards, Deleted and the anchor chips.
- Next: phase 7 — customers and appliances (§8).

# October 15 — UX redesign, phase 5: booking and job forms

UX-REDESIGN.md §7.1–7.3 and §25.

1. **Book customer** (§7.1) on one page in the order of a call: Phone first (formatted as typed; from 3 digits a caller
   already in the book is offered as "Jane Cooper · 8450 128 St · 2 jobs [Use]", by phone number only), Name (the
   magnifier searches by name), Appliance (4 columns, 40 px pictures, "Other" last, tap again to clear), Problem (grows
   as you type), When, Technician, Address (optional, unit/city after a pick or "Enter manually"), More details (about
   the customer, brand when more than one, source, notes for the team). A chosen customer is one row with Change and
   their notes. Book is pinned at the bottom with "To save, add: …" → "Ready"; ✕ cancels (asks when something was
   typed); "⋯ → Open full job form" carries what was typed.
2. **When** (§25): day chips (Today, Tomorrow, 5 more days, Pick date) and the company's arrival windows; windows that
   already started today are hidden; "Now" first for today — from now until the technician's next job (or one hour).
   "Custom time" opens date / from / to.
3. **Technician**: only people who go on calls (new "Goes on calls (shows in calendar)" on the Team screen; on for
   Owners and Technicians), each with "free" or "busy 9–11" for the chosen day and window.
4. After booking: the day in the calendar (My Jobs for people without the calendar) with "Booked #1005 · Tomorrow
   9:00–11:00 a.m." and Open job.
5. **Arrival windows** in Company settings: any number, may overlap; the default list is 9–11, 11–1, 1–3, 3–5.
6. **Full job form** (§7.2): header with ←, Job type ("what kind of work") and Visit reason ("why we are going", hidden
   for handyman) together, "Schedule it now" replaced by When (Later = Needs scheduling, day and window chips, custom
   time), Save pinned at the bottom.
7. **Edit job** (§7.3): the customer's name and phone folded under "Customer details" with "Changes apply to all of
   Jane's jobs"; the address fields open with "Edit address" instead of sitting under the address list.

- Migration (approved by the owner): `companies.arrival_windows` (JSON, empty = default windows) and
  `company_user.shows_in_calendar` (on for existing Owners and Technicians). Columns only; no data removed.
- Fixed: a customer search still running when Book was pressed used up the "Booked" message.
- Tests: `tests/Feature/Jobs/BookingTest.php` (defaults per role and Team toggle, windows and busy times, tenant
  isolation, settings validation, phone-only search with job counts, redirect and message), updated quick-entry,
  booking and edit browser scenarios, a "Now" scenario. TripTest pinned to midday (it failed late in the evening).
- Next: phase 6 — Jobs with Open / All / Deleted tabs (§7.4) and the office job page (§7.5).

# October 15 — UX redesign, phase 4: technician screens

UX-REDESIGN.md §6 and §24.

1. **My Jobs** (§6.1): one line with [Day | Completed] and ‹ Today › (a tap on the date picks a day); the day in one
   sentence ("3 jobs · next at 1:00 p.m."; Completed says "Last 30 days"); status chips only with more than three
   jobs; + Trip is a floating button with a car; the "Today (1)" heading, the status circles and Book customer
   (it is in the bottom bar) are gone; "more jobs for someone else" is a list row.
2. **Job card** (§6.1, §24): compact — window "1–3 p.m." in bold with the status and an Overdue flag, customer,
   address and "Washer · problem" on one line each, a 48 px appliance picture; three equal buttons: Navigate (light
   blue), Call (green) and the visit step in white (On my way / Start job / Complete). The next job has an accent
   border; a tap on the card opens the job (View job and the chevron removed). The jobs list uses the same card.
3. **Job page** (§6.2): header "#1001 · Repair" with the visit time and technician (or "Started 9:04 a.m. · 36 min
   on job"); "⋯" opens a bottom sheet with Close job, Change status, Set repair warranty, Edit job and Delete job.
   Sections in the order of the work: customer (gate / buzzer large, About the customer, Navigate · Call · Text,
   "Call Sam (on-site)"), Problem and notes for the team, appliances with the rating-plate camera, photos, Work done,
   estimates and invoices (moved to the top once invoiced or paid), the signature, and Activity folded (messages,
   schedule for the field, status history, details: source, brand, call type). The office keeps the schedule block
   visible.
4. **Bottom bar by status** (§6.2): scheduled — On my way / Start job; on the way — Start job; in progress —
   Complete / Waiting for parts (opens Finish visit with "Part needed" chosen); money owed — Take payment (with the
   balance) / Send invoice; waiting for parts — Schedule next time; completed — New invoice / New estimate; paid —
   Complete job. On a desktop the bar stays at the bottom of the window as a card.
5. **Work done saves by itself** a second after typing stops ("Saving… / Saved", retried on a weak signal) and when
   the page is left; the Save button is gone.
6. **Trip sheet** (§6.3): one line of explanation, "Recent" chips (the person's last five stores and suppliers),
   Navigate / Save only / Enter by hand all visible; Enter by hand from My Jobs opens Mileage with the form.
7. **Mileage** (§6.4): no long subtitle; a setup card first when there is no start address; month and year totals;
   "Set rate per km" for the Owner only when no rate is set; the person filter as chips (Owner/Admin); "Enter
   distance" chip when the distance was not found; Export month / year under "⋯"; + Trip as a floating button.

- Tests: `tests/Feature/Jobs/TechnicianScreensTest.php` (autosave JSON, access and tenant isolation, Finish screen
  with "Part needed", recent stops per person and company, Enter by hand); browser scenarios for My Jobs, the job
  page (⋯ sheet, autosave, Activity), Trip sheet, Mileage, Take payment and Complete.
- No migrations. Signature: still taken on the invoice (owner's earlier decision), so the job shows it once signed.
- Next: phase 5 — booking and job forms (§7.1–7.3) with arrival windows and "Now" (§25).

# October 15 — UX redesign, phase 3: app frame and navigation

UX-REDESIGN.md §5, §22 and the menu item of §23.

1. **Bottom bar by role** (phones): Owner/Office — Today · Calendar · ＋ Book · Jobs (Office) or Invoices (Field) · More;
   technician — Today · Mileage · My expenses · More. The active item is always lit; "＋ Book" books on the day the
   calendar shows. One source for the bottom bar, More and the desktop sidebar (`hooks/use-app-navigation.ts`).
2. **My menu: Field | Office** (§22) at the top of More, saved per person (new nullable `users.menu_mode`, migration
   approved by the owner). Technicians always have Field and do not see the switch.
3. **More is a bottom sheet** (§5.4): search over the menu, groups (open for the Owner), items of the bottom bar not
   repeated, then profile, notifications, company switch and sign-out. No menu button in the header on phones.
4. **Header** (§4.4, §5.3): compact (56 px on a phone), title 20/600; ← on every child screen (back through the app's
   history, or to the parent screen when opened from a link); none on root screens.
5. **Unfinished-jobs strip** (§5.2): total plus a counter per category (Overdue in red, Needs scheduling, Waiting for
   parts/customer, On hold, Scheduled; zeros hidden), each opening the unfinished jobs with that filter.
6. **Messages**: with automatic texting the inbox is an icon with the unread count in the header of Today and Jobs;
   otherwise it is in More (and always in the desktop sidebar).
7. **Expenses & taxes** (§23, Owner): one More item opening expenses, mileage and cash on hand with this month's
   figures (the tax reserve of §17 joins it in phase 10). Office keeps its separate items.
8. **Profile and security** in the same frame: personal settings now know the person's company, so they show the
   bottom bar and ← (never redirecting people without a company).

- Tests: `tests/Feature/NavigationTest.php` (menu mode per role, saving, Expenses & taxes access, props for the
  frame); browser `tests/browser/navigation.spec.ts` (owner and technician bars, Field/Office swap, More search and
  groups, ← on child screens, unfinished strip, profile in the frame) and the updated menu scenarios.
- Done in phase 4.

# October 14 — UX redesign, phase 2: design tokens and the UI kit

UX-REDESIGN.md §4 and §16.1 phase 2. The look follows the volumetric ux-preview mockups; where they differ, the
document wins (button radius 14, status colours of §4.3).

1. **Tokens** in `resources/css/app.css`: gradients (`--gradient-primary`, `--gradient-surface`, card, header,
   danger), shadows (`--shadow-raised`, `--shadow-pressed`, `--shadow-glow`, card, sunken, badge), semantic colours
   `--danger`, `--success`, `--warning` (also Tailwind `danger`, `success`, `warning`, `navy`, `link`) and the status
   dictionary `--status-<tone>-from/-to/-text`. The existing `.da-*` classes now read the tokens.
2. **Buttons — four levels**: Primary (only one glows), Secondary (raised, no glow), Tertiary (`tertiary`, `ghost`,
   `link`), Destructive (red text; the filled red `destructiveSolid` only in confirmation dialogs: void invoice, turn
   off two-factor). 48 px on a phone, 40 on a desktop, radius 14, pressing sinks 1 px with a flatter shadow, `loading`
   spinner.
3. **One status dictionary** (`lib/status.ts`): jobs, visits, estimates and invoices share one `StatusBadge` (colour +
   icon + text) and the red `OverdueFlag`. Status colours changed to §4.3: on the way cyan, in progress amber, waiting
   for customer orange, on hold slate, paid dark green. Estimate and invoice badges now have the same raised look.
4. **UI kit** (`resources/js/components/ui`): IconButton, StatusBadge/OverdueFlag, AppBar, BottomNav, Fab, ListRow,
   Section, bottom Sheet (rounded top, 44 px close), OverflowMenu, ConfirmDialog, toast with Undo, SearchField,
   FilterChips, SegmentedControl, StickyActionBar, EmptyState, FormField, PhoneInput, AddressInput, TagInput,
   EditableList, DateChips, TimeWindowChips (with an optional "Now" chip for §25), MoneyText, DateText. Screens adopt
   them in the next phases.
5. **`/dev/ui`**: every component in every state; registered only when `APP_ENV=local`.
6. Sections 17–26 are assigned to phases in UX-REDESIGN.md §16.1.

- Tests: `tests/Feature/UiKitTest.php` (the page never exists outside local), browser `tests/browser/ui-kit.spec.ts`
  (only Primary glows, 48/40 px heights, distinct status colours, Overdue flag, confirmation, toast with Undo, bottom
  sheet; phone and desktop screenshots).
- Next: phase 3 — app frame and navigation (§5, §22, menu item of §23).

# October 14 — Part A: data protection

Owner's brief (October 14): part A (data protection) before part B (redesign phases 2–13 of UX-REDESIGN.md, each its
own PR). UX-REDESIGN.md already holds sections 17–26 (only table formatting differs from the owner's file).

1. **Backups**: the database every hour, uploaded files every day, encrypted on the server (libsodium) and stored in
   external S3-compatible storage (Backblaze B2). Hourly copies kept 48 hours, daily 30 days, monthly 12 months, files
   30 days; pruning by the app or by bucket lifecycle rules. `backup:check` alerts the platform owner when a backup
   fails or is too old. Commands `backup:run|list|check|prune|restore|restore-company|key`. docs/RESTORE.md.
2. **Before every deployment** `deploy.sh` backs up the database; no backup, no migrations.
3. **Production guards**: `migrate:fresh/reset/refresh/rollback`, `db:wipe` refused (already), `db:seed` and
   `migrate --seed` refused, DemoSeeder refuses production; a migration that drops or renames tables or columns or
   deletes rows runs only when listed in `database/approved-destructive-migrations.php` (owner's permission), checked
   by `migrate` in production and by a CI test.
4. **Nothing is removed for good**: payments and job costs are soft-deleted too (customers, addresses, appliances,
   jobs, estimates, invoices, expenses already were). **Deleted items** (`/deleted-items`, Owner and office): customers,
   addresses, appliances, estimates, invoices, payments, expenses and job costs of the last 30 days with Restore; a
   customer comes back with the addresses and appliances deleted with it. Every `ON DELETE CASCADE` foreign key is now
   `RESTRICT` (only the people of a not-started visit time keep the cascade), so a hard delete can never take jobs,
   invoices or history with it.
5. **Change log**: create/change/delete/restore of customers, jobs, estimates, invoices and payments with who, when,
   old and new values and the source (in the app, booking bot, customer page or provider, server). The Owner sees
   "Show history" on the customer, job, estimate and invoice pages (invoice history includes its payments) and the whole
   log in Company settings → Change log.
6. **Watchdog** (`ops:watchdog`): at 7:00 company time counts customers, jobs and invoices per company; a drop of more
   than 5% or 10+ records since the day before alerts the company's Owners.
7. **Account switch bug**: caused by the temporary auto sign-in (`AUTH_AUTO_LOGIN_EMAIL`), which signed the device in
   as the configured account whenever the session ended; removed. Also: a sign-in without "remember me" drops someone
   else's remember cookie, signed-in pages are `no-store`, Inertia history is encrypted and cleared at sign-in, the menu
   shows company, name, role and email. docs/UX-NOTES.md.
8. **File backups**: see 1 (private and public storage, daily, 30 days).
9. **Restore one company**: `backup:restore-company <id> [backup]` restores the backup into a scratch database,
   shows per table what will be added back, put back and kept, asks, backs up the live database, then copies only that
   company's rows (nothing deleted, numbering never moved back). Tested with two companies.
10. **Server agent (Grok)** prepared, not switched on: `scripts/ops/` (status, check-backups, backup-now,
    restore-company with the owner's approval; every action logged to `storage/logs/ops-agent.log`),
    `setup-opsbot.sh` (Linux user without root, sudo only for those scripts), `opsbot-db.sql` (read-only DB user).
    docs/OPS.md.
11. **Website booking bot API** (`/api/bot/v1`, docs/BOOKING_BOT.md): per-company tokens (Company settings → Booking
    bot, Owner), its own bot user; free windows, find customer by phone (first name and street only), add customer,
    book a job. No changes, deletes, money or reports. Request and hourly booking limits. Every action logged as
    "Booking bot"; every booking pushed to the Owners.
12. **Notifications**: in-app list (Settings → Notifications, menu with unread count), Web Push on phones (VAPID keys:
    `webpush:keys`), email once mail delivery is enabled, Telegram for server alerts while email is not set up.

- Tests: `tests/Feature/DataProtection/*` (trash and restore, foreign keys, change log and access, bot API, sessions
  and roles, watchdog, production guards) and `tests/Integration/BackupTest.php` (real pg_dump/pg_restore:
  encryption, test restore, one of two companies restored, files, failure alert, retention, check, local fallback).
- Needed from the owner: B2 bucket and key, the backup encryption key stored outside the server, VAPID keys,
  optionally a Telegram bot for alerts; then a test restore on the server (docs/RESTORE.md §4).
- Next: part B, phase 2 — design tokens and the UI kit (UX-REDESIGN.md §4, §16.1).

# October 14 — UX redesign, phase 1: P0 fixes

The owner's UX audit and redesign brief is in [UX-REDESIGN.md](UX-REDESIGN.md) (13 phases, one PR each). Phase 1 fixes
the bugs, leaks and SPEC contradictions of its section 3, without redesigning screens.

1. **Cash on hand**: each person is a grid row (name truncates · amount · action); on a phone the button goes under
   the name, so names no longer run over "No cash on hand".
2. **Team**: one row per member (name, role badge, email truncated, brands); Edit, Transfer jobs, Replace technician,
   Resend invitation and Remove are in a "⋯" menu (`MemberTransitions` is now a controlled dialog).
3. **Calendar → Map** without a key: "Map is unavailable right now. Jobs and directions are listed below." Server
   details (`GOOGLE_MAPS_*`, DEPLOYMENT.md) are shown only to the platform admin.
4. **Invoice / estimate**: the raw customer URL is replaced with a "Copy customer link" button and a toast. Links are
   built with `route()` from the request host, so production links use the real domain.
5. **Log in**: "Forgot your password?" is always shown, under the password field; the recovery page already explains
   when mail is unavailable (SPEC §10).
6. **Settings → Payments**: in a country Square serves but with no Square keys on the server, the text is "Card
   payments with Square are coming soon. Record payments by hand for now." (`PaymentProvider::servesCountry`,
   `PaymentProviders::comingSoonFor`). Countries Square does not serve keep "not available in your country yet".
7. **Warranty settings**: "Labour and materials" → "Labour" / "Labor" (materials carry no warranty).
8. **Credits and discounts** (lines priced below zero) show and print no warranty (`IsBillingLine::hasWarranty`).
9. **Accept cash payments** hint: "Technicians can record cash payments."
10. **Reports**: plural counts ("1 invoice", "1 estimate").
11. **Reports**: the two bases are named — "Revenue · invoices issued" with "Based on N invoices issued in this
    period", and "Profit · jobs closed" with "Based on N jobs closed in this period"; the profit table says "Revenue of
    closed jobs (without taxes)". Calculations unchanged.
12. **No roadmap in the UI**: "Address autocomplete comes later" and "comes with the price book" removed (also the
    unused "Coming in a later update." strings).
13. **Confirm password**: "Confirm your password to continue.", Confirm + Cancel (back, or the profile).
14. **Dates**: appliance dates and the admin company list use the company's regional format (no `2027-10-09`).
    Native date inputs keep the browser's format.
15. **New invoice**: "Add at least one item." is a grey hint until the first Save, then an error; Save is no longer
    disabled by it.
16. **Spelling by regional format**: en-US (and US territories) reads Labor / Check; every other regional format
    reads Labour / Cheque. `App\Support\Locale\Spelling` maps the company's regional format to the translation
    locale (`en` or `en_GB`, an overlay of only the respelled keys in `lang/en_GB`); `CurrentCompany` switches it with
    the company, and each queued job starts on the default. The default "Labor (per hour)" service of a new company
    follows the same rule (existing services keep their names).
17. **Unfinished-jobs bar** is shown on every screen, including Jobs and My Jobs (it was hidden on screens with their
    own header).
18. **Demo data**: the fridge job is on the fridge, the washer job on the washer.

- Tests: `tests/Feature/UxP0FixesTest.php` (spelling per regional format, default service names, no warranty on
  credits), Square "coming soon" in `SquareTest`, recovery link in `EmailReadinessTest`; browser
  `tests/browser/ux-p0.spec.ts` (login link, map text, Copy customer link, team "⋯", cash row, plain settings
  texts, new-invoice hint, bar on Jobs) with phone and desktop screenshots. Existing browser scenarios now use the
  Canadian spelling of the fixture company ("Labour").
- `doctor-appliance-screens.html` is not in this repository, so it was not rebuilt; the Playwright report holds the
  screenshots of each phase.
- Next: phase 2 — design tokens and the UI kit (UX-REDESIGN.md §4, §16.1).

# October 9 — support access 403, trip navigation, My Jobs empty days

- **Support access 403**: "Return to admin" pressed twice (or in an old tab) and admin pages left open while support
  access is on no longer show a bare 403: they go home with a hint to press "Return to admin". "Support access" is
  no longer offered for platform admins who are also company members (it could not work for them).
- **Platform → Companies** in the menu is shown only to platform admins (Alex), by design; company owners never see
  it, including during support access.
- **+ Trip → Navigate**: saves the trip and opens Google Maps turn-by-turn to the store; "Save only" for a trip
  already driven. "+ Trip" on Mileage opens the same sheet; "Enter by hand" opens the full form.
- **My Jobs** lists only the person's own jobs. For owners/admins/dispatchers each day now says how many jobs others
  (or nobody yet) have that day, with a Calendar link, so an empty day is not mistaken for an empty schedule.
- Tests: double Return to admin, old admin tab, no support access for platform admins, others-on-day count (tenant
  isolated, office only); browser scenarios for Navigate and Enter by hand.
- **Unassigned jobs in My Jobs** (owner's answer: yes): owners/admins/dispatchers see the day's jobs nobody is
  assigned to yet, marked "Not assigned"; the Calendar line then counts only other people's jobs. Technicians and
  the Completed tab still show only the person's own work.
- Next: owner's feedback from the phone.

# October 8 (second round) — My Jobs by day, Completed and + Trip

- My Jobs tabs: the day with ‹ › arrows ("Today", other days as "Oct 9"), **Completed** (jobs completed, invoiced or
  paid in the last 30 days) instead of Upcoming/Recent, and a teal **+ Trip** button.
- **+ Trip**: type a store or address (Google suggestions), Save. The start is the phone's GPS position (asked when
  the sheet opens); without GPS, or when pressed already at the destination (under 300 m), the last point of the day
  is used (the latest stop, the job started last, or the start address). Google measures the road distance; the
  next "Start job" trip is counted from this stop. The trip is in Mileage as a parts store run, editable there.
- Tests: day navigation, Completed, quick trip with GPS / without GPS / on arrival, next job from the stop; browser
  scenarios for the tabs (390 px width) and + Trip.

# October 8 — owner's list: simpler invoice, taxes per line type, Mark as paid, no Visits, dossier, profit, mileage

1. **New invoice / estimate form**: one dashed "Add item" opens a bottom sheet (price book search with price and
   L/P/M type letter; "Or custom item" Labor / Part / Material). Items are compact rows (letter, name, "qty × price",
   amount) that open on tap with a −/+ stepper, price, taxes, warranty, "+ Note", Remove and Done; a new item opens,
   the rest stay folded. Dates fold into "Oct 8, 2026 · Due on receipt · Edit"; "+ Add discount" is a link; totals
   list each tax; pinned Cancel + "Save · total". Line data and types unchanged.
2. **Taxes per line type** (Settings → Taxes, "Charged on" Labor / Part / Material): new lines get the default taxes
   of their type; a tax can be ticked on one line (e.g. PST on a labor line). Rates without the setting apply to
   every line as before.
3. **Materials carry no warranty**: hidden on the form and price book, not printed, not counted (old values kept).
4. **Mark as paid** on the job page (and invoice): Cash / Card / E-transfer (Bank transfer outside Canada) / Crypto /
   Other / Check, amount = balance, date. Partial payments keep the balance visible. Paid in full → "Send Google
   Review request?" → "Complete job" in one tap (or "Finish job" while it is under way).
5. **Completed jobs** are grey in lists; the calendar hides them unless "Show completed" (remembered per device).
6. **No Visits in the interface**: a Schedule block on the job (time, Change time / Remove time, "Schedule a new
   time" for a second trip on the same job); "visit" wording replaced by job/time everywhere. Visits stay in the
   database and keep driving the calendar and the field steps.
7. **Customer dossier**: totals (jobs, paid, owes) and a job history (date, appliance, work done, amount,
   Paid / Partly paid / Unpaid, links to job and invoice), next to contacts, addresses, notes and appliances.
8. **Profit** in Reports for Day / Week / Month / Year: revenue without taxes − parts/materials cost − card fees −
   expenses (price + non-recoverable tax) − mileage at the company rate, margin %; items without a cost listed.
   The Owner's totals include everyone's private costs; an Admin's stay hidden when they would reveal them.
9. **Mileage log** (menu → Money and reports → Mileage): trips to customers are logged when a job is started
   (previous job or the person's start address → job address, distance from Google Distance Matrix in the
   background, editable), "+ Trip" for stores/suppliers/other, month and year totals, CSV of month/year. Company
   settings: distance unit (km/mi) and rate per unit.

- Tests: new backend tests for every item (taxes per type, warranty, mark as paid, dossier, mileage, profit,
  tenant isolation of trips) and browser scenarios (invoice form, tax per type, mark as paid, calendar, no visits,
  dossier, mileage, profit). 863 backend tests pass (the local-only deployment check aside); 67 browser scenarios pass.
- Next: Stage 10 — online booking bot (plan and database schema sent for the owner's approval first).

# October 6 — SMS right under Call/Navigate, text or call any number

- Job page: the Messages (SMS) block now sits right under Call and Navigate; Appliances come after it.
- SMS Inbox is now a messaging center: **New message** takes any phone number (read in the company's country,
  stored in E.164) and opens a conversation without booking a customer first. The conversation header has a **Call**
  button (tel: link). A number that belongs to one customer shows that customer; a number nobody has is texted as it
  is (office-only message without customer or job). Shared numbers still need review.
- Automatic SMS mode sends from the company number (quiet hours, US A2P 10DLC). In the other modes the composer
  opens the employee's own messages app with the text ready ("Text from my phone").
- A STOP from a number without a customer blocks further texts to it (also re-checked before a queued text goes out)
  until START.
- Who: Owner and Admin (a salesperson gets the Admin role). Brand-limited members cannot open a number whose texts
  belong to a hidden brand.
- Tests: new conversation, unlinked texting, customer lookup, STOP/START, queued STOP, mode, validation, tenant
  isolation, hidden brand.
- The Telnyx/mockup UI branch (ccr-8b80e0ee-yc44tp) was installed on the server but never merged into main;
  it is now merged together with this work, so the server can fast-forward to main again.
- Next: a dedicated Sales/Collector role limited to the inbox (Stage 2), and recording calls/texts made from the
  employee's own phone for numbers without a customer.

# October 5 (sixth round) — temporary sign-in without a password, Jobs as home

- At the owner's request, sign-in can be switched off for now: with AUTH_AUTO_LOGIN_EMAIL set in the server .env,
  every visitor is signed in as that account (no password, no two-factor code) and lands on Jobs. Anyone who has the
  address sees and changes that account's data. Remove the line (and refresh config) to bring sign-in back.
  Inactive or unknown accounts are never signed in this way.
- Home is now Jobs: "/" and sign-in open Jobs for Owners/Admins; technicians, who may not see Jobs, go to My Jobs.
- Tests: AutoLoginTest; login/home expectations updated.

# October 5 (fifth round) — screens exactly as the mockups

- Header as on the mockups: deep navy with square blue buttons. Mockup screens draw their own header (ScreenHeader):
  My Jobs (menu, "My Jobs", "Today, <date>", search, filters), Jobs (same), Finish Visit (back, "Finish Visit",
  "#number", ⋯ with "Open the job"). Other screens keep Menu + Book customer. The backlog bar is hidden on mockup screens.
- Phone tabs: My Jobs · Map · Messages · More.
- My Jobs: coloured count circles with the arrow that opens their legend (tap filters); search filters the cards.
- Finish Visit: 80 px face, Call/SMS beside the name, "#unit • Buzzer: code", appliance with View details,
  "Work completed / Notes (optional)" box with a 500-character counter, Photos with "+ Add photo" and crosses,
  Job result with the check on Completed and arrows on the others, Finish Visit button with the white check.
- DESIGN.md: the header colour follows the mockups (navy), replacing the earlier blue-to-black gradient.

# October 5 (fourth round) — Finish visit screen

- Finish visit is now its own screen (/visits/{visit}/finish, approved mockup) instead of a dialog: back button,
  "Finish visit #number", customer card (face, name, phone, address, unit/buzzer, Call and SMS), appliance cards
  (picture, type, brand + model, View details), one free-text box "Work completed / notes" (saved as the job's work
  notes; no checkboxes, no separate Notes), photos, Job result (Completed / Part needed / Not completed with
  declined / unable to repair / no charge, reason, diagnosis invoice and callback refund) and one Finish visit button.
- The job page's Finish visit button opens it; old links with ?finish=1 redirect to it. After finishing, or for a visit
  that is not under way, the screen returns to the job page. Closing a job without a visit (office) keeps the dialog.

# October 5 (third round) — the Jobs list uses the mockup too

- The owner opened Jobs (the office list), which still had the old rows and a wall of filters. Jobs, the backlog and
  the customer's jobs now use the same card as My jobs (mockup): face, number + status, time, name, address,
  "Appliance • problem", picture, Navigate · Call · View job; Book customer at the end.
- Jobs: search and filter are icon buttons next to the title; the filters (and New job / Deleted jobs) fold away until
  tapped. Coloured count circles per status sit above the list; tapping one shows only that status.
- Still different from the mockup: the shared dark header keeps Menu + Book customer instead of the page title,
  search and filter buttons inside it.

# October 5 (second round) — My jobs as on the mockup, address on Edit, no checklist, estimate lines

- My jobs follows the approved mockup: tabs Today / Upcoming / Recent with counts, "Today (N)", cards with the
  60 px face, number + status, time, name, address, "Appliance • problem" (Multiple / Installation as on the mockup)
  and the appliance picture on the right, buttons Navigate · Call · View job, Book customer at the end. Visit steps
  (On my way / Start / Finish) are on the job page. Phone tabs: Today · Map · Messages · More (Map opens the calendar
  map). Not done: the coloured count circles at the top of the mockup (their meaning is to be confirmed).
- Faces: the whole name typed into the first-name field ("Oleksandr Mykhailychenko") now finds the face by its first
  word; quick booking stores "Name Surname" as first and last name.
- Edit job: address, unit, city and postal code of the job's place can be added or corrected (Google suggestions).
- Checklist removed from the job page and the menu (Work done notes stay). Stored checklist data is kept.
- Estimate/invoice lines: every change now starts from the latest lines, so a quick second change (e.g. the default
  warranty following a typed price) can no longer overwrite a price typed a moment earlier. The exact erasing seen on
  the owner's Android phone did not reproduce in Chromium; to be rechecked on the phone after deployment.
- Tests: 765 backend (the local-only deployment check aside) and 46 browser scenarios passed locally.

# October 5 — owner feedback on the job page, avatars, appliances, menu, signature, editing

- Job page on phones: the visit buttons (On my way, Start job, Finish visit) were hidden under the bottom tabs. Screens
  with a pinned action bar (job, invoice/estimate view and form) now hide the tabs, as DESIGN.md asks for inner screens;
  the bar is white with 56 px buttons.
- Avatars: common Latin spellings of Ukrainian/Russian names (Oleksandr, Dmytro, Olena, Iryna…) now get the cartoon
  face; a name still unknown shows initials on the light blue circle instead of a faceless icon. Job page and customer
  page use the 60 px avatar.
- Appliances are picked from image tiles (the mockup's stainless pictures, 3 per row) when adding an appliance on the
  job, on the customer, on the full job form and in Book customer (optional; tap again to clear; an appliance of that
  type already at the address is linked, not duplicated). Appliance lists show the picture. New type Wine cooler; types
  follow the mockup order. Multiple / Installation tiles are still not in code (decision 3).
- Menu: Main keeps the everyday sections (Book customer, My jobs, Calendar, Jobs, Customers, Invoices, Messages);
  Dashboard, Reports, Cash and Expenses are under "Money and reports", company setup under "Company settings" — both
  collapsed until tapped (open while one of their pages is open).
- Signature: the job page no longer asks for it (it only shows one already taken). "Get signature" is on the invoice
  page, for whoever may work on the job, until the invoice is void.
- Edit job: the customer's first/last/company name and main phone can be corrected right on the job form (Owner/Admin,
  the job's own customer only, phone validated and stored in E.164). The service address list shows "Address not
  added yet" instead of an empty choice.
- Tests: new JobPageFeedbackTest (customer correction, isolation across companies, technician denied, wine cooler and
  pictures, booking with an appliance tile, names, signature on the invoice) and browser scenarios
  job-page-feedback.spec.ts (buttons not covered on phone, tabs hidden, image tiles, name correction, menu groups).
  Locally: 760/761 backend tests (the deployment-check test fails here and on unchanged main because this container has
  no production services) and 46 browser scenarios passed.
- Manual check on a phone: open a job assigned to you today → On my way / Start job are visible at the bottom; Edit →
  change the name or phone → Save; Add appliance → tap a picture; Menu → Money and reports opens on tap; open the
  invoice → Get signature. The server must install the new main to show these changes.
- Still to do from the mockups: Finish visit with 4 options, two contacts per customer with a paired avatar, team
  avatars, "Scan rating plate" and the Manufacturer warranty block on the job page, invoice/payment/calendar restyle.

# October 5 — sign-in recovery command

- `php artisan app:reset-password EMAIL [--generate] [--without-2fa]` sets a new password without email, switches the
  account back on, signs out other devices and reports company memberships (unchanged). Documented in
  SERVER_HANDOFF.md. The server must install the new main before it can be used.

# October 4 — volumetric design in the app, My jobs as home, visible booking address

- Owner, Admin and Technician land on My jobs after sign-in and from `/`; My jobs is first in the menu and the logo link.
- Volumetric style from DESIGN.md applied app-wide through the shared components: raised gradient buttons
  (primary blue, secondary, soft blue, danger), cards, sunken inputs/selects, dark gradient header with a light rounded
  sheet, status badges with colour + icon + text, cartoon customer avatars (man/woman images, icons otherwise).
- Phones get the bottom tabs Today · Calendar · Messages · More (only the sections the member may open).
- My jobs cards follow the mockup: 60 px avatar, number + status, name, time, address, appliance; buttons Go, Call and
  the next step (On my way → Start → Finish visit). On my way also opens the technician's messages app in
  technician's-phone SMS mode; Finish visit opens the finish dialog on the job page.
- Book customer: phone first, name, address with Google suggestions, unit, city and customer note are always visible;
  a separate "What needs fixing" block; one-tap day and arrival-window chips and technician chips; exact times stay.
- Not yet done from the mockups: Job page, Finish visit 4 options, appliance image tiles, invoice/payment/calendar
  restyle (product decisions 1–5 below). The server must install the new main to show these changes.

# October 3 login unblock — merged; VPS installation pending

- PR #12 is merged into main at b3a96c2ad0009a591466e1b9c18f9c122b6b8a07. Its tree matches validated head 3fc1682d327be0f3fe191592e9487d400c647f64; that full workflow passed 740 backend tests and 40 desktop/mobile browser scenarios. No application code changed during this integration.
- SERVER_HANDOFF.md now uses main and explains installing the mail-disabled candidate, refreshing configuration and reloading the actual PHP-FPM service. Resend cannot unblock an old installation when mail is disconnected. VPS access is absent here, so the server operator must confirm actual deployment and direct login.

# October 3 mail/admin supplement — code validated; server acceptance pending

- Operator-managed mail readiness removes confirmation walls while delivery is unavailable, without verifying emails or changing tenant/role permissions. Password recovery and resend stop promising unavailable mail; new staff/Owners can receive manual initial credentials. Enabling tested mail restores confirmation.
- Empty invoice states distinguish no invoices from filtered results. Administration explains access versus billing and unassigned plans, uses singular counts, separates direct login from support access and labels support/audit times in the company zone. Logout closes support access; unknown historical ends remain explicitly unknown.
- Tested code c350d177aac10213e43750c16ccc4fdcee5934ac passed build, deployment script syntax, PHP style, frontend formatting/lint, TypeScript, all 740 backend tests (5,984 assertions) and 40 desktop/mobile browser scenarios: https://github.com/alikdn25/Doctor-Appliance-App-/actions/runs/37146504326. This includes four dedicated mail-disabled scenarios; mobile screenshots were inspected. New comments are recorded in FEEDBACK_MAIL_ADMIN_2026_10_03.md. PR #12 is still unmerged; SERVER_HANDOFF.md pins this candidate. Server installation and real delivery checks remain pending with the server operator.

# October 3 follow-up — code validated; server acceptance pending

- Short Book customer form: name/phone/time, optional address/details, existing-customer search and visible customer preferences; saves customer/job/visit atomically. Calendar empty days and dashboard link to booking.
- New invoice opens from empty/populated lists, picks a visible job or enters a new customer, then opens prices. No empty invoice is saved by continuing. New job click is covered in browser checks; Save requires customer details.
- Missing-brand setup is explained, company punctuation is preserved, and Invited requires an actual pending invitation/reset token rather than an unused account alone.
- Tested code c02a95db7edaf618787c03340bd216c77d49a9ad passed build, PHP style, frontend formatting/lint, TypeScript, deployment syntax, all 719 backend tests (5,752 assertions) and 36 desktop/mobile browser scenarios: https://github.com/alikdn25/Doctor-Appliance-App-/actions/runs/37143711689. New job works through its actual button on both viewports; mobile booking/invoice screenshots were inspected. The new report is FEEDBACK_FOLLOWUP_2026_10_03.md. PR #12 remains unmerged; production needs the tested candidate in SERVER_HANDOFF.md. Server access is not available here.

# Feedback through October 3, 2026 — code validated; server acceptance pending

- Direct customer pricing with separate author-private purchase costs for parts/materials; computed differences. Markup settings and automatic price changes removed. Privacy covers document editing, price history, conversion/revision, PDF/public output, CSV and aggregate profit redaction.
- Searchable UTC-offset/city/country time zones retain IANA/DST behavior. Visible Menu, persistent Book customer, calendar booking with date and first-visit defaults.
- Working sign-in and remembered sessions, technician landing on My jobs, separate platform workspace/support entry without a reason prompt. Platform admins can explicitly join their own working company; no automatic grant to arbitrary tenants.
- Members is accessible to Owners/Admins; Admins manage technicians without promoting themselves or changing Owners. Transfer all unfinished assigned jobs, including waiting for parts without an open visit, and replace a company-only technician login with a new password; preserve former identities/history and invalidate old sessions.
- Code commit f2e4729e66f918a7aab9e5334b218396f977c26e passed build, PHP style, frontend formatting/lint, TypeScript, deployment shell syntax, all 710 backend tests (5,615 assertions) and 28 desktop/mobile browser scenarios: https://github.com/alikdn25/Doctor-Appliance-App-/actions/runs/37139569448. Mobile booking, time-zone and private-price screenshots were reviewed. Server deployment and live checks remain separate; SERVER_HANDOFF.md pins this tested code. FEEDBACK_2026_10_03.md records the seven supplied comments through October 3; future reports cover new comments only.

# Public signup and first-run usability — code validated; server acceptance pending

- Public account registration, queued signed email confirmation, throttled resend and account/company setup steps. Unverified users cannot enter company data. Verification through an invitation/password reset remains supported.
- Verified first-time users create their own company, become its Owner and receive a first brand. Company creation is transactional and serialized per user; request-supplied roles, owners, company IDs and plan settings are ignored. Existing inactive/suspended memberships cannot use setup to bypass access controls.
- Mandatory two-factor enrollment is removed for every role; existing enabled two-factor challenges and recovery codes remain. Authenticator-based 2FA is optional in Security settings. Email login codes are a future task.
- First dashboard offers real links to customers, jobs, team and taxes instead of an obsolete Coming soon message. Auth/setup screens have visible branding, step progress and mobile touch targets.
- Correcting an email address sends a new confirmation and returns directly to the confirmation screen.
- Tested code commit aedf2a89a9023e277b5eaed41c23d9cab84e699a passed build, PHP style, frontend format/lint, TypeScript, deployment script syntax, 692 backend tests (5,413 assertions) and 22 desktop/mobile browser scenarios: https://github.com/alikdn25/Doctor-Appliance-App-/actions/runs/37135218373. Real SMTP delivery and server deployment remain to be verified by the server agent; instructions are in SERVER_HANDOFF.md.

# Progress

Status of the delivery stages from [`SPEC.md`](../SPEC.md) §10. Updated at the end of every task.

## Stage 0 — Foundation ✅ Done

- Laravel 13 + Inertia React + TypeScript + Tailwind skeleton, Pest tests, PostgreSQL.
- Auth (Fortify): login, password reset, optional 2FA.
- Companies (tenants) with timezone, currency, invoice/estimate numbering, business hours, `plan`,
  `subscription_status`.
- Tenant isolation: `BelongsToCompany` trait + global scope, fails closed without a current company;
  isolation tests in `tests/Feature/Tenancy`.
- Brands: name, logo, colors, website, contacts, sender identity, GST/business numbers, invoice footer/terms,
  addresses; per-brand user access.
- Team: memberships with fixed roles (Owner, Admin, Technician; Subcontractor/Collector reserved for Stage 2),
  invitations, company switcher.
- Tax rates per company (named rates as settings; compound and tax-inclusive since task 6).
- Super-admin panel: companies list, status, plan, impersonation with audit log.
- CI (GitHub Actions tests) and manual deploy pipeline to the VPS (`docs/DEPLOYMENT.md`).

## Stage 1 — MVP code validated; server acceptance pending

### Office SMS inbox and desktop/mobile browser checks — CI passed

- Shared SMS Inbox for Owner/Admin: phone-based conversations, search, unread filter, pagination,
  incoming/outgoing bodies and delivery status, customer/job links and exact-number replies.
  Unknown numbers stay visible; a uniquely registered contact enables replies. Shared or removed
  contact numbers require review. STOP, US registration, quiet hours and company SMS mode apply.
- Personal read acknowledgements cover only rendered incoming messages. Prefetch/GET does not clear
  a badge; another employee keeps their own unread count. Sidebar polling refreshes the badge.
  Threads, acknowledgements and sends follow tenant and brand/job visibility; technicians retain
  their assigned-job composer and cannot open the shared office inbox.
- Archived-job correspondence remains visible without broken job links. Deleted brands retain their
  membership restriction, preventing an empty brand list from accidentally granting company-wide access.
- New message_reads migration and role/tenant isolation tests. Code commit
  2a891aa0d76fed8d80f0ad12727e3e8938e2038f passed build, PHP style, frontend formatting/lint,
  TypeScript, deployment shell syntax, all 674 backend tests (5,276 assertions), and 20 desktop/mobile
  browser scenarios with real password/TOTP login and active CSRF protection:
  https://github.com/alikdn25/Doctor-Appliance-App-/actions/runs/37090807431.
  The following documentation-only commit records the result.
- Playwright exercises actual password/TOTP login on PostgreSQL with isolated testing fixtures and
  a local SMS stub. Desktop and phone checks include customer context/booking, expenses/receipts/taxes,
  inbox replies, public documents/PDF, technician access, photos/signatures, core screens and dark mode.
  BROWSER_TESTING.md describes reproduction and the screenshot/trace artifact.
- Manual check: send a controlled SMS reply, open the inbox as two office users, verify separate unread
  badges, reply to a secondary contact, and test STOP/quiet hours. Check old conversation pagination,
  an unknown number, restricted brands and another tenant. Physical-device camera/visual checks,
  Maps, real mail/SMS, Square callbacks, backups and server installation remain pending.

Shared SMS Inbox is part of Stage 1 in SPEC.md; the earlier Next entry deferring it to Stage 2 was incorrect.

### Customer context, name icons, estimate follow-ups and calendar map — CI passed

- **About the customer** reuses existing customer notes, preserving all earlier entries. Office staff edit it in
  the customer profile or during the first booking. It appears prominently when booking and on assigned jobs,
  alongside the customer's earlier jobs, estimates, invoices and message history. Booking history follows
  the user's brand access. Job-linked message history follows job visibility; customer-level correspondence is
  office-only. Technicians and other companies cannot browse unrelated customers. Removed the obsolete Messages placeholder.
- Optional name-based decorative icons use a local dictionary of 16,589 Latin names from 45 Faker locales,
  pinned to MIT-licensed FakerPHP v1.24.1. Unknown/conflicting names remain neutral; automatic, neutral,
  man and woman choices are saved per customer. Business customers use a business icon. No customer names
  are sent to a third-party guessing service. This is an icon suggestion, not a gender record.
- Company-configured estimate follow-ups: blank disables them, 1–90 days enables one attempt per explicitly
  sent estimate. Only unanswered, unexpired estimates on open jobs qualify. Local reminder hour, SMS opt-out,
  quiet hours and email fallback apply. Row locking prevents duplicate enqueueing; blocked attempts are visible
  in message history. A new explicit send resets the delay; revisions start without an old reminder stamp.
- Calendar Map shows the selected local day's visits in order, filtered by person, with numbered markers and
  links to visit details. Visits without saved coordinates remain in the list. Company/brand permissions apply.
  Maps and Places share one bounded loader. Directions remain available without an embedded map; long map
  routes are split into mobile-compatible sections. The optional GOOGLE_MAPS_MAP_ID selects a production
  Google map style (the demo map ID is the default for testing).
- New migration adds avatar_style, estimate_followup_days and followup_processed_at. Existing customers
  default to automatic icons; existing companies keep follow-ups disabled.
- Build, PHP style, frontend formatting/lint, TypeScript, deployment script syntax and all 655 backend tests
  (5,049 assertions) passed on code commit `39e560e`: https://github.com/alikdn25/Doctor-Appliance-App-/actions/runs/37086077377.
- First-server preparation adds app:deployment-check, serialized deployments, pinned commit selection,
  maintenance retained on failure, HTTPS health/login probes and docs/SERVER_HANDOFF.md. Web and queue processes
  must share a runtime user for private files; the setup also documents receipt upload limits.
- Physical-device/visual, Google map, outbound mail/SMS, payment callbacks, backup restore and server checks
  remain pending. No SSH credential is attached to this workspace and no deployment has occurred.

### Item taxes and employee expense view — CI passed

- Unlimited named company taxes, active/default switches and independent subsets per estimate/invoice item.
  Null inherits document taxes, an empty list is exempt. Existing documents retain their calculations and snapshots.
- Discounts, compound rates and inclusive pricing use each item's selected taxes; edits, conversion, revisions
  and online optional-item approval preserve the selections. Item tax names appear in the app, public page and PDF.
- Expenses select named receipt taxes with calculated suggestions and editable actual amounts. The server sums
  selected amounts and retains historical names/rates; old undivided taxes remain editable. CSV includes a breakdown.
- Office employee filter and price/tax/total rows cover all matching expenses across pages, split by currency.
  Former employees remain available in the ledger filter and CSV after their team membership is removed.
  Technician lists, receipts, exports and category totals remain limited to their own entries; no global counter.
- Migration adds nullable item tax selections and receipt tax snapshots. No new environment variables.
- Manual check: create six named rates; invoice labor with one and a part with two; disable one; compare saved totals,
  PDF, online optional approval, conversion and revision. Add an expense with multiple taxes and override one amount;
  filter and export by employee; check technician access and narrow-screen layout.
- Build, PHP style, frontend lint/format, TypeScript and all 637 tests (4,882 assertions) passed on commit
  `aa0d364`: https://github.com/alikdn25/Doctor-Appliance-App-/actions/runs/37072738948.
- Manual narrow-screen, receipt picker and end-to-end visual validation remains pending. PHP/dependencies are
  unavailable locally; server verification ran in GitHub Actions.

### Business expenses — CI passed

- Separate Business expenses navigation for Owners/Admins and technicians. Custom shared categories can be
  created from the ledger or inline while adding an expense; creators/the office can rename or archive them.
- Expense date, description, merchant, price before tax, actual tax amount, notes and receipt photo/PDF. Live total
  on the form; price/tax/total columns beside each category for the selected period, with no global counter.
- Dates and search filters, a paginated ledger and CSV export. Category sums cover all pages and keep currencies
  separate. New entries use the company currency; edits preserve their original currency and decimal precision.
- Saving an expense opens the month of its date, so backdated receipts are immediately visible.
- Office sees company expenses; technicians see/manage/export only their own records. Uploads and receipt routes
  are private, tenant-scoped and permission-checked. No job/invoice relationship or effect on job profit.
- Edits/removal/category changes are audited. Removal is a soft delete; receipt originals remain on private
  storage after removal or replacement. Receipt upload limit is 15 MB, images/PDF only.
- Tests cover amounts/taxes, zero/three-decimal currencies, category creation/archival, history, uploads, retention,
  tenant/role access, pagination, dates/search and CSV. Migration adds business_expenses and
  business_expense_categories; no environment settings required.
- Build, PHP style, frontend lint/format, TypeScript and all 623 tests (4,697 assertions) passed on commit
  `0ef332a`: https://github.com/alikdn25/Doctor-Appliance-App-/actions/runs/37069134254.
- Manual check: create Fuel/Lunches/Tools, enter a price and tax with a receipt, compare category columns, change
  the period, export CSV and check as a technician. Narrow-screen and camera/file-picker validation is pending.

### Unfinished jobs queue — CI passed

- Persistent compact "Not completed jobs" bar on tenant application screens, including a zero counter and a
  direct overdue shortcut. The count refreshes with every Inertia response, including partial navigation.
- Date-independent paginated queue: overdue visits and work needing scheduling first, then waiting for
  parts/customer, on hold and scheduled/in-progress jobs. One reason and one count per job; oldest jobs first
  within a group. Search and reason filters do not change the global counter.
- Future appointments remain in the total. An upcoming return visit takes precedence over a stale old visit
  for the scheduled reason and displayed arrival window. Completed/cancelled visits cannot keep a job scheduled.
- New logged "Waiting for customer" status, available in the office status selector. It pauses visit work;
  scheduling a new visit resumes the job. Closing/cancelling removes jobs; reopening brings them back.
- Both the queue and counter enforce company/brand access and technician assignment. Unsupported roles and
  public/platform pages receive no queue data. Closed/billed/paid/cancelled/deleted jobs are excluded.
- Tests cover old dates, waiting after diagnosis, multiple visits, future returns, closure/reopening, pagination,
  partial reloads, role/brand permissions and company switching. No database migration needed for this feature.
- Build, PHP style, frontend lint/format, TypeScript and all 596 backend tests (4,458 assertions) passed on
  commit `54d222f`: https://github.com/alikdn25/Doctor-Appliance-App-/actions/runs/37066318784.
- Manual check: leave yesterday's visit unfinished; open the top bar from My Jobs or the calendar; try each
  filter, schedule a return, set Waiting for customer, close and reopen a job, then check as a technician and
  after switching companies. Mobile visual validation remains pending.

### Bolt technician UI — draft, validation pending

- My Jobs: rounded cards, larger touch targets, active-tab accessibility, wrapping time/status rows,
  and full-width contact actions when only one contact method is available.
- Job Detail: centered mobile layout, larger customer summary, rounded action buttons, and safe-area spacing
  for the fixed visit action bar.
- These changes are in the `chatgpt/bolt-ui` draft branch. They are not released or marked complete.
- Local runtime checks remain unavailable (PHP missing; sandbox network access blocks dependency installation).
  Build, formatting, lint, TypeScript and backend tests passed in GitHub Actions on commit `0f538d1`.
- Manual validation still required: narrow mobile screens, long names/addresses, every visit state,
  iPhone home-indicator spacing, navigation/call links, dark mode and keyboard focus.
- Categories and business reports are implemented below. Stage 2, Stage 3 and platform subscription billing
  are not complete.

| #   | Task                                                                         | Status  |
| --- | ---------------------------------------------------------------------------- | ------- |
| 1   | Customers, properties (manual address), appliances (§6, §7.1)                | ✅ Done |
| 2   | Jobs & statuses, visits, My jobs (§6, §7.3 w/o calendar, §7.4)               | ✅ Done |
| 3   | Calendar & dispatch                                                          | ✅ Done |
| 4   | Technician PWA view, photos, signatures                                      | ✅ Done |
| 5   | Estimates, invoices, manual payments (§7.5, §7.6)                            | ✅ Done |
| 6   | International groundwork, payment terms, Square payments (§1.1, §1.2, §7.6)  | ✅ Done |
| 7   | PDF + email sending of documents, price book on lines, Square tips/refunds   | ✅ Done |
| 8   | SMS (3 modes, Twilio, A2P 10DLC, STOP, quiet hours) + Google review requests | ✅ Done |
| 9   | Online estimate approval (signature, options, expiry, deposit) + Places      | ✅ Done |
| 10A | Estimate revisions, deleting jobs, outcomes, visit types, strict arrival     | ✅ Done |
| 10B | Warranty & callbacks, refunds, costs & profit, no charge, cash               | ✅ Done |
| —   | Price book: categories (parts/materials with cost and markup done in 10B)    | ✅ Done |
| —   | Basic reports (profit, callbacks, no charge, revenue and conversion)         | ✅ Done |

### Price book categories and business reports — CI passed

- Price book: optional category on every service, part and material; suggestions from the company's current
  catalogue; grouped choices on estimate and invoice lines. Blank categories remain uncategorized.
- Per-brand price-book availability: no selection means all brands. New document choices and submitted service
  IDs enforce availability. Existing document references remain valid when availability changes later. Brand
  IDs from another company are rejected. Existing price-book items remain available to all brands after migration.
- Revenue: invoices issued in the selected period, excluding void invoices, taxes and tips; settled refunds
  reduce net revenue proportionally. Totals, average invoice, brand, technician, job type and source breakdowns
  keep each document currency separate. The first assignee on the last started visit identifies the technician
  (last scheduled visit when none started); people with the same name are kept separate.
- Conversion: current estimate versions issued in the period, with a sent timestamp or customer decision.
  Approved and invoiced count as converted; unsent drafts and superseded versions do not count.
- Reports enforce company and office brand access, validate real calendar dates and reject reversed ranges.
  Removed silent truncation after 5,000 closed jobs; receipt ZIP names include only accessible jobs.
- Profit/cost reports use only the company's current currency, explicitly labeled, so legacy document currencies
  are never added together. The new revenue section reports every document currency separately.
- CI runs frontend checks, TypeScript and backend tests independently, keeping failed checks visible. Suggested
  formatting diffs are printed after tests on failures; CI never writes fixes back to the repository.
- Tests added for categories, currency separation, refunds, periods, conversion, role/brand access and tenant
  isolation. Build, PHP style, frontend lint/format, TypeScript and 581 backend tests (4,180 assertions) passed on commit `0f538d1`. Manual validation is still pending.
- Manual check: set categories in Company → Services; select grouped items on an invoice; open Reports, choose a
  period and compare invoice totals and currencies, average invoices and estimate decisions with the documents.
- Still left: the remaining Stage 2/3/billing specification tasks and manual mobile/release validation.

### Task 1 — Customers, properties, appliances ✅

- Tables: `customers`, `customer_phones`, `customer_emails`, `properties`, `appliances` (all with `company_id`,
  tenant-scoped, covered by isolation tests).
- Customer types (residential / commercial / property manager / strata), fixed lead source list, tags, notes,
  several phones and emails with one primary each.
- Properties: manual address (+ unit), gate/buzzer code, access notes, on-site contact with a call button,
  one primary property per customer. `latitude`/`longitude` are reserved for geocoding.
- Appliances: type, manufacturer (autocomplete), model/serial (stored upper case), rating plate photo
  (`MEDIA_DISK`, local `public` disk for now), purchase/install dates, warranty.
- Search by name, phone in any format, email, address, model or serial number; filters by type and tag.
- Duplicate warning on phone/email (never blocks saving).
- Access: Owner and Admin. Technicians see no customers until the Jobs task gives them their own jobs' customers.
- Deleting a customer soft-deletes its properties and appliances; deleting a property soft-deletes its appliances.

Deferred on purpose: strata `units` table (Stage 3), Google Places autocomplete + geocoding,
repair history and jobs/estimates/invoices/messages on the customer card (placeholders until those tasks).

### Task 2 — Jobs, statuses and visits ✅

- Tables: `service_jobs` (named so because `jobs` is Laravel's queue table), `job_appliance`, `job_visits`,
  `job_visit_user`, `job_status_changes`; `companies.job_next_number` (per-company numbering from #1001).
  All tenant-scoped and covered by isolation tests.
- Job: brand, customer, property, appliances, job type, source, problem description, team notes, "work done" notes.
- Visits: arrival window (entered in the company timezone, stored UTC), estimated duration, several assignees.
  Owners and Admins can be assigned too.
- Statuses per SPEC §6. Every change is logged with user, time, visit and optional note.
  Automatic: scheduling a visit → `scheduled`; On my way → `on_the_way`; Start → `in_progress`;
  Finish → `completed` or `waiting_for_parts`. Time on job = Start → Finish of each visit.
  Office can set any status by hand except `invoiced`/`paid` (reserved for invoices/payments); cancelling a job
  cancels its scheduled visits. Deleting the only scheduled visit returns the job to `new`.
- Office (Owner/Admin): job list with search (number, customer, phone, address, model/serial) and filters
  (status, open, type, brand, technician, date range); new job form with customer lookup or inline new customer
  (name, phone, email, address) with duplicate-phone warning, appliances (existing or new), optional first visit;
  job page with visits, manual status change, history. Brand-limited users see/create only their brands' jobs.
- "My jobs" for everyone who goes on calls: Today / Upcoming / Recent, Navigate and Call buttons; job page with a
  sticky action bar (On my way → Start → Finish) and a running timer.
- Technicians see only jobs they are assigned to, plus the customers, addresses and appliances of those jobs
  (read-only). On their jobs they can edit appliance manufacturer/model/serial, add or link an appliance, and write
  "work done". Appliance page shows repair history across all jobs (date, type, problem, work done, no prices).
- Customer card lists jobs and has "New job". Customers and properties with jobs cannot be deleted.
- Demo seeder creates three jobs (today's visit for tech@example.com, one waiting for parts, one unscheduled).

Deferred on purpose: calendar/dispatch, map, travel buffer (Calendar task); SMS on "On my way" (Twilio task);
photos, signatures, checklists, rating plate photo by tech, offline/PWA install (Technician PWA task);
subcontractors (Stage 2); estimates/invoices on the job (placeholders).

### Task 3 — Calendar & dispatch ✅

- `/calendar` for the office (Owner, Admin): **Day** view with one lane per person who can go on calls
  (Owner/Admin/Technician) plus an "Unassigned" lane, and a **Week** view (Mon–Sun, one row per person).
  Built on `job_visits`; laid out in the company's timezone.
- **Drag and drop**: move a visit to another time (15-minute snap) and/or another person; in the week view a drop
  keeps the time and changes the day/person. Drag a job from **To schedule** (new and waiting-for-parts jobs
  without an open visit) onto a lane to book a 2-hour arrival window. Tapping a visit opens details with
  "Open job" / "Edit visit"; tapping a job in To schedule opens the visit form.
- **Arrival windows, durations, travel buffer**: each visit shows its window, the extra time on site when the
  estimated duration is longer than the window, and a hatched travel buffer after it. Company setting
  "Travel buffer (minutes)", default 30. Visits of the same person that overlap including the buffer are
  flagged in red.
- **Route of the day** (instead of a map until Google Places): each person's addresses in visit order with an
  "Open route in Google Maps" link (directions URL, no API key).
- Visible hours follow the company's business hours, widened to fit early/late visits.
- New company time zone: in the super-admin form the default is "Detect from the Owner's browser". The company
  starts on the default zone with `timezone_pending`; the Owner's first page load sends the browser zone once
  (audited). Saving company settings ends detection.
- Super-admin panel warns when the server's time zone database is older than 6 months (or unreadable).

Decisions made without asking (change if needed):

- Calendar is office-only. Technicians keep "My jobs"; they cannot move visits.
- Only visits that have not started (and whose job is active) can be dragged. Started/finished visits are
  shown greyed out.
- Dragging a visit with several people from one lane to another swaps only the person it was dragged from;
  dropping on "Unassigned" removes that person.
- A visit belongs to the day it starts on. Time on site = the later of window end and start + estimated
  duration; conflicts are checked on that plus the travel buffer.
- Drag and drop uses the browser's native drag events: works with a mouse; on phones, tap a visit and use
  "Edit visit" instead (no extra library).
- People who left the team keep a lane (marked *) while they still have visits, so nothing disappears.
- The browser time zone is ignored while a super-admin impersonates the Owner (it would be the super-admin's).
- The time zone database stores only a version (e.g. `2026b`), not a release date. The age is estimated as two
  months per release letter from January 1 of that year (capped at December 1). Threshold:
  `fieldservice.tzdata.max_age_months` (6).
- Note: the current tzdata (2026b) treats America/Vancouver as UTC−7 all year (BC's permanent daylight time).

Deferred on purpose: Google map of the day and route optimisation (Google Places task), passing visits to a
subcontractor (Stage 2), recurring visits (Stage 3).

### Task 4 — Technician PWA, photos, checklists, signature ✅

- **Installable app**: web app manifest (`/manifest.webmanifest`, opens on My jobs), icons, service worker
  (`resources/pwa/sw.js`, served at `/sw.js`) caching built assets, and an offline page when there is no connection. "Install app" button on
  My jobs (Android/Chrome; on iPhone: Share → Add to Home Screen).
- **Photos before/after**: one tap opens the camera, several photos at once. Photos are shrunk on the phone
  (max 1600 px JPEG), saved in the phone's storage (IndexedDB) and uploaded by a queue that retries with growing
  pauses, right away when the signal returns and on the next app start. A bar under the header shows how many
  are still waiting. Retries are idempotent (`client_uuid`). Photos are served only through an authorized route.
  The photographer or the office can delete a photo.
- **Rating plate photo** from the job (camera button on each appliance), same queue, kept sharper (2400 px).
- **Checklists per job type**: Company → Checklists (Owner/Admin), one item per line. A new job gets its own copy;
  changing the job type swaps it while nothing is ticked. Whole row is the tap target. Defaults are created for
  new and existing companies.
- **Customer signature** drawn with a finger, with the signer's name; stored as PNG, replaces the previous one.
- **Calendar on phones**: press and hold a visit (or a job in To schedule), then drag with the finger; the page
  scrolls near the edges.
- SPEC §7.6 updated: pluggable payment providers, manual payment methods.

Decisions made without asking (change if needed):

- No full offline mode (as agreed): pages need the network; only photos, rating plates and signatures are kept
  on the phone until they upload. Checklist ticks and notes need a connection.
- The installed app opens on My jobs (fewer taps for technicians; the owner also goes on calls).
- Photos are only "before" and "after" (no third kind). One signature per job; signing again replaces it.
- Job photos and signatures are served through the app (permission check), not by public URL. Rating plate
  photos still used the storage URL as in task 1 — fixed in task 5 (see below).
- Upload errors that cannot be fixed by retrying (validation, no access, deleted job) stop and show Retry /
  Discard; network errors and server errors retry automatically.
- Icon: a neutral wrench in the brand teal until the product name and logo are decided.
- Touch drag uses a 350 ms press-and-hold so normal swipes still scroll the calendar.

Deferred on purpose: estimates/invoices/payment on site (next tasks), SMS on "On my way" (Twilio task),
plate OCR (later), background sync while the app is closed (the queue resumes when the app is opened).

### Task 5 — Estimates, invoices, manual payments ✅

**Security fix first.** Job photos, signatures and rating plate photos were stored on the public disk, and rating
plates were opened by a direct `/storage/...` URL without a login. They now live on a private disk
(`PRIVATE_MEDIA_DISK`, default `local` = `storage/app/private`) and are only served by routes that check access.
Rating plates: `GET /appliances/{appliance}/rating-plate` with the appliance view policy (office, or a technician
with a job at that property). A migration moves existing files off the public disk. Tests: access by role, and a
user of another company gets 404.

**SPEC.** New §11 "Platform subscription billing" (Stripe Billing for company subscriptions, plans, founding
members, trials, Customer Portal, our DB as source of truth, moving to a new Stripe account) and
`docs/BILLING-MIGRATION.md` with the full procedure. Not implemented — separate task before the Phase B launch.

**Estimates and invoices** (tables `estimates`, `estimate_items`, `invoices`, `invoice_items`, `payments`; money in
cents; all tenant-scoped and in the isolation tests):

- Created from a job ("Estimates & invoices" section on the job page, also listed on the customer card). Customer,
  brand and address come from the job. Numbers: company prefix + counter (`EST-…`, `INV-…`), taken numbers are skipped.
- Line items: description, quantity (2 decimals), price (negative allowed for credits), taxable flag. Discount as a
  $ amount or % of the subtotal, taken before taxes. Taxes chosen per document (defaults ticked), copied onto the
  document with name and rate, so later rate changes never change existing documents. Totals are calculated on the
  server (`DocumentTotals`) and previewed live in the form.
- Estimate: draft → customer approved / declined (buttons, for on-site agreement) → "Create invoice" copies lines,
  discount, taxes and notes; the estimate becomes "invoiced" and read-only.
- Invoice: unpaid → partially paid → paid, from its payments. Editable until void; the total cannot go below what
  is already paid (such edits are audited). Void (office only, with reason, audited) needs its payments voided first;
  a voided invoice made from an estimate frees the estimate to be invoiced again.
- **Manual payments** on every company: cash, cheque (number optional), e-Transfer (reference optional), card on own
  terminal (transaction # required), other (note required). Partial payments; not more than the balance; date
  received (today = now, earlier day = noon that day). Method picked with one tap, amount defaults to the balance.
  Payments are never deleted: the office voids one with a reason (audited) and it stays in the history.
- Job status: a job that is completed moves to `invoiced` when it has invoices and to `paid` when all are paid;
  back to `completed` if they are voided. A job still in progress keeps its status and moves on when the visit is
  finished (tech invoices and takes payment, then taps Finish).
- Access: office of the job's brand and people assigned to the job (technicians create estimates/invoices and take
  payments on their jobs). Voiding invoices/payments and the invoice list (`/invoices`, outstanding by default,
  with the outstanding total) are for the office. A job with invoices cannot be deleted.
- **Payment provider interface** (`App\Payments\PaymentProvider`: key, label, isConnected, createPaymentLink),
  registry from `config/payments.php` (empty until Square), company setting "Online payment provider" (None by
  default), and `RecordPayment::fromProvider()` for webhooks (idempotent on the provider's payment ID; online
  payments are refunded at the provider, not voided here). Tested with a fake provider.
- Demo seeder: the waiting-for-parts job has a paid diagnosis invoice and a repair estimate with a fee credit.

Decisions made without asking (change if needed):

- **Several taxes can be "apply by default"** (was: only one). BC needs GST and PST on most appliance repairs; the
  demo company now has both on by default.
- Good / Better / Best options on estimates were **not** built (not in this task's list); the data model keeps lines
  on the document so options can be added as groups later.
- No invoice "draft" status: an invoice is issued when created (fewer taps on site). Due date defaults to the
  invoice date (due on receipt).
- Invoices stay editable after payments (e.g. an extra part added on site), as long as the total ≥ paid; changes
  of the total on an invoice with payments are written to the audit log.
- An invoice with payments cannot be voided until the payments are voided — no silent loss of money records.
- Overpayment is refused for manual payments; provider payments are recorded as reported.
- Estimates and invoices of a job follow the job's access rules; technicians see prices on their own jobs' documents
  (they create them on site, SPEC §5).
- Estimate approval is recorded by staff; online approval/signature comes with sending by SMS/email.

Deferred on purpose: Square (next task), sending estimates/invoices by SMS/email with a PDF and online approval,
price book picker on lines, review request toggle, payment reminders and aging report (Stage 2), deposits as a
separate concept (a partial payment covers it for now), platform subscription billing (SPEC §11, before launch).

### Task 6 — International product, handyman vertical, payment terms, Square ✅

**Product is international** (SPEC §1.1, CLAUDE.md updated). The code was checked for Canadian assumptions and fixed:

- Company: `country` (picked when the super-admin creates the company), `locale` (regional format: dates, times,
  numbers; e.g. en-US / en-CA / en-GB), `currency` (any ISO 4217 currency in use), `timezone`. The country fills in
  currency, regional format and default time zone; all can be changed in Company settings. No more CAD /
  America/Vancouver defaults in the schema or models; `DEFAULT_COMPANY_COUNTRY` (US) only preselects the admin form.
- **Money stored with its currency**: `currency` on estimates, invoices and payments (existing rows got their
  company's currency). Amounts are in the currency's **minor units** (JPY 0 decimals, KWD 3) — columns keep their
  old names. Formatting everywhere goes through `Intl` / PHP `NumberFormatter` with the company's regional format;
  no hard-coded "$" (price inputs, payment dialog, discount "Amount (symbol)"). A later currency change never changes
  existing documents; the invoice list sums outstanding money per currency.
- **Taxes**: named rates, **compound** taxes (charged on the amount plus the other taxes, applied last) and **prices
  with tax included** (company setting, copied onto each document). `DocumentTotals` and the React preview do both.
- **Addresses**: `province` → `region`; labels and postal-code validation per country (`config/countries.php`:
  State/ZIP for US, Province/Postal code for CA, County/Postcode for UK …); one-line address in the country's order.
  The country of a new address is the company's.
- **Phones in E.164** (libphonenumber): numbers typed without a country code are read as the company's country;
  existing customer, brand and on-site contact phones were converted. Search finds national formats too.
- Generic payment methods: Check, Bank transfer (e-Transfer, Zelle, ACH …) instead of Cheque / e-Transfer.
  Brand `gst_number` → `tax_number`. Lead source HomeStars → "Online directory" (Yelp, Angi, HomeStars …).
- Calendar and dates use the regional format (12/24 h, day/month order).
- Demo: the BC companies stay (GST + PST); new US company **Lone Star Appliance Repair** (Austin TX, USD, one
  "Sales tax 8.25%", en-US, ZIP codes, an HOA customer on Net 30) — log in as `us@example.com`.
- SPEC: §1.1 markets and localization, §1.2 verticals and out-of-scope construction projects, A2P 10DLC for US SMS,
  Square countries / Stripe next, §11 answers (Solo = exactly 1 user, webhooks change status only, Owner only,
  prices in USD set in config incl. the founding Pro price).

**Verticals** (SPEC §1.2): `companies.vertical` — appliance repair (main) or handyman, chosen when the company is
created. Each vertical has its job types (handyman: repair, installation, assembly, mounting, maintenance, inspection),
default checklists and **starting services**. Services live in a new `services` table (start of the price book) with a
Company → Services page (name, description, price in the company currency, taxable, active). Handyman companies don't
see the appliance sections on jobs (unless a job has appliances).

**Payment terms**: company default (Due on receipt / Net 7 / Net 15 / Net 30) in Company settings; a customer can have
its own terms (customer form; empty = company default). A new invoice's due date = invoice date + the customer's terms
(prefilled on the form with a hint, editable; also used when an estimate becomes an invoice).

**Square** (first provider behind `PaymentProvider`):

- Each company connects **its own Square account by OAuth** (Company settings → Payments → Connect Square; Owner only).
  `state` is checked; tokens are stored **encrypted** (`payment_provider_connections`), never sent to the browser;
  payments go to the account's main location. **Disconnect** revokes the token at Square and forgets it; a revoke made
  in the Square dashboard (`oauth.authorization.revoked`) does the same. Tokens are refreshed when close to expiry and
  by a daily command (`payments:refresh-square-tokens`, scheduled).
- Square is offered only in countries where it works (`config/payments.php`: US, CA, GB, IE, AU, JP, FR, ES) and only
  when the app keys are set. The company's provider select lists only connected providers.
- Invoice page → **Pay online**: one tap makes a Square payment link for the **balance** (QR code for the customer on
  site, Copy / Open). The link is reused while the balance is unchanged; after a partial/manual payment a new link for
  the rest replaces it (old one deleted at Square). Technicians on the job can do it too.
- **Webhook** `POST /webhooks/payments/square` (signature HMAC-SHA256 checked, no CSRF): a COMPLETED payment for one of
  our links is recorded on the invoice as an online payment through Square (card brand and last 4 as reference), via
  `RecordPayment::fromProvider()` — **idempotent on the Square payment ID**, so repeated webhooks create no duplicate.
  Partial online payments and manual payments work side by side. Other merchants, other orders (in-store sales) and
  non-completed payments are ignored.
- Keys only from `.env` (`SQUARE_*`, see `.env.example`).

How to test on the Square Sandbox (no sandbox keys were available in this environment, so the automated tests use a
faked Square API with Square's request/response and webhook shapes):

1. Square Developer Dashboard → your app → Sandbox: copy Application ID and secret to `SQUARE_APPLICATION_ID` /
   `SQUARE_APPLICATION_SECRET`, `SQUARE_ENVIRONMENT=sandbox`.
2. OAuth → Sandbox redirect URL: `{APP_URL}/payment-providers/square/callback`.
3. Webhooks → add subscription (sandbox) for `payment.created`, `payment.updated`, `refund.created`, `refund.updated`,
   `oauth.authorization.revoked` with
   URL `{APP_URL}/webhooks/payments/square` (must be public: use a tunnel such as ngrok locally); put the signature key
   in `SQUARE_WEBHOOK_SIGNATURE_KEY` and the same URL in `SQUARE_WEBHOOK_URL`.
4. Open the sandbox test seller account from the dashboard (keep it open in the same browser), then log in as
   `us@example.com` → Company settings → Connect Square → Allow.
5. Open an invoice → Pay online → Get payment link → open the link and pay with Square's sandbox test card
   (e.g. 4111 1111 1111 1111, any future date, any CVV). The payment appears on the invoice within seconds.

Decisions made without asking (change if needed):

- One "regional format" setting (BCP 47 locale) covers date, time and number format instead of separate date/number
  settings. The UI stays English; the locale only changes formats.
- The country of a property/brand address is a 2-letter code field; labels follow the company's country.
- Postal codes are validated only for countries with a known pattern (US, CA, UK, AU, NZ, DE, FR, ES, IT, MX); others
  accept anything. Phones must be a plausible length for the country (lenient check, no real-range check).
- Phones are shown as stored (E.164) for now; pretty national formatting on screen can come later.
- Test data (factories) stays Canadian by default; `->inUnitedStates()` exists for US tests.
- Compound taxes always apply after normal taxes (ordering by type, then sort order).
- Starting services have no prices (each company sets its own in its currency); picking services on estimate/invoice
  lines comes with the price book task.
- The vertical is chosen at creation (super-admin form; there is no self-signup yet) and is not editable in settings.
- Square: payments go to the main location of the Square account; the link amount is the balance at that moment; tips
  added in Square checkout are not added to the invoice (the invoice records the base amount); refunds are done in
  Square (refund webhooks are not handled yet). A Square account in another currency than the invoice cannot make links.
- Webhook payment for a voided invoice is not recorded (logged), the money stays visible in Square.
- Platform subscription billing (§11) is still not built; only SPEC was updated.

Deferred on purpose: Stripe (next provider for non-Square countries), Square Point of Sale hand-off for card-present
payments, refund webhooks, sending invoices/estimates by SMS/email with the link, self-signup with country/vertical.

### Task 7 — Sending documents, phones on screen, Square tips and refunds, price book on lines ✅

**PDF of estimates and invoices** (dompdf, `resources/views/pdf/document.blade.php`), branded with the document's
brand: logo (embedded), color, name, address, phone, email, website, tax/business numbers, customer and service
address, lines, discount, taxes (or "includes tax"), total, paid and balance, notes, the brand's **terms** and **footer**,
and for an unpaid invoice the pay-online link. Money, dates and phones in the company's currency and regional format;
Letter paper in North America, A4 elsewhere. Staff: "PDF" button on the document page (`/invoices/{id}/pdf`,
`/estimates/{id}/pdf`, same access as viewing the document).

**Sending by email**: "Send by email" on the document page opens a dialog with the customer's primary email and an
editable message (different text for estimates, unpaid and paid invoices). The email (queued, `DocumentMail`) has the
message, a button to the **online page** and the PDF attached; it goes out from `MAIL_FROM_ADDRESS` with the brand's
sender name, replies go to the brand's sender email (or brand email). The document shows when and to whom it was sent
and when the customer first opened it. Sending is audited. A void invoice cannot be sent.

**Online page** `/d/{token}` (no login): the branded document, Download PDF and, for an invoice with a balance and a
connected provider, **"Pay $X online"** — creates (or reuses) the Square link for the balance and sends the customer
to Square checkout. The token is 48 random characters (first letter says estimate or invoice), created on first send
or PDF; routes are rate-limited; documents of suspended companies or deleted documents are not shown.

**Phones on screen** in the national format of the company's country (libphonenumber-js; `+1…` → `(604) 555-0142`,
other countries in international format); edit forms start with the national format too. Stored as E.164, `tel:` and
`sms:` links use E.164. PDFs and emails use the same rule on the server (`PhoneNumber::display`).

**Square tips**: the tip is stored on the payment (`payments.tip_amount`), the amount applied to the invoice is the
payment without the tip, so invoice revenue stays the invoice total while amount + tip per payment equals what Square
pays out. Company setting "Let customers add a tip when paying online" turns on tipping in the Square checkout
(off by default). Tips are shown on the payment line.

**Square refunds**: `refund.created` / `refund.updated` webhooks with status COMPLETED add a refund row (negative
amount, linked to the refunded payment, idempotent on the Square refund ID). The invoice's paid amount, balance and
status follow: a partial refund → partially paid with the refunded amount due again; everything refunded → new status
**Refunded**. The refund is applied to the invoice up to the payment's amount; anything beyond refunds the tip. A fully
refunded invoice can be voided (manual payments must still be voided first, as before).

**Price book on lines**: every estimate/invoice line has "Pick from price book…" — fills the description (name — description),
price and taxable flag from Company → Services. Only active services; a service without a price fills the text only;
a price is not copied onto a document in another currency than the company's.

Decisions made without asking (change if needed):

- Emails are sent from the platform address (`MAIL_FROM_ADDRESS`) with the brand's name and the brand's reply-to,
  not from the brand's own address: sending as the brand's domain needs SPF/DKIM set up per brand (later, with the
  email provider choice).
- The online page is "view + pay + PDF". Online approval and signature of estimates is not built yet (SPEC §7.5),
  nor reminders or "viewed" notifications; estimate status does not change when it is sent.
- A refunded invoice is not counted as outstanding (it is not money owed until the office decides); a partially
  refunded one is (its balance is due again). Square processing fees are not recorded.
- The PDF is rendered on demand (not stored). The email attaches a fresh PDF when the queue sends it.
- Numbers with the company's calling code are shown in national format (a US number in a Canadian company:
  "(512) 555-0142"); other countries in international format.
- The online page uses the company's regional format; its UI text is English like the rest of the app.

Deferred on purpose: SMS sending and Google review request (next task), online estimate approval/signature, payment
reminders (Stage 2), Stripe.

### Task 8 — SMS and Google review requests ✅

**SMS mode** (Company → Messaging, Owner): _Automatic_ / _From technician's phone_ (default for new and existing
companies) / _Off_.

- **Automatic**: `App\Sms\SmsProvider` interface, Twilio first (`config/sms.php`, keys `TWILIO_*` in `.env`).
  "Get an SMS number" creates the company's **Twilio subaccount** under the platform account and buys a **local number**
  in the company's country (incoming webhook set on the number). Subaccount token encrypted.
  Texts: day-before **visit reminder** (hourly command at 17:00 company time, `SMS_REMINDER_HOUR`), **On my way** with
  the arrival window when the technician taps the button, **estimate/invoice link** ("Send by SMS" next to "Send by
  email"), **review request**, free text from the job ("Send SMS" dialog).
- **US A2P 10DLC**: US companies get a business-details form (legal name, type, EIN, address, contact, use case,
  sample message) with Save / Submit and the status (Not submitted → Submitted → Approved / Rejected + reason). Until
  approved, texts to US numbers are not sent: the message is recorded as "Not sent" with the reason, the job page says
  why, and automated messages go by email instead when there is an address. Canadian and other numbers: no restriction.
- **STOP/START/HELP**: incoming STOP (and STOPALL, UNSUBSCRIBE, CANCEL, END, QUIT…) marks the number opted out — no
  more texts, red "Unsubscribed from texts" badge on the customer card; START/UNSTOP/YES opts back in; Twilio answers
  STOP/HELP itself (Advanced Opt-Out). The opt-out is checked again right before sending.
- **Quiet hours** (company setting, default 21:00–08:00, company time zone): a text due at night is scheduled for the
  morning (`messages:deliver-due` every minute also picks up anything delayed).
- **History**: every SMS, email, text opened on a phone and every customer reply is a `messages` row on the customer
  card and the job page (kind, channel, status: scheduled / sent / delivered / failed / not sent + reason / received /
  opened). Delivery status comes back from Twilio (`/webhooks/sms/twilio/status`); incoming texts via
  `/webhooks/sms/twilio`, both checked with the Twilio signature (subaccount token). Replies are linked to the
  customer's latest job.
- **From technician's phone**: "Send SMS", "On my way", "Send by SMS" (documents) and "Send review request" open the
  phone's messages app with the number and text ready (`sms:+1…?body=` on Android, `sms:+1…&body=` on iOS) and record
  "SMS opened from technician's phone" on the job. Reminders and review requests go by email.
- **Off**: everything that would be a text goes by email ("Send by SMS" is hidden).
- **Templates** per company (Messaging page) for every message, with placeholders; empty = English default.

**Google review requests**: Company → Google reviews (office) — profiles with label, review link (https), optional
brand; each brand picks its default profile on the brand form. Every job has "Ask for a review" (default from the
company setting, switch on the job page). When the job becomes **paid in full**, a request is scheduled after the
delay (default 2 h) and sent by SMS (Automatic) or email; in technician's phone mode the job also has "Send review
request". At most one request per customer in the cooldown (default 180 days); skipped requests show why on the job.
Same text for everyone; no incentives, no "happy?" gating — written in SPEC §8 and shown next to the settings.

Super-admin: company page shows SMS mode/number and the A2P details; the platform registers the brand and campaign in
the Twilio console and records the IDs and status there; `sms:sync-registrations` (daily) then follows the campaign /
brand status at Twilio (VERIFIED → approved, FAILED → rejected).

How to test with Twilio (no Twilio keys were available in this environment; automated tests use a faked Twilio API
with Twilio's request/response and webhook shapes, including the X-Twilio-Signature check):

1. Twilio test credentials (Console → Account → API keys & tokens → Test credentials) work for sending to the magic
   test numbers but cannot create subaccounts or buy numbers — use the live account in a trial/sandbox setup for a full
   test: put the master `TWILIO_ACCOUNT_SID` / `TWILIO_AUTH_TOKEN` in `.env`.
2. Log in as the Owner of a Canadian company → Messaging → mode Automatic → Get an SMS number. The app must be reachable
   from the internet (ngrok locally) so Twilio can call `/webhooks/sms/twilio`.
3. On a job: Send SMS, On my way; reply from your phone — the reply appears on the job/customer; reply STOP — the badge
   appears and further texts show "Not sent".
4. `php artisan messages:send-visit-reminders --force` sends tomorrow's reminders immediately.

Decisions made without asking (change if needed):

- **One SMS number per company** (not per brand as SPEC §7.7 said before); texts are signed with the job's brand name.
- **A2P registration is done by the platform**: the company submits its details in the app; the platform registers
  brand + campaign in Twilio (Trust Hub) and records the IDs; the app then tracks the status automatically. Fully
  automated Trust Hub submission through the API can come later.
- The US rule is applied by the **destination** number (US numbers need the approved registration), whatever the
  company's country.
- When an automatic text cannot go (no number, STOP, registration, no SMS number) and the customer has an email, the
  message goes by email instead and both records are kept. A text typed by staff ("Send SMS", "Send by SMS") is not
  turned into an email: staff see the reason.
- Quiet hours apply to texts only (emails go any time) and to every text, including ones staff send at night.
- Texts use plain spaces and "-" in times so they stay in the GSM-7 alphabet (cheaper, fewer segments).
- The review request is triggered when the **job** becomes paid (all its invoices paid), not when a single
  deposit/diagnosis invoice is paid while the job is still open.
- "On my way" in Off mode is emailed (the rule "everything that would be an SMS goes by email").
- The `sms:` link is opened right after the tap; the server record is posted in the background.
- No shared SMS inbox page yet (replies are on the customer and job timelines); no notifications to staff on replies.

Deferred on purpose: shared inbox and reply notifications, "parts arrived" / "payment received" texts and payment
reminders (Stage 2), click-to-call (Twilio voice), per-brand numbers, automated Trust Hub submission, link-click
tracking for review requests.

### Task 9 — Online estimate approval and Google Places addresses ✅

**Online approval on the estimate's page** `/d/{token}` (no login):

- **Approve** / **Decline** buttons (big, one-handed). Decline asks for an optional reason.
- **Signature** on approval: draw with a finger (PNG, max 512 KB, kept on the private disk) or type the name. Stored:
  signer name, signature type and image, date/time, IP address and browser (user agent). Audited
  (`estimate.approved_online` / `estimate.declined_online`).
- **Optional lines** (`estimate_items.optional`/`selected`): the office marks a line "Optional" (and may tick "Included"
  for an on-site agreement). On the page the customer ticks the options; subtotal, discount, taxes, total and deposit are
  recalculated live (browser mirrors `DocumentTotals`) and again on the server on approval. Lines not picked stay on the
  estimate as "Optional · not included" and are left out of the invoice.
- **Expiry**: after "Valid until" (company time zone) Approve is gone and the page says the estimate expired; the server
  refuses a late approval too. New company setting "Estimates valid for (days)" (default 30, empty = no expiry) fills in
  "Valid until" on new estimates.
- **Deposit** (optional, per estimate): % of the total or a fixed amount (never more than the total). On approval the
  customer goes straight to the connected provider's checkout (Square link for the deposit, no tips); "Pay deposit"
  stays on the page until paid. The deposit is a payment on the **estimate** (`payments.estimate_id`, no invoice yet;
  webhook idempotent, refunds handled); converting the estimate moves it onto the invoice (partially paid); voiding that
  invoice gives it back to the estimate. A paid deposit blocks deleting the estimate. Without a provider the deposit is
  shown with "we will contact you about payment".
- **After approval**: status Approved; the office (active Owners/Admins with access to the brand) gets an email; in SMS
  mode Automatic they also get a text from the company number (to the phone in their profile, after quiet hours, US
  10DLC rule applies). The estimate page has **Convert to invoice** (one tap, no confirm) and **Schedule visit**.
- **PDF** of an approved estimate: "Approved by the customer" box with the signature (or typed name), name, date and
  time, IP; optional lines marked; deposit and deposit paid.

**Google Places** on customer address forms (property dialog, new customer, new customer in the job form):

- Suggestions while typing the street address (Places API (New) through the Maps JavaScript API, session tokens),
  limited to the property's country (the company's country by default). Picking fills street, unit, city,
  state/province, postal code, country and keeps `google_place_id`, latitude, longitude. Typing over the street, city,
  region, postal code or country clears the place ID and coordinates.
- Key only from `.env` (`GOOGLE_MAPS_BROWSER_KEY`, shared with the page only to logged-in company users). No key, or
  Google unreachable → the field is a normal input (manual entry as before).

How to test manually:

1. Create an estimate on a job, mark one line Optional, set Deposit 25%, save, "Send by email" (or copy the online link).
2. Open the link on a phone: tick the option (total changes), Approve → sign with a finger → Approve and sign. With
   Square connected you land on the Square checkout (sandbox card 4111 1111 1111 1111); without it the page shows the
   approval and the deposit due. The office email arrives (`MAIL_MAILER=log` → `storage/logs`).
3. On the estimate page: signature box, deposit paid, "Convert to invoice" → the invoice is partially paid by the deposit.
4. Download the PDF: signature and approval date are in it.
5. Set "Valid until" to yesterday → the page shows "expired" and has no Approve button.
6. Places: put a browser key in `GOOGLE_MAPS_BROWSER_KEY` (Maps JavaScript API + Places API (New) enabled, restricted
   to your domain), open Customers → New → type an address and pick a suggestion.

Decisions made without asking (change if needed):

- **Estimates always belong to a job**, so "Convert to job/invoice" = one-tap "Convert to invoice" plus a "Schedule
  visit" shortcut to the job (the job already exists).
- **The deposit is a payment on the estimate**, not a separate deposit invoice: no double billing, taxes stay correct,
  and it moves to the invoice made from the estimate.
- Approval comes first, then the deposit payment: an unpaid deposit does not undo the approval (the office sees
  "deposit paid" or not). The checkout is opened right after signing.
- Optional lines start **not included**; the customer adds them. The office can pre-tick "Included".
- An estimate **signed online is locked**: no editing, no staff approve/decline (the signature is for those lines and that
  total); it can still be converted. Staff-recorded (on-site) approvals stay editable as before.
- A declined estimate can still be approved online later (customers change their minds); an approved one cannot be
  declined online (call the office).
- Office texts go only for approvals; declines are email only. Office = Owners and Admins (technicians are not told).
- Staff texts are not stored in the customer message history (they are not customer messages); failures are logged.
- The signature is embedded in the page/PDF as a data URI (small PNG) instead of a separate route.
- Places: no geocoding of addresses typed by hand (coordinates only from a picked suggestion); no server-side key.

Deferred on purpose: estimate follow-up reminders and "viewed" notifications, Good/Better/Best option groups, a map
of the day from the stored coordinates, server-side geocoding of old addresses, Stripe.

### Task 10A — Estimate revisions, deleting jobs, job outcomes, visit types, strict arrival ✅

**Revise a signed estimate.** An estimate the customer signed online is locked; "Revise" makes a new version
(`EST-1001-R2`, then `-R3` …) as a draft copy with its own number and online link. The signed version becomes
**Revised** (read-only, kept in the history with its signature; cannot be sent or converted). The page lists all
versions. A deposit already paid moves to the new version; open deposit links are cancelled. The new version shows "Send
the new link to the customer"; once it is sent, the old link says "replaced by a newer version" with a link to it.

**Deleting jobs** (soft delete): Owners/Admins always; technicians only on their own jobs and only with the company
setting "Allow technicians to delete jobs" (off by default). An Owner going on calls deletes as the Owner. A job with an
invoice (even void) or a payment (incl. an estimate deposit) cannot be deleted — cancel it or close it instead. Who and
when is stored (`deleted_by`, `deleted_at`) and audited. Jobs → "Deleted jobs" lists the last 30 days with Restore
(office); restore is audited.

**Closing outcomes** (`service_jobs.outcome`, reason, comment, closed at/by): Repaired / Customer declined repair /
Unable to repair (reason required, from a list) and Cancelled (reason required). On site: Finish → Completed, Waiting for
parts, Customer declined repair, Unable to repair. From the job page: "Close job" (when no visit is under way). Declined /
unable can go straight to "Invoice the diagnosis / service call only": the invoice form opens with one line from the
price book service picked in Company settings ("Diagnostic fee"), or an empty-priced "Diagnostic / service call" line.
**Cancel** only before any work: refused once a visit was started, needs a reason. Scheduling a new visit or reopening
by hand clears the outcome. Reasons per outcome are editable in Company settings → Jobs (one per line; empty = defaults).

**Visit types** on the job form: New diagnosis / Known problem / Return visit (parts) / Callback (warranty). Return visit
and callback must link an earlier job of the same customer (its appliances are preselected). Return visits have a
"Bring with you" list (part/material + qty), shown on the job page and in My jobs ("2 of 5 loaded"), ticked by the
technician. The earlier job lists its follow-ups.

**Strict arrival time** (per visit, in the job form and visit dialog): red "Strict time" mark on the calendar (day and
week), job lists, My jobs and the job page (red banner for the technician). `visits:strict-arrival-reminders` (every 5
min) reminds the assigned people once, N minutes before (company setting, default 60): email, plus SMS in Automatic mode.

**Job list filters**: visit type, outcome (incl. "No outcome yet"), "Strict arrival only".

How to test manually:

1. Estimate → send → sign on the online page → back on the estimate press "Revise" → edit → send; open the old link.
2. Delete a job without invoices → Jobs → Deleted jobs → Restore. Try deleting a job with an invoice (refused).
   Company settings → Jobs → "Allow technicians to delete jobs" → log in as tech@example.com.
3. As tech: start a visit → Finish → Customer declined repair → reason → keep "Invoice the diagnosis…" → the invoice form
   opens with the diagnostic line. Set "Diagnostic fee" in Company settings first to get the price.
4. Change status → Cancelled needs a reason; after a visit was started it is refused.
5. New job → Return visit → pick the earlier job → add "Bring with you" items → schedule with "Strict arrival time" →
   check calendar, My jobs, job page. `php artisan visits:strict-arrival-reminders` sends the reminder (window ≤ 60 min).
6. Jobs list → filters by visit type, outcome, strict.

Decisions made without asking (change if needed):

- Revisions are separate estimate rows linked by `revision_root_id`; numbers get `-R2`, `-R3`. The new link goes to the
  customer when the office sends the revised version (it is a draft first, so it is not sent automatically); the old link
  points to the new one only after that.
- Deleted jobs are kept after 30 days (no hard delete): they just cannot be restored any more. Financial records and,
  from 10B, supplier receipts must stay anyway.
- Only the office restores deleted jobs.
- Outcome is stored on the job (not on the visit); "Repaired" is recorded when a visit is finished as completed.
- "Cancelled" is an outcome with its own reasons; cancelling via the status dialog requires a reason.
- Visit type is set on the job (first visit); later visits of the same job keep it.
- Staff reminders ignore the customers' quiet hours (they are work alerts).

### Task 10B — Warranty and callbacks, refunds, costs and profit, no charge, cash ✅

**Lines: service / part / material** on estimates and invoices (typed freely; the price book is optional).
Part: name, part number, supplier, cost, price. Material: the same + quantity and unit (pcs, ft, m, lb, oz or a custom
word), cost and price per unit. The price is filled from the cost by the company's **markup scale** (Company settings →
Costs and payments; separate tiers for parts and materials: "cost up to → multiplier"), and can always be changed.
Typing a part number or name shows the company's **earlier costs** (date, cost, supplier, part number — a price rise is
visible). "Save to price book" stores the line as a price book item. **Supplier tax paid** per company tax rate; each tax
rate has "Recoverable when paid to suppliers" (e.g. GST yes, BC PST no): non-recoverable tax is part of the cost.
**Bill to customer** off = internal line: cost only, never in the total, the PDF, the online page or the email. Cost,
internal flag and warranty work on estimates too and carry over on Convert to invoice and Revise; customers never see
costs. Who sees costs and profit: Owners/Admins; technicians only with "Technicians see costs and profit" (off by
default; without it their edits keep the costs already entered).

**Warranty per line**: length in days / weeks / months, 0 = no warranty. Default: the line's own value → the price book
item's warranty (new field, e.g. "Drain unclogging 14 days") → company settings (labour and materials; parts; parts
priced above a threshold, e.g. 3 months manufacturer warranty). End dates are stored per line (from the day the job is
closed, the invoice date before that). Closing a repaired job opens the **warranty summary** (change per line, "Apply
to all lines"). Shown per line on the invoice page, PDF, online page and in the appliance's repair history; the
company's **warranty terms** text is printed with them.

**Warranty callbacks**: always linked to the original job (10A). The job form shows which warranties of the original job
still run on the visit day, line by line. The callback's first invoice starts with the original lines: free while under
warranty, the original price otherwise (editable). Outcomes: **Fixed under warranty** / Customer declined repair /
Unable to repair. For the last two, the close dialog offers a **refund on the original job** (none / full / partial,
reason required) through the refund module; the original job's invoice shows **Refunded / Partially refunded** and the
job links its callbacks.

**Refunds** (invoice page → Refund, office): money given back **as settled** — the customer does not owe it again
(`invoices.credited_amount`). Spread over the payments, newest first: Square payments are refunded at Square
(`/v2/refunds`, recorded at once; the later webhook is recognised), manual payments get a refund row with the reason.
New invoice status **Partially refunded**. Square's processing fee is stored on each payment from the webhook.

**Costs and profit**: job page → "Costs & profit" (people who see costs): revenue without tax (less settled refunds) −
cost of every line and of the job's **cost lines that are on no invoice** (part used on a declined/no-charge job,
consumables) − processor fees = profit and margin %. **Supplier receipts** (photo/PDF) are attached to a job and can be
linked to other jobs by number; strictly internal; kept when a job is deleted; only the uploader can remove a wrong
file within an hour.

**No charge**: closing outcome for jobs with no invoice or invoices totalling zero; reason (Goodwill / Could not
diagnose / Other, editable list) + comment; costs stay, so the profit shows the loss.

**Reports** (office, jobs closed in a period): profit and margin by technician and appliance type; callback rate by
technician, brand and appliance type; no-charge jobs (count and loss) by technician; **Expenses CSV** and **supplier
receipts ZIP** for the bookkeeper.

**Cash**: a technician records a cash payment on the invoice (amount, date, optional receipt photo). **Cash on hand**
per person (office page; the technician sees their own on My jobs). The office records a **cash deposit** (handed to the
office: person, date, amount). Every movement is in a journal; nothing is deleted — a wrong entry is reversed with a
reason; voiding a cash payment reverses it automatically. **"Accept cash payments"** (Company settings, on by default):
off = cash is not offered and refused on the server, so technicians cannot take cash.

**Deployment docs** (`docs/DEPLOYMENT.md` §5–7): Redis is optional (queue, cache and sessions on PostgreSQL; how to
switch to Redis later), the Google Maps key (APIs, referrer restriction to app.doctor-appliance.ca), the full `.env`
list. `.env.example` now defaults to the database queue and cache; the supervisor worker uses `QUEUE_CONNECTION`.

How to test manually:

1. Company settings → Warranty (labour 30 days, parts 90 days, above $300: 3 months, terms) and Costs (markup tiers,
   technicians see costs, accept cash). Taxes → PST: untick "Recoverable".
2. Job → New invoice → Part: part number, supplier, cost 40 → price fills from the markup; Cost & warranty → supplier
   tax, warranty; add a Material in ft; add an internal line (Bill to customer off). Save → PDF / online page: no internal
   line, warranties with end dates and terms.
3. Type the same part number on another invoice → "Earlier costs". "Save to price book" → Company → Services.
4. Close the job (repaired) → warranty summary → "Apply to all lines".
5. Job page → Costs & profit: add a cost line, upload a receipt, link it to another job number.
6. New job → Callback (warranty) → pick the original job → the warranty list; schedule; New invoice → original lines
   free/charged. Close → Customer declined repair → partial refund + reason → original invoice "Partially refunded".
7. Invoice → Refund (office) on a cash-paid invoice.
8. Close a job without an invoice as No charge → Reports: no-charge loss, profit by technician, callback rate;
   download Expenses CSV and Receipts ZIP.
9. As tech: take a cash payment with a photo → My jobs shows cash on hand → office: Cash on hand → Record cash deposit →
   reverse it with a reason. Turn "Accept cash payments" off → cash is gone from the payment dialog.

Decisions made without asking (change if needed):

- One line model for all kinds (estimate/invoice items got kind, cost, supplier, unit, supplier taxes, internal flag,
  warranty); job-level cost lines exist only for costs that belong to no invoice.
- Revenue for profit = invoice total minus its taxes, reduced in proportion by refunds given as settled; costs of
  estimate lines count only once invoiced.
- Warranty runs from the day the job was closed (company time zone); "months" use calendar months.
- Refunds from this module are "settled" (credited); refunds made directly in the Square dashboard still come back by
  webhook and reopen the balance as before. Cash refunds are recorded as refund rows; handing the cash back is not
  taken off anyone's cash on hand automatically.
- Square refunds are recorded when Square accepts them (PENDING); a later failure at Square is not reverted
  automatically (rare; check Square).
- Technician of a job in reports = first person on its last started visit; callback rate = callbacks / jobs closed in
  the period that were not callbacks or cancelled.
- No charge is refused if a non-void invoice has a total above zero.
- Cash deposits and reversals are office-only; balances are per currency.
- Supplier receipts can't be deleted after an hour (kept for the bookkeeper, 6+ years).
- Legacy markup columns remain for compatibility; the current UI uses manual customer prices and private purchase prices, with no markup suggestions.

Ideas for later: **stock / inventory of materials** (van stock, reorder levels, consumption per job) — out of scope
now; automatic supplier price import; cash refunds tied to cash on hand.

### October 5 site walkthrough — fixes ✅

Built on the branch with the mockup screens (`claude/ui-buttons-avatars-appliances-gocqla`), which is what the
walkthrough tested. The "On my way" text with another customer's name was not a bug (the name was changed after the
text was sent).

- **Customer icon:** tap the avatar on the customer or job page to pick Man / Woman / Couple / Automatic; the customer
  form has the same buttons. There is no "Neutral" choice (saved ones were moved to Automatic); names that fit both
  (Sasha) show initials until someone picks.
- **Second person (couple):** each phone can carry the name of whoever answers it ("Anna (wife)"); the customer form has
  "Add second person". A named second person makes the automatic icon a couple (two faces in one circle, built from
  the man and woman pictures); the job page shows that person's name with Call and SMS buttons. Stored as
  `customer_phones.contact_name` and `customers.has_second_contact` (kept in sync when phones or the first name change).
- **Appliance type on a booked job** can be corrected in "Edit appliance details" (Change → appliance tiles), by the
  office and by the technician of the job.
- **On my way** from the technician's phone now changes the status: the status change and the recorded text go in one
  request (two requests at once made the browser drop the status change).
- **Map:** the calendar says why there is no map (no key / key rejected by Google / addresses without a position).
  Optional `GOOGLE_MAPS_SERVER_KEY` places addresses typed by hand in the background; `php artisan properties:geocode`
  places addresses saved earlier.
- **Booking:** the default arrival window is the first one with at least an hour left today (otherwise tomorrow 9–11);
  past windows are disabled and a past time shows a warning. The phone field keeps only phone characters, checks the
  number after leaving the field, clears the error when corrected and offers "Use this customer" when the number
  belongs to an existing customer. A disabled Save button says what is missing.
- **My jobs search** runs on the server over all tabs and updates the tab counts; finds phones in any format, appliance
  brand and type, problem text; stays open while switching tabs; says "No jobs match …". Customer search also finds
  the appliance brand. A visit started on an earlier day and still open is only in Today (with its date), not also in
  Recent.
- **Dates and times:** "Customer since" uses the company time zone and regional format; the calendar shows times in the
  regional format (1:00 p.m.) and labels the first hour; visit length reads "about 1 h of work".
- **Costs:** labelled fields with the error under each field and plain messages; "$15.5", "CA$ 1,250.00" and "15,50"
  are accepted in all money fields (costs, invoices, payments, expenses); a cost line can be edited; removing asks
  first; Cancel closes the form.
- **Invoices and payment:** an unsent unpaid invoice is marked "Not sent yet — you can still edit it"; the job page
  shows the invoice next to the job status while the work is not finished; toasts appear at the top for 3 s; date
  fields line up; the payment window is anchored to the top, scrolls, and keeps the Record payment button visible.
- **Navigation and headers:** every section shows its name in the dark header; the Menu button is only on phones
  (desktop has the sidebar, which folds from its edge); the header has no Book customer button; Jobs has no "New job"
  in the filters (the full form is linked from the booking screen); the calendar has one "Book on this day" button and
  no layout jump. Phone tabs: My Jobs · Calendar · Map · Messages · More, with Map lit only on the map view.
- **Texts:** status circles on Jobs and My jobs show their names; date filters are labelled From / To; "Change status"
  is a button; "Set repair warranty" replaces "Review warranties"; Dashboard is "Getting started" under Company
  settings and lists missing setup (no taxes; review requests on without a Google profile); the job page warns when a
  review request cannot be sent; Reports explains which dates each figure uses; expenses and the SMS inbox use correct
  empty/scope texts; plural forms ("1 job", "1 customer").
- **Services:** one folded line per service (name, kind, price); labels above the fields; the Save bar appears when
  something changed.
- **File fields** (receipts, rating plate, logo, cash receipt photo) are buttons in English instead of the browser's
  own field.

Tests: `tests/Feature/Feedback/*` (icon, geocoding, My jobs search/tabs, booking clock, On my way, cost lines and money
input); browser tests updated for the single menu, Book on this day, icon buttons and regional times.

Not changed (data or decisions for the owner): the company name "Doctor Appliance." is typed with a period (Company
settings); Team has two owner accounts (Alex and Oleksandr) — deactivate one if both are you; taxes and the Google
review profile must be added in settings. An invoice "Draft" status was not added: invoices stay editable until paid,
and "Not sent yet" marks them — say if a real draft step is wanted.

### SMS through Telnyx ✅

- `TelnyxProvider` (API v2): one platform API key; each company gets a messaging profile (texts only to its country)
  and a local number ordered onto it; sending with a per-message delivery webhook; incoming texts and delivery
  reports on `/webhooks/sms/telnyx` and `/webhooks/sms/telnyx/status`, checked with Ed25519 signatures
  (`TELNYX_PUBLIC_KEY`, 5-minute replay window); US 10DLC campaign status followed by `sms:sync-registrations`
  (`MNO_PROVISIONED` = approved; failed / rejected / suspended / expired = rejected).
- `SMS_PROVIDER=telnyx` (default) chooses where new numbers come from. A company keeps the provider of its number,
  so existing Twilio numbers keep working (`RoutedSmsProvider`, `SmsProviders`).
- Setup: DEPLOYMENT.md §6a. Tests: `tests/Feature/Messaging/TelnyxSmsTest.php`; the older messaging and browser tests
  run with `SMS_PROVIDER=twilio` because their fakes speak the Twilio API.
- Not done: voice calls; Telnyx's own number-porting; automatic 10DLC registration through the API (IDs are entered by
  the super-admin, as with Twilio).

### Review request after invoice send, chat order in conversations ✅ (October 6)

- Google review requests are sent only from the prompt after an invoice is sent (email, or SMS that went out):
  "Send Google Review request?" with Yes / No, nothing preselected. Yes shows Location (the company's own named Google
  profiles, e.g. Surrey / Burnaby; the brand's default preselected), Phone (customer's phone, editable) and Send, which
  texts the location's link as a separate SMS (Automatic) or opens it on the technician's phone. Route
  `invoices.review-request` (`InvoiceReviewRequestController`, `ReviewRequests::prompt/send`).
- Removed: the job's "Ask for a review" switch and "Send review request" button, the automatic request after full
  payment (and its delay/cooldown settings and dashboard warning), and review requests from `messages:deliver-due`.
  The old DB columns (`service_jobs.ask_for_review`, `companies.review_request_*`) are left unused.
- Conversations read like a chat: oldest at the top, newest at the bottom next to the reply box; opening a
  conversation or a new message scrolls to the bottom; older pages are above. Same order on the job page and customer
  card. Real-time (WebSocket) updates were not added; the inbox still refreshes every 15 seconds.
- Tests: `tests/Feature/Messaging/ReviewRequestTest.php`, tenant isolation in `TenantIsolationTest.php`.

### Estimate and invoice feedback fixes ✅ (October 6)

- Numbers typed with a comma are read like a person means them, on the client and the server
  (`parseNumber()` in `money.ts`, `MoneyInput::clean`): "150,00" = 150.00 (was 15 000), "50,5" = 50.50,
  quantity "1,5" = 1.5, "1,500" = 1 500 with a warning, "1.500,50" = 1 500.50, "150.5.5" is rejected (was cut to
  150.50). Price, cost, quantity, discount, deposit and payment fields show how the number was read ("= $150.00").
  Same reading in the payment dialog and the price book.
- Line editor: price book list shows only items of the line's kind (no services on a Part line), never switches the
  kind and keeps part number / unit; the picked item stays shown. Order is Qty → Price → line total. A service line
  never keeps a purchase price (server drops it too). Per-line tax choice moved under "Taxes, cost & warranty" and
  shown only with 2+ document taxes; "Taxable" only when taxes are on. Unpicked optional line reads
  "+ $X if the customer wants it" instead of being struck through. "Bill to customer" has a hint.
- Form: discount over 100% / over the items and unreadable numbers block Save with the message next to the button;
  errors clear as the field is fixed. Edit screens are titled "Edit invoice INV-2" with a back arrow. Toasts moved to
  the bottom so they no longer cover the title. Double tap on Save no longer creates two jobs / documents.
- Estimate "Your purchase total" leaves out optional lines the customer has not picked.
- Overdue: unpaid / partly paid invoices past the due date get a red "Overdue" badge; invoice list filter "Overdue".
- New invoice on a job that already has one shows "This job already has INV-1 (…)"; the "New invoice" job picker shows
  date, address, status, technicians and existing invoices. Invoicing a not-approved estimate asks with a clear text.
- Company address on documents: city / postal code typed into the street line are not repeated, a bare suite number
  becomes "Unit 514" in front, postal code in capitals.
- Tests: `tests/Feature/Billing/EstimateInvoiceFeedbackTest.php`.
- Not done (open product questions): locking partly paid invoices (credit notes), Good/Better/Best options, kits,
  photos on estimates, a separate estimates list, a one-line compact line card, PDF size.

### Invoice lines: labor, parts and materials add up ✅ (October 6)

- The Service / Part / Material tabs used to change the type of the same line, so a labor price became the part
  price instead of a second line. Now "+ Labor", "+ Part", "+ Material" under the lines each add a new empty line of
  that type (cursor in its description) and all lines add up. A filled line shows its type as a label with
  "Change type"; the tabs are shown only on an empty line. The untouched first line is reused, not left empty.
- "Service" is called "Labor" in the UI. "Taxes, cost & warranty" starts collapsed on parts too.
- Test: `tests/browser/invoice-lines.spec.ts` (labor $100 + part $150 + material $20 = $270, desktop and phone).

### Owner's fixes after review ✅ (October 19)

- **Job page** is one list (no Overview / Work / Money / Activity tabs): customer → technician → (problem) →
  appliances → photos → Work done → estimates and invoices → signature → Activity (folded, last). Under the customer
  three equal buttons: Navigate (light blue), Call (green), Text (white; the SMS chat in Automatic mode, the phone's
  messages app otherwise). Same colours on the customer card. Without an address Navigate becomes "Add address"
  (saved on the job and the customer); "Change address" moves the job to another address of the customer
  (`PUT jobs/{job}/address`, `JobAddressController`).
- **Technician of a job in one tap**: "Technician: name" under the customer, the name in the header and "Not assigned"
  on My Jobs open the same sheet (`TechnicianPicker`) with each person's jobs that day and "free" / "busy 11–1" for
  the job's window (`GET technicians/load`, `PUT jobs/{job}/technician`, `AssignJob`).
- **Work alone / with a team** (`companies.works_alone`): asked at registration, switch in Settings → Jobs, the first
  added team member switches to "with a team". Working alone: no technician choice anywhere, no "Not assigned", no
  Unassigned calendar lane, every visit goes to the Owner (switching to it gives open unassigned visits to the
  Owner). A person in the Field menu books to themselves by default; the office picks.
- **Transfer**: in the calendar day view (per-person lanes) and on a Team card; tick one or more jobs, "Move to…"
  picks the person (with the load), what is left can be ticked again (`POST visits/transfer`,
  `GET team/{membership}/open-visits`). Drag and drop to another person stays.
- **Book customer**: "Pick date" is the last chip of the scrolling day row; First name and Last name; the address is
  required right after the name (Google suggestions when the company has a Maps key). A customer from the book with
  no address types one in place.
- **Addresses**: the customer edit form has the main address; an address is never saved empty; the first one is
  primary; a typed address fills the customer's empty one. Data migration (`EmptyAddresses::clean`): jobs, estimates,
  invoices and appliances on an empty address move to the customer's only address; empty addresses without jobs go
  to the trash (soft delete).
- **Estimates and invoices**: Labour / Part / Material on top of "Add item"; a price book item with a price is added
  as a row without a form; each line is one row (name, qty × price, amount) and opens a small sheet (name, quantity,
  price, Done) with the note, taxes and the line's own warranty under More; one warranty for the whole document
  (labour and parts, from settings). Good / Better / Best and "All options" are removed from the interface and logic;
  lines saved with an option are ordinary lines (the `option_name` column is kept, nothing deleted). The price book
  item "Labor (per hour)" is renamed "Labor" ("Labour" in Canada).
- Tests: `tests/Feature/Jobs/AssignmentTest.php`, `tests/Feature/Company/WorkModeTest.php`,
  `tests/Feature/Customers/NoEmptyAddressTest.php`, booking address in `QuickEntryTest.php`, options in
  `OnlineEstimateApprovalTest.php`; browser `tests/browser/zx-owner-fixes.spec.ts` (every main screen at 380 px,
  the job page, the technician sheet, Transfer in the calendar and Team, the estimate lines).
- Migration `2026_10_27_000100_add_works_alone_and_clean_empty_addresses` (adds a column, moves jobs off empty
  addresses, soft-deletes empty addresses, renames the price book item). Estimates saved with Good / Better / Best
  keep their stored total until they are saved again or approved (then every line counts).

### Fixes after the October 19 deploy check ✅ (October 19)

- Technician choice: the person already on the job reads "has this job" instead of "free".
- "Move 1 job to" (singular). The calendar's "+1 →" chip sits above the lanes and no longer covers a name.
- Team → Transfer lists all open jobs of the person, overdue ones included (it listed only today and later).
- Book customer: the appliance tiles are all shown (no inner scroll hiding "Other").
- Estimate / invoice form on a phone: Cancel and Save side by side.

## Stage 2 — ⏳ Not started

## Stage 3 — ⏳ Not started

## Next

Stage 1 code is ready for the first testing installation. Connect the server agent/SSH environment and
install the tested code commit from SERVER_HANDOFF.md. No deployment has occurred in this workspace.
Verify mobile layouts, receipt camera uploads, Google map credentials, mail/SMS delivery, payment callbacks
and backup restore using LAUNCH_TESTING.md.
Map route checked live on October 24 (390 px, Owner): Directions, Distance Matrix and Routes APIs are on the browser
key, the route follows streets and the "Approximate" note is gone; test jobs were removed.
Later (not urgent): Google deprecated `DistanceMatrixService`, `DirectionsService` and `DirectionsRenderer` on
2026-02-25 (at least 12 months notice before shutdown). Move `resources/js/pages/map/index.tsx` to
`routes.RouteMatrix` and `routes.Route.computeRoutes`.
Sessions: 6,020 of 8,332 user 2 sessions came from a cookie-less scanner during the old autologin build 9fa26df.
On October 25 user 2's remember token was reset and all 8,332 of their sessions were deleted (other users untouched).
Owner 2FA: the owner decided not yet.
Stripe remains the second payment provider. Then Stage 2 (parts orders, warranty claims, online booking,
payment reminders), Stage 3 and subscription billing.

### Approved field-screen design — decisions not yet in code

Style is recorded in [DESIGN.md](DESIGN.md) (mockup: https://claude.ai/artifact/WWiBsi8bFjkdVkQqLMCYrv). No application
code has changed yet. Product decisions from the approved mockup:

1. Rename the job outcome "Fixed under warranty" (`JobOutcome::FixedUnderWarranty`) to **Manufacturer warranty**:
   repaired, invoice goes to the manufacturer.
2. **Finish visit — 4 large options:** Repaired; Manufacturer warranty; Waiting for parts; Not completed (inside:
   Customer declined / Unable to repair / No charge). Customer signature is optional and shown only for Repaired and
   Manufacturer warranty. Photos are removed with a long press.
3. **Appliance picker as image tiles:** Refrigerator, Freezer, Wine cooler; Washer, Dryer, Washer/dryer combo;
   Dishwasher, Range, Wall oven (`oven` in code); Cooktop, Microwave, Range hood; Multiple, Installation, Other; plus a
   "Not sure yet — tech adds it on site" button. `ApplianceType` has no Wine cooler or Multiple yet, and Installation
   is a `JobType` in code — decide how to store them.
4. **Two contacts per customer:** ✅ done (October 6): each phone has its own name, the Job page shows Call and SMS for
   each, and a paired avatar.
5. **Job page:** "Scan rating plate" button when model or serial is missing; a Manufacturer warranty block; invoices
   shown in the company currency (e.g. `CA$95.00`, never a hard-coded "$").

Design screens 6–15 are drawn on the same canvas: Book customer, Invoice, Take payment, Paid, Review request (phone) and
Calendar Day / Week / Map (desktop) plus Day and Map (phone). They are listed in DESIGN.md. Next: owner review of the
new screens, then restyle the app screen by screen to DESIGN.md (field screens first) and implement decisions 1–5.

## Email delivery (November 15, 2026)

✅ Real email transport: every email is sent from `MAIL_FROM_ADDRESS` with the company/brand name, replies go to the
brand's sender/contact email, else `MAIL_REPLY_TO_ADDRESS` (notifications and password reset included). New
`php artisan mail:test {to}`; `app:deployment-check` fails in production while `MAIL_MAILER` is log/array.

## Google review block in invoice emails (November 20, 2026)

✅ Invoice emails: the first sentence is now "Please find invoice INV-1 for $315.00 attached." (no balance / due date
in brackets). Between it and "You can view it and pay online with the link below." comes a "Leave a review" block:
picture on the left (110×110, above the text on narrow screens), bold title, text, ⭐⭐⭐⭐⭐ and "Leave a review →",
all linking to the Google review link in a new tab. Tables and inline styles only. The link is the brand's default
Google review location (Company → Google reviews), else a location of that brand or for any brand; without one there
is no block. If the user removes the pay line from the message, the block follows the message. Estimates: no block.
✅ Company → Google reviews → "Picture in invoice emails" (optional): any upload is cropped square and saved as a
220×220 PNG with transparency, ≤ 40 KB (`companies.review_image_path`, migration `2026_11_20_000200`). Served by
absolute URL from APP_URL. `php artisan reviews:set-image {company} {file}` sets it from the server; Doctor
Appliance's picture is `resources/images/reviews/doctor-appliance.png`.

## Taxes on top by default (November 22, 2026)

✅ New charge: the "With tax / Without tax" control and its hint are gone. Taxes are added on top of each line's amount.
Under "+ Add line" a small "Price includes tax" switch (off on every new screen, never remembered; the screen gets
`price_includes_tax: false`): on, each amount already includes its ticked taxes and they are worked back out, with
the hint "Taxes are inside the amounts you entered". 250 (GST) + 110 (GST+PST) = 385.70; switched on = 360.00.
✅ Invoice/estimate form: the same switch under "Add item"; saved on the document (`prices_include_tax`, request
field optional — AI, charges and conversions keep the company's mode). New documents open with it off; an invoice
from an approved estimate keeps the estimate's mode; editing shows the document's own mode.
✅ Close by voice: the AI no longer guesses "amounts include tax"; the preview starts with the switch off and the
technician switches it there (money recalculated by code).

## Android download path fix (November 22, 2026)

✅ `android_apk_path` moved out of `payments.square` to the top level of `config/payments.php`: before,
`config('payments.android_apk_path')` was null, so `/download/android.apk` answered 404, `/download/android.json`
`{"version_code":0}` and `/android` showed no download, although the files were on the server. Unit test
`AndroidApkPathConfigTest` guards the key. Next: deploy, check the three URLs, then delete the leftover `.b64` file.

## Android app crash on start without Firebase (November 22, 2026)

✅ APK 1.0.14 was built without `GOOGLE_SERVICES_JSON_BASE64`, so Firebase never started and
`PushNotifications.register()` on the first page crashed the app (white screen, then closed). The web app now
registers for push only when the app reports `push: true` (new field of `AppShell.info()`); older APKs and APKs
without Firebase skip push. The fix takes effect on the installed 1.0.14 after the server deploy (no reinstall).
Next: create the Firebase project and the secret (docs/ANDROID.md, Push notifications) to turn push on.

## Booking from photo (November 23, 2026)

✅ Quick booking: a paperclip next to the microphone adds up to 5 photos (gallery or camera, shrunk on the phone to
1600 px). Photos only, text only or both. Previews above the text field, each with ✕. The AI (`AI_MODEL_BOOKING`,
`QuickBookingParser`) reads name, last name, phone, email, address, appliance, brand, model, serial number (new field),
problem, date and time from the photos and the text; anything unreadable stays empty, nothing is invented, no field is
required. The filled form shows the photos above the fields ("Photos to attach to the job", ✕ removes one) and a Serial
number field when one was read.
✅ Photos wait in the sender's private folder (`booking-photos/{company}/{user}`, `BookingPhotos`); on Save / Save as
draft they are moved to the new job as its "Before" photos (`booking_photos` on `jobs.store`). An id resolves only in
the sender's own folder: another person or company can never attach them. Preview: `jobs.quick-booking.photo`.
✅ Assistant: told to read a customer's photo or screenshot and call `propose_booking` (new `from_photos`) when asked
to book, or when the photo is a customer's request and no invoice is asked for; never without a photo and a request.
Confirm reads the photos again with the booking parser and opens the filled form with them; saved = attached.
✅ "+" menu: new item "Booking from photo" (Owner/Office) opens Quick booking with the photo picker (`?photo=1`).

- Tests: `BookingFromPhotoTest` (photo without text, photo with text, unreadable phone empty, photos attached, removed
  photos not attached, other person/company isolation, assistant from a screenshot); browser
  `zz-booking-from-photo.spec.ts`; menu lists in `navigation` and `zz-plus-draft-tasks` updated.
- No migration. Next: try on a real Android phone (camera and gallery from the picker, a real SMS screenshot).

## Assistant in "+" and Service area for address suggestions (November 23, 2026)

✅ "+" menu: "Assistant" (Sparkles) for those who can use the assistant (Owner), the first item from the button,
below Quick booking / Book customer. A tap focuses a hidden input during the tap (so the phone opens the keyboard),
then opens `/assistant?focus=1`, where the question field takes the focus. Assistant in the main menu stays.
✅ Company → Service area (Owner): south / north / west / east in degrees (`companies.service_area_*`, migration
`2026_11_23_000100`, which also sets the Lower Mainland box 49.00 / 49.50 / -123.35 / -121.30 for CA companies named
"Doctor Appliance…" or "Duct Works…"). "Reset to default" puts back `GOOGLE_PLACES_DEFAULT_SERVICE_AREA`
(`south,north,west,east`); without it the reset removes the limit. All four empty = whole country.
✅ Every address suggestion (customers, jobs, quick booking and its address check, To Do, suppliers, trips and the
start address) sends `includedRegionCodes: [country]` and, with a service area, `locationRestriction` (a hard
limit, not `locationBias`). To Do, supplier and trip addresses now get suggestions too. Without a suggestion the
address is typed by hand as before.
✅ Tests: `ServiceAreaTest` (save, clear, validation, reset with/without default, Owner only, per company);
`tests/js/places-request.test.ts` (`npm run test:js`, in CI); browser `zz-plus-assistant.spec.ts`.
Next: deploy, migrate, set `GOOGLE_PLACES_DEFAULT_SERVICE_AREA` on the server.

## Booking from photo, photo folders, address test (November 23, 2026)

✅ "+" → "Booking from photo": the tap itself opens the photo picker (camera or gallery) from a hidden input inside
the menu item; the picked photos (shrunk to 1600 px) open Quick booking, which starts reading them at once.
✅ `/jobs/quick-booking?photo=1` opened by a link shows a big "Choose photo" on top; the picker never opens by itself.
✅ Photos a job was booked from (Quick booking or the assistant's booking) are saved in the job's Files → Attachments
(new photo kind `attachment`), no longer among "Before". The assistant's invoice from photos: the photos stay the
invoice's attachments and are also copied to the job's Files → Attachments. Camera buttons stay Before / After; an
upload cannot be filed as an attachment.
✅ Private disk (`local`, storage/app/private): folders 0775, files 0664 (`permissions` in config/filesystems.php,
umask 0002 in AppServiceProvider so the umask does not cut them). `php artisan app:fix-storage-permissions` sets
existing folders to 2775 and files to 0664 once (marker `storage/app/storage-permissions-fixed`, `--force` again);
it runs in deploy/deploy.sh.
✅ Address suggestions: the request is sent through `fetchSuggestions` (lib/places-request.ts); a test checks the
sent request carries `locationRestriction` (the company box) and `includedRegionCodes: ['ca']`.

- Tests: `tests/Feature/Storage/PrivateDiskPermissionsTest.php`, `BookingFromPhotoTest` (attachments, job page),
  `AssistantInvoiceTest` (job attachments), `tests/js/places-request.test.ts`, browser `zz-booking-from-photo.spec.ts`.
- No migration. Next: deploy; check a new booking from photo on an Android phone.

## Deploy script re-run and storage permissions as www-data (November 24, 2026)

✅ deploy/deploy.sh: after `git fetch` / `git reset --hard` it runs the deploy script of the new commit with `exec`
(`DEPLOY_REEXEC=1` stops a loop; the second pass checks HEAD is the commit, keeps maintenance mode and the
previous commit for messages). Changes to the deploy steps now apply in the same deploy.
✅ The permission fix runs as the web server user: `sudo -n -u www-data php artisan app:fix-storage-permissions`
(the deploy user needs passwordless sudo to www-data for that command).

- Tests: `PrivateDiskPermissionsTest` (sudo line, re-run guard before composer); checked by hand in a scratch clone
  with stubbed php/composer/npm: the new script runs once, no loop. Note: the first deploy of this change still runs
  the old script; the re-run starts from the next deploy.

## Part on New job, duration from the window, locked invoice email (December 3, 2026)

✅ New job / Edit job (jobs/form) has the "+ Add part" block (BookingParts, as on Book customer): name, part number,
supplier, several parts. Saved on the job and listed at once under Parts → To order.
✅ Edit job shows the job's parts; a row changes that part's name, number and supplier (its status stays), a new row
is a new part to order, a removed row removes the part (`JobParts::sync`). A form without a parts list leaves them.
✅ Own time: "Estimated duration (min)" is the length of the window (8:00–10:00 → 120, 8:30–10:30 → 120), set when
"Custom time" opens and again on every change of the start or the end (`lib/window-duration.ts`).

✅ Email of an invoice with "Lock until paid" that is not paid (Send and Resend): no word about an attachment and no
PDF; the text is "Your invoice {number} for {amount} is ready. You can pay it securely online using the button
below. The full invoice with the work report and photos will be available after payment." (the review block goes
before the pay sentence). Invoices without the lock keep the old text.

- Tests: `JobFormPartsTest` (New job → Parts to order, edit shows/changes/adds/removes, another company's part id
  is ignored), `tests/js/window-duration.test.ts`, `LockUntilPaidTest` (locked email text, Send + Resend, no PDF).
- No migration. Next: deploy.

## Day arrows, one microphone, filter counts, sheets, report on Invoice for, Service call, quiet retries (December 3, 2026)

✅ Day switch on My Jobs / Today, the map and the calendar (`components/ui/day-nav.tsx`): the day ("Today",
"Tomorrow"…) is plain text, a tap on it opens nothing; ‹ › are 64×64 with a 40 px thick icon and change the day at
once; "Today" next to them on another day; any date only from the separate calendar icon, 24 px away. Swipe stays.
✅ One microphone and one RU | EN per field: the extra MicButton of the Charge reader / New charge report is gone
(every other screen already had one).
✅ Status chips of Today / My Jobs count every card of the feed (timed, "No time", "No date") and a chip shows all of
them (`lib/status-chips.ts`).
✅ "Add part" carries one plus (the icon).
✅ "Who takes the job?": over the tab bar and the "+", which step aside while any sheet or window is open (CSS in
app.css); the list scrolls, Cancel / Confirm stay at the bottom above the safe area. With nobody else in the company:
"Add technician" → Team with the Add member form open for a Technician (`/team?add=technician`). The Save rows of
Task, Add part, Edit job, Address, Close by voice, Transfer, Line, Booking confirmation and Refund stay in sight at
the bottom (`.da-sheet-actions`).
✅ Team: a technician always goes on calls (no tick; the model keeps it on); the tick stays for Owner and Admin.
Migration turns it on for every existing technician. "Brands" shows only with more than one brand.
✅ "+ Add report" on Invoice for … and Take payment (text with one microphone, Camera, Gallery, the job's photos
with ticks): saved on the invoice (new photos also among the job's photos) and in the invoice and receipt PDFs
(`ServiceReport::addToInvoice`). New invoice keeps its own report block.
✅ "Service call" chip over the first line of New invoice, Invoice for …, Charge reader and New charge: fills an
empty first line or adds a line (text and price from Company → Invoices, default "Service call / Diagnostic" 85.00;
the default taxes of a new line, e.g. GST without PST).
✅ "Not saved. Check the connection" only for a save the person pressed that failed twice (sent again once by
itself); reads (GET, reloads) are retried quietly after 2, 4 and 8 s (`lib/visit-retry.ts`).

- Tests: `InvoiceReportServiceCallTest`, `tests/js/status-chips.test.ts`, `service-call.test.ts`,
  `visit-retry.test.ts`, browser `zz-day-arrows-sheets.spec.ts`.
- Migration `2026_12_04_000100` (companies.service_call_price / service_call_description; technicians on calls).
- Not done: Take payment of an existing invoice has no lines, so no "Service call" chip there.
- Next: deploy and migrate.
