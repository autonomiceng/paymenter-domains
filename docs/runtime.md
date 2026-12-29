# Native runtime

For how native service states relate to registrar states, see the [native lifecycle](design/native-lifecycle.md).

Install `Domains/` as the native `Servers/Domains` extension. Run the native extension install/upgrade lifecycle before adding registrar accounts. Installation verifies every retained schema after migration; incomplete history or shape requires restoring the original database and migration history. Rollback and uninstall retain financial records, global reservations, templates and accounts. No automatic retained-data adoption or repair exists.

One boot authority registers the native financial guards, cart admission before invoice binding, authenticated routes, permissions, policies, both navigation collections, paid-invoice work and the minute scheduler. Native server-edit permission includes access to saved credentials in native encrypted settings. Native editors and routes remain unchanged; scoped model guards refuse unsafe writes. Disabling a native server pauses account processing; retained server identities cannot be repurposed or deleted. Legacy Enom processing must be paused before installation; it cannot be re-enabled while this runtime is installed. Returning authority to the legacy extension requires a separately reviewed migration.

**Registrar requests** defaults off. Customer reminder schedules start on ([reminders](design/reminders.md)). Each account page's setup actions require a current permission, one-use confirmation, reason and encrypted before/after audit. Enabling additionally requires a complete account-bound runtime composition, verified credentials, shared atomic cache/session storage and an asynchronous database/Redis queue with retry_after of at least 900 seconds. Run the worker with a timeout above 840 seconds and below retry_after; the unique tick times out at 840 seconds, operation jobs at 300 seconds. Installation alone connects no account and accepts no writes. Provider and database concurrency acceptance remain deployment gates. Turning **Registrar requests** on for a Live account binds it to this site (`live_site`), and that binding never changes.

`RuntimePorts::register` attaches an independently reviewed factory to one immutable account fingerprint. It supplies acquisition, reconciliation, renewal execution/writer/completion and management engine/protocol objects. Every engine retains its funding, identity, generation, current ownership and uncertainty checks. Missing or incomplete factories cannot enable processing. `registerInitialManagedRecordObservations` is the single producer attachment. Native registration attaches separate bounded holding and offer turns. Record discovery additionally requires current locked processing approval and a complete accepted account composition; ordinary domain facts continue to refresh while processing or record checks are paused. The standalone unregistered seam remains a tested no-op.

Run native queue workers and `schedule:run` on one shared deployment. The minute scheduler dispatches one unique runtime job. Each producer scans at most eight accounts from actual account membership. Operation and billing pages hold up to 25 rows per account. After the ring, holdings and offers share a 30-second window to start groups across accounts. Each started group keeps its own request timeout. The queue that ran last goes second next time. The two share up to 40 calls per account, reduced to 23 when a sent request needs a check. Price publication works in batches while time remains. One durable scan position per producer/account advances before entering the next producer, account or row; reordered transfer pages retain unentered IDs. A completed ring rotates its start; interruption resumes at the saved successor. Operation and reminder accounts retain 60s and 300s pacing. The 780s tick checks row entry and reserves registrar wire envelopes before starts (holding 250s, feed 255s, balance 25s, public checks 45s; native DNS calls cannot be interrupted). Money rows enter inside the 780s budget and can use the 60s finish reserve for their existing bounded gateway calls; this is not an all-exchange guarantee. Interrupted receipt preparation is a read; a later visit through the durable scan resumes it without a duplicate posting. Observation, catalogue refresh, publication, renewal billing, transfer deadlines, automatic credits and reminder inspection each retain their own eligibility checks. Operation and receipt scans revisit retained facts, including paid invoices whose callback never arrived. Pending checks follow their saved read calendar; unpaid or missing-code orders wait for their actual input. Unique operation jobs bound backlog. Authority drift records a durable staff alert without adding failed jobs. Jobs carry only an operation locator and re-read authority. Unpaid acquisitions close after the account's unpaid hold (default 60 minutes) unless money is moving or staff review is open; missing transfer codes wait without being converted to permanent holds. Read-only observations and financial reconciliation continue with processing off when credentials remain readable. Physical reads, registrations/contact-profile writes, renewals and management exchanges share the same limiter. Acquisition and renewal reserve physical capacity before sealing; unsealed acquisition capacity refusals retain their original claim and retry at most five times inside the original five-minute execution window before a refundable hold. Expired or exhausted local claims require a refund rather than staff re-queue. Background reads stop at 48 per minute. Enom counts them separately. NameSilo shares 60 across origins, leaving 12 for interactive work.

A deployment that deliberately disables the full `domains-runtime` schedule may
call `RuntimeWork::tickOperations()` once per minute instead. Do not run both
entry points: they share the same durable producer, account and row positions.
The narrow turn dispatches existing operation rows,
including transfer payment admission, with the same eight-account/25-operation
bounds and unique jobs. Worker execution retains payment, processing,
accepted composition, identity and physical-send checks. It does not run domain observations, domain/price scans, billing, missing-code
expiry, reminder sweeps, public checks or registrar balance reads. It does close
unpaid orders past the hold, recover rejected returns through the same bounded
refund scan, and credit money that reaches a closed order whose invoice stayed
cancelled: all send nothing to the registrar, and a customer must
not wait on the full runtime for them. Operation
completion and its required notices still run through the ordinary worker path.

The account page shows the last completed operation turn, current binding status and saved wire usage. Unresolved notification claims show on the domain page. Compare rotation lag with account count; inspect failed native queue jobs before retrying. After twenty fast management observations, uncertain sealed requests continue read-only recovery at most once every six hours through the account read allowance. Staff Check status can make one real read after fifteen minutes since the last reserved read; a busy allowance, outage or recent read gives a plain retry step. Neither path resets or replays the original send. The first twenty completed reads remain immutable; a monotonic recovery reservation and the latest recovery result keep subsequent evidence bounded. An expired scheduler lock does not authorize an uncertain registrar write. Restore the original binding rather than rebind retained history. Notification check review records independent inspection; a continuing failure reopens the alert. Notification handoff review records independent staff inspection and never releases or resends the original claim. Render/check failures remain retryable before handoff; uncertain handoffs never replay automatically.

`Domains hook unavailable.` describes missing listeners in the process that logged it.
New registrations and transfers wait when executed there; a healthy worker can pick them up.
The warning records missing event names, console/HTTP mode, PID and a command name or matched
route template. Arguments, query strings and route parameter values are excluded; unmatched
paths appear as `[unmatched]`. An optional deployment identifier comes from `app.release`,
then `RELEASE_ID` (1 to 128 letters, digits, dots, underscores, colons, plus or minus signs).
An affected operation logs `Domains paid operation deferred: required Service listeners missing.`
once per operation per process, including its ID and the same context. Deferral changes no
operation or financial state. Registrar account pages and domain facts describe only their current process.

Paid missing-code and actual account-credit notices work with optional schedules off. Native notification preferences and template/channel switches still apply. Queue acceptance is not delivery confirmation.

Themes can use the read-only `NativePresenter` singleton:

- `service($owner,$serviceId)` and `services($owner,$ids)` (maximum 250) return safe owned DTOs keyed by native service ID, requiring both native and ledger ownership.
- `invoice($owner,$invoiceId)` returns DTOs keyed by exact retained native invoice-item bindings; unrelated or transferred lines return no DTO.
- `invoiceHistory($owner,$invoiceId)` returns what happened to each of those domains, newest first, as the customer's History shows it: `kind`, `outcome`, `title`, `lines`, `at` and the `invoice` as name and link.
- `checkout($owner,$cartItem)` returns canonical name, neutral registration/transfer label, term, holding-account renewal quote with its term (`$10.40 / year`) and a neutral owner/current-cart-scoped edit URL. Editing updates the existing native cart line through fresh admission rather than adding a duplicate. Missing quotes stay unavailable.

Owner forms check at most 100 domain requests that are open or concern money, and 100 related payment rows; above that they expose no action. Free changes that ended do not count. Mutation authority still checks complete locked history.

`OwnedDomain::renewalDue` is the pending issued renewal invoice’s due date; `expiry` remains the registrar-confirmed domain expiry. No-action held registrations display “Processing.” Customer actions can still require “Needs attention.”

`Contracts/Reads::plannedRenewals($owner, $domainIds)` takes up to 250 domain ids and returns one entry per owned domain, keyed by id. The domain, service and order must all belong to the owner. Ask for the whole page together.

- With `state=planned`, `planned_issue` and `planned_due` are the site's calendar days for the current term's next bill. If the issue day passed, the estimate assumes billing runs today and gives the same notice as a late scan.
- `charge_state=planned` gives the first planned card day in `planned_charge`, on the gateway's calendar or at issue for immediate collection. `none` means no card charge is planned for this new bill. `unknown` includes a saved agreement whose gateway cannot confirm a usable card identity locally.
- Only when today's credit alone removes a planned card charge, `credit_cover` gives `currency`, `balance_minor`, `invoice_minor` and the card day `charge_without_credit`. Otherwise it is null. Two bills can each show the same balance even if it only covers one of them.
- With `state=none`, `reason` is `auto_renew_off`, `cancellation`, `renewals_stopped`, `transferred_away`, `deleted`, `departed` (no details), `departure_review`, `complimentary`, `not_managed`, `paused`, `too_late` or `existing_renewal`. For an existing renewal, read its own invoice and payment status. A stop on future billing can leave an issued bill payable.
- With `state=unknown`, `reason` is `late_renewal_check` if a late bill still depends on a fresh grace check, `term_unavailable` for missing or stale renewal evidence or `unavailable` for other missing facts such as the confirmed expiry or invoice settings.

All days are `Y-m-d`. Absent days and a planned bill's `reason` are null. Each estimate uses the current settings, saved method and balance independently. The read reserves no credit and authorizes no payment. It shares account and server settings across the page. Local eligibility checks can add a fixed cost per registrar account. The cycle reader checks older replacement evidence in groups of 100.

Initial DNS/SRV inventories unlock editing only after a complete current-identity check. Ordinary active checks run daily after acquisition follow-up; failed record discovery is held until an audited staff resume. The staff domain view shows the current hold reason. Customer DNS/SRV lists use numeric name order, with SRV source indexes restored in that same order; canonical evidence digests are unchanged.

The native producer seam is owned at registration and runs independent holding and offer producers; deployment code registers account port factories, not another producer. Port factories must be pure and perform no I/O: acceptance is checked within both locked observation windows. Customer recovery notes and staff alerts also recognize stopped current-generation/current-phase scheduled jobs; stale jobs do not hold the current domain. Staff alerts link to the bound registrar request and name its existing Resume scheduled reads action, with administrator guidance when no current request exists.

Each registrar account page (Domains → Settings → Registrars) shows its go-live facts in its sections
and System checks, from saved local facts only, without constructing provider readers or
executors. Transfer and renewal acceptance remain independent. Registration and management follow Registrar requests.
Runtime diagnostics use bounded reasons and numeric locators. Expected ineligibility uses an
atomic per-producer/reason UTC-day slot on supported shared cache stores; local or unavailable
stores keep these notices quiet. Unexpected failures remain warnings. Candidate filters exclude
offline or invoice-less display work from billing, transfer payment and timeout guards; retained
reconciliation and refund selection remain independent, including recovery after invoice loss.

Import admission reads the latest complimentary setting with a current locking read while holding the existing customer lock. The ordinary refund worker also closes a narrowly proved complimentary registration refusal: its Paid zero receipt stays intact, with no credit, refund or registrar replay. Staff with current secret-metadata access can see the validated, fixed registrar diagnostic on the request; it grants no return or replay authority.

## Go-live reviews

These deployment and request checks have no page; review them before turning processing on.

- Installation and retained authority: verify native installation and conversion history; pause legacy registrar processing. Restore retained ledgers rather than rebinding them.
- Shared worker: use atomic Redis/database/memcached cache and sessions, an asynchronous Redis/database queue with retry_after ≥ 900 seconds, worker timeout > 840 and < retry_after, and a running scheduler. A scheduled job whose worker was killed runs once more after retry_after and leaves no failed job. Review failed jobs before retrying.
- Write acceptance and transport: verify USD balance, batch route, exact terms and a 25 to 86400 second account interval: the time one paid write, or a free change without a clear answer, keeps the account to itself. Require cURL/TLS/CA support, TLS key logging disabled, fixed HTTPS origins and bounded deadlines and bodies.
- Runtime composition: supply account-bound acquisition, reconciliation, renewal execution/writer/completion and management engine/protocol. Registered factories alone do not prove provider acceptance.
- Contacts and setup: require approved contact creation with exact non-default profile readback, fresh proof shared by preflight and protocol, valid frozen contacts, registry fields and nameservers. Transfer contact recovery needs explicit review; stopped unsent input cannot be reopened implicitly.
- Checkout and funding: require a fresh eligibility token, current seller and native mapping, one name in USD with no options, and the exact fully paid native invoice line. Display fixtures and offline provenance cannot fund work.
- Transfer policy and codes: verify accepted transfer endings, one-year terms, provider transferability and RDAP age/lock policy. The owner submits the code via POST. After 30 days, only definitely-unsent missing-code work can time out and credit once.
- Prior outcomes and history: validate current claim, seal, funding and generation. Reconcile possibly sent work using accepted action-specific history, unique original charge and owned expiry; at most five covered polls. Never replay an unresolved purchase.
- Renewal acceptance: independently accept renewal USD/route/interval and any grace capability. Require owned expiry, known cost and registrar balance. Management has no acceptance of its own: it needs Registrar requests on, the composed engine/protocol, active authority and complete readback.
- Reminder delivery: approve the optional reminder schedule and verify native channels, templates and preferences. Required paid-code and account-credit notices remain active; uncertain handoffs need staff inspection.
- Domain imports require verified native prerequisites, ownership, provenance and reviewed adoption proof before enabling `domains.adoption.enabled`.
- Enom identity: set `domains.enom_identity.environment` to `test` or `live` before extension boot to allow identity and balance reads. This does not turn on prices or processing.
- NameSilo: set `domains.namesilo_account.environment` to `test` or `live` before extension boot, then use Connect. NameSilo does not confirm account ownership. See [local enrollment](design/local-account-binding.md) and, for Live, [Live approval](design/live-activation.md).

Domains publishes `Renewal/Cycle/AutoPayAuthorization`: `renewalAutoPayContext(invoiceId)`
returns integer `service_id`, `agreement_id`, `operation_id`, `generation`, string
`operation_key`, and Unix timestamp `cutoff` (due at midnight for collection at issue), or null.
With due-date collection the issuer freezes `timing` (first instant, time zone and
invoice day) and a cutoff 48 hours before the registrar deadline. If that deadline
moves earlier, permission ends earlier too. The first charge and every retry must
fall strictly before the cutoff. Read outside transactions. The gateway calls
`renewalAutoPayStillAllowed` again under payment locks before confirmation.
Keep a compatible release installed until these schedules end. Older versions
refuse grants with `timing` and `stop_at`, so customers may need to pay manually.
The frozen agreement, gateway and AE consent count must still match. Off then On
does not revive permission. The calendar reader uses saved dates, not retail quotes.
After native credit, new ordinary scheduled debt passes to AE Stripe after commit.
The gateway owns reservations, recovery, notices and retries. After a temporary
decline it can retry up to three times before the cutoff. Due-date schedules keep
their original retry interval. Older due-date schedules without an interval allow
one retry after 48 hours. Collection at issue keeps 48-hour intervals.
Manual, late and unsupported debt stays payable without automatic collection.
The minute worker checks for missed starts until the cutoff. The gateway ignores
invoices it already started.

Corrections are queued from frozen original details with deterministic operation keys.
A sealed management request is only read back. A proved unsent preparation can retry
five times at least 15 minutes apart; uncertain sends never get a second write.
Native financial corrections remain on the sealed predecessor when an unsent renewal retries the same
paid debt (at most three retries, 15 minutes apart, before ordinary expiry).
An exactly refunded ordinary renewal can authorize replacement automatically; grace
renewals retain the existing reviewed exceptions.
A retry is a new attempt row on the same request step, numbered by its `ordinal`; the request
keeps one row per invoice item and action (`domains_operations` unique key). `OperationWriter`
alone adds attempts, and an attempt's identity and frozen terms never change.

For an Enom registration or renewal with a lost reply older than 24 hours, the request
page's **Record answer** action requires its own permission and a current review. The system cannot settle a missing reply beyond its proved history
window; staff must obtain Enom's final answer for that account and exact attempt.
A sent Enom renewal that kept its order number gets the same action once its checks
stop at the read limit; every completed check counts, whatever the reply. A processed
order number unlocks exact readback only. Not processed returns the original payment
once as account credit, and is refused when a check already saw a matching charge or
a later expiry. The case number is optional. The encrypted request evidence and account
audit retain who recorded the answer and the original attempt hash.
Neither answer authorizes resending the original request.

Registration retail uses the first registration year plus the annual renewal retail for each additional year. Each annual input is rounded before summing; the independently quoted selected-term registrar cost still bounds the sale. Installation republishes older retail rules locally, preserving native plan and price identities, observation ages and issued invoices. Unpublished own rules stay closed; a failed TLD rolls back and defers its publication while healthy siblings and new-account installation continue. Normal guarded catalogue work can retry it. `domains:price-match --json` reports eligible catalogue terms and native price mismatches without repairs or registrar reads. Mismatched terms stay hidden; warning failures cannot withdraw healthy terms or fail a completed feed turn.

The TLD page starts and stops new sales while preserving the saved transfer choice and longest term. Existing holders keep renewal support. Registrar selection records intent; current facts, cost and native price checks still decide availability. Registration and transfer have separate public tabs, and each year choice shows its total. A storefront handoff never reuses a cart owned by a different current user.

To turn off or delete the template used for new registrations, select a replacement under Domains → Settings, "Default nameservers", first.

## TEST setup commands

For demo and local sites only. The commands come from `tests/Support/demo-console.php`; the package does not ship
them. Each command refuses on a production site, when `domains.enom_identity.environment`
is not `test`, and on a server that is not an enabled Domains server or holds a live account; the refusal names
the fix. Credentials are read as one JSON object from standard input. Every setup change goes through the
reviewed staff writers in the name of `--staff=<email>`.

- `domains:test-configure <server>` verifies and saves Enom TEST credentials; `domains:test-enroll <server>` connects
  a NameSilo OTE key. Repeating either with the same credentials changes nothing.
- `domains:test-prepare <server> com:10 ...` reads the account feed and each named ending's facts once, then turns on
  the TEST renewal and management reviews and processing, saves the demo value of each site rule nobody has saved,
  and sells each named ending with no seller yet. With `--first-free` it sells only the first named ending that no other account has as its
  seller, paused sales included, and prints which one.
- `domains:test-rules` saves the demo rules under Domains > Settings: price age, unpaid orders, renewal invoices, early and
  late renewal and reminder emails. It names no server, because the rules cover every registrar account. Repeating it
  changes nothing.
- `domains:test-catalogue <server>` turns on TEST transfers and sets up sales for every ending in the account feed that
  no other account sells: registration and transfer at every term, or registration alone where the terms refuse
  transfers. Endings it already sells are widened, so a rerun restores the full catalogue. The catalogue worker
  reads the facts new sales lack. For NameSilo it first checks one name on each ending, 12 to a list; an ending whose
  check gets no answer is not sold, and its sale stops if it was on sale.
  When no check answers, it refuses and changes nothing. It prints one JSON summary listing each refused ending
  with its reason. Run it for each TEST account; the first run claims endings both accounts price.
- `domains:test-refresh <server>` reads the account feed and each sold ending's facts once; a failed, deferred or
  busy read refuses and is not retried.
- `domains:test-readiness <server> [--json]` reports saved facts and one check per setup step without registrar
  requests, for at most 25 sold endings. `domains:test-proof <server> [--also=<id>]` prints the paused-site digest,
  whether nothing runs and each open request with whether it was never sent, reading at most 1,000 rows per table;
  when the site cannot pause it exits 1 and names the fix.
