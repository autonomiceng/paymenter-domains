# Customer notices and staff alerts

Customer copy and data are registrar-neutral. Native notification templates remain
staff-editable and use Paymenter's template audit and customer channel preferences.
Installation creates missing keys. An upgrade renews a subject or text only when it is
one an earlier release installed (`ReminderTemplates::EARLIER`), so text staff wrote
stays. A change to a shipped text adds the hash of the old one to that list.

The minute runtime runs the worker (`Operations/Work/RuntimeWork`); it sends nothing to a registrar.
One schedule covers the whole site (`ReminderSchedules`, **Domains → Settings → Expiry reminder emails**): on by
default at 60, 30, 7, 3 and 1 days before expiry and 3 days after. Staff turn it off to stop customer reminders.
Migration rollback retains the schedule, delivery claims and alerts.

Every planner inspects each holding, even when another notice was already accepted;
selection skips claimed identities so a new credit cannot be hidden by a renewal window.
Each account has its own cursor and five-minute cadence. Durable rotating account order
prevents a failing account from starving another. Each turn handles at most 200
holdings; a sweep selects at most eight accounts by default (maximum 32). Missed
expiry offsets catch up only within two days, choosing the closest window. UTC
calendar dates and current locked native authority determine each notice. Issued
invoice notices share the pre-payment eligibility checks with renewal funding;
cancellation, pause, revision, anchor or sibling drift suppress the payment promise.

ICANN requires a notice about a month and a week before expiry and one within 5 days
after it. While we hold the name and know its expiry, the 30 day, 7 day and after-expiry
notices go out in every state. Without invoice or auto-renew facts to show, the plain
notice goes out instead. Nothing goes out before expiry while a paid renewal is
unfinished or unconfirmed.
Both rules are in ICANN's Expired Registration Recovery Policy, sections 2.1.1 and 2.1.2. It asks only
the notice after expiry to include how to renew, so the ones before it can be short: what to pay, by
when, and what happens otherwise.

A delivery key binds domain, generation, expiry and reminder window, or the exact
transfer/refund operation. Template render failures are retryable before a keyed domain event claim.
Claims commit before native queue/in-app delivery outside locks.
Acceptance means queued, never delivered. One conditional event update closes the claim.
An open claim is never automatically replayed; staff must inspect native queue/log evidence before any manual resend.
Disabled template or channel preferences suppress that window durably. Missing
templates and temporary channel unavailability alert without consuming a claim.
Render failures stay open until that exact notice is accepted or staff dispose of it.
Check failures require a future staff disposition.

Unknown expiry or price never becomes a customer guess or zero. Missing/held renewal
invoices, unknown cost, immutable per-operation below-cost evidence, unknown payment
time and notification failures create deduplicated retained staff alerts. Domain
details show safe labels.
Inspection runs even with customer delivery off; binding drift alerts and blocks
customer delivery. Successful inspections resolve obsolete evidence alerts without
deleting history. Unknown cost is staff-only; an exact issued invoice remains known
price evidence even if the current retail catalogue is unavailable. Complimentary
pricing gets a month-out support notice and the plain week-out one, never an unfunded automatic-renewal promise;
a missing execution request alerts at the saved due date. Below-cost
renewals remain billable and their known invoices remain eligible for reminders.

Paid transfer notices use the retained verified payment timestamp and current native
funding. They request a missing code before the thirty-day deadline, with one final
week reminder. Credit notices require a recorded native account credit, and never
invent a registry rejection or promise a cash refund. Credits older than two days
alert staff instead of backfilling customer notices.

A reminder with an open invoice says one thing: when Auto Pay charges or tries again,
or what is left to pay and by when. That day is the due date, or the last moment that
still renews the domain once the due date passed or a payment failed. If an unpaid early
renewal invoice closes sooner, the stock reminder asks for payment before `early_close`,
the local closing time. Custom templates still get the regular renewal deadline in `last_payment`.
Once the invoice can close, required expiry notices omit the payment request.
Expired notices do not require a live invoice and make no restoration or automatic-renewal promise.

Reminder progress is kept per account, apart from operation scans.
Paid missing-code and account-credit notices go out while expiry reminder emails are off.

## Contact email verification

A registrar check with a suspension date triggers a notice to the shop customer, then one more
three days before suspension. A first read inside those three days sends just the last notice.
Only a confirmed email suspension sends the suspension notice. No deadline is inferred from
registration, import or a missed date. Unverified alone is quiet. Pending suspension without
a readable date needs action on the domain page, with no dated email.

The encrypted observation keeps the current request and read time. A missed read retains
the warning and invalidates delivery. After 24 hours the next notice waits for a fresh read.
The observation and the five-minute sweep share the same delivery key per domain, generation,
request and stage, independent of expiry settings. Verification ends that request.
Only the registrar can send the link. Its destination, when known, is a search hint.
