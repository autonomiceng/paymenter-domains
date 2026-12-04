# Native lifecycle contract: Option E

Decision: 2026-10-19. **Pure Option E:** native Active means paid native billing state.
Registration, contacts, transfer progress and registrar expiry remain Domains-owned truth.
No fifth native status, detached acquisition invoice references or owned credential store is planned.

This is the target contract, not completed cutover evidence. Source citations were checked at
Domains `810f777` (D, paths relative to this repository) and Paymenter 1.5.9
`ee729f7d99ac18942625b79f3f93d8d8b21255e8` (P, paths relative to upstream).
These are evidence revisions, never runtime version gates. This decision supersedes older
completion-tied native activation, finite-stock withdrawal and native-server-admin secrecy
requirements in [storage](storage.md) and the current [runtime description](../runtime.md).
The implementation gaps and removal gates below remain mandatory.

## Native billing and owned registrar state

Native Active does not prove a registered name, ready contacts, completed transfer or permission
to spend. A paid registration can be held and a paid transfer can remain pending for days.
Paymenter exposes four native statuses (`P/app/Admin/Resources/ServiceResource.php:82–91,202–210`).
The owned domain ledger, operation evidence and confirmed provider expiry remain authoritative;
acquisition reconciliation establishes owned active/expiry/revision/billing-anchor together
(`D/Domains/Operations/Reconciliation/AcquisitionSettlement.php:30–41`). Funding still requires the complete
invoice's current net succeeded payments and frozen identity, independently of native Active
(`D/Domains/Money/Native/InvoiceFunding.php:62–73,121–150`). Claims, setup, generation and prior-outcome
checks remain required; a native status or callback grants no registrar execution authority.

Customers see the owned Domains list/detail, contact setup and transfer-code progress; native
service actions expose Manage domain and Domain status when native Active makes them available
(`D/Domains/routes/owned.php:13–17`; `D/Domains/Services/OwnedDomains.php:17–75`;
`D/Domains/Domains.php:33–36`; `P/app/Livewire/Services/Show.php:41–61`). Staff use
Domains → Domains and Registrar requests, which show owned status, confirmed expiry and request
state/reason (`D/Domains/Admin/Resources/DomainResource.php:19–23,39–46`;
`D/Domains/Admin/Resources/OperationResource.php:15–19,31–49`). Native billing labels must not
be interpreted as registrar completion.

## Paid path, wake-ups and accepted mail timing

Keep the native paid loop unchanged: `P/app/Observers/InvoiceObserver.php:45–51` runs
ProcessPaidInvoiceService after commit, then emits Paid. Its Service-referenced items call
RenewServiceService; ServiceUpgrade and Credit siblings keep their native processing
(`P/app/Services/Invoice/ProcessPaidInvoiceService.php:18–49`). Initial acquisition items keep
their Service references. Owned renewal items retain their separate null-reference billing path.
RenewServiceService queues CreateJob for Pending or UnsuspendJob for Suspended, then calculates
expiry, sets Active and saves (`P/app/Services/Service/RenewServiceService.php:18–28`).
The managed expiry observer must neutralize that calculated date before SQL.
Renewal credit follows Paymenter's global 'Use credits automatically' setting, mirroring CronJob::payInvoiceWithCredits.

Domains create/unsuspend only wake existing eligible work; suspend/terminate are no-ops
(`D/Domains/Domains.php:28–32`). Never create a new obligation, release a hold, replay a seal or
infer success from these hooks. Current service wake-ups select queued/awaiting-payment/code
operations, excluding held work (`D/Domains/Services/RuntimeWork.php:13–19`). Paid-event and
bounded scheduler recovery remain independent (`D/Domains/Services/Runtime.php:62–63`;
`D/Domains/Services/RuntimeWork.php:44–55`). Early synchronous jobs, queue failures, duplicate
Paid/manual create and late jobs after refund must all be qualified before removing the override.

CreateJob tries once and normally sends the native activation notification after the wake-up;
UnsuspendJob wakes without that notification (`P/app/Jobs/Server/CreateJob.php:21–44`;
`P/app/Jobs/Server/UnsuspendJob.php:20–38`). Its success means wake-up, not registrar success.
The native “Service activated” timing is accepted even before setup or registrar confirmation.
Recommend neutral subject/body through the admin's shared `new_server_created` template settings
(`P/database/seeders/EmailTemplateSeeder.php:143–163`); this also changes hosting wording.
No template code override or new completion mail is required. Repeated manual create may repeat
mail; scheduler recovery does not repair missed native activation mail. Owned missing-code,
expiry and account-credit notices keep their independent evidence rules.

## Null expiry and the reduced native editor

On **updating**, silently map every managed native `expires_at` write to null, staff included.
The guard also normalizes ordinary saving. Active exact-object grants are checked before route
queries and already plan a null expiry.
Exception: unsupported instance increment/decrement with non-null expiry extras is refused
and logged. Eloquent passes the original extras straight to its query builder **after** the
updating event, so changing model attributes cannot clear those SQL values. No native Service
numeric caller exists in the qualified upstream; numeric updates without expiry extras continue.
Do not replace this narrow refusal with post-SQL compensation or global interception.

Unsupported privileged installed-PHP limits: slice 2 does not authorize instance numeric price
extras, and numeric ServiceCancellation identity reassignment is outside the guarded contract.
Eloquent passes the extras to SQL after the model events fire, so those events cannot reliably
identify an arithmetic reassignment destination. Native Paymenter has no numeric Service or
ServiceCancellation caller; its numeric writes affect stock, credit, affiliate counters and rate
limiting. Cancellation creation and ordinary reassignment remain guarded. No interception is added.

The scoped saving/updating implementation is `D/Domains/Services/NativeExpiry.php`;
`NativeDomainGuard::boot` and `NativeIdentity::boot` register it before their own save guards.
Scope original and proposed native identities/routes before applying the guard; native writes
must not escape by changing an ID or parent. Validate and clear pre-existing non-null managed
dates during qualification. SQL date comparisons do not select null, excluding these services
from native invoice, dated suspension and termination queries
(`P/app/Console/Commands/CronJob.php:53–55,171–194`). Domains-owned confirmed expiry and renewal
billing therefore remain necessary; null does not itself cancel a registrar registration.

Use the native Edit Service page without Filament header-action blocking or button disabling.
Scoped model guards refuse only unsafe deletion, identity/parent/config change, unsafe paid
in-flight cancellation, or a non-engine price change; log the refusal and tell staff. Other
native saves and the ordinary paid loop continue. Provide one scoped public render-hook notice
on managed Edit Service: “This is a domain; manage it on the Domains page.” Final UI wording and
screenshots belong to its implementation slice. No global Livewire interception or route remap
is an acceptable replacement.

The native form still requires expiry for Active recurring services
(`P/app/Admin/Resources/ServiceResource.php:97–100`): blank expiry fails form validation;
a typed date can pass validation and is discarded on update. This is an accepted reduced
editing capability, not a promise of normal native lifecycle editing. Native Recalculate Price
still derives an acquisition-plan price (`P/app/Admin/Resources/ServiceResource.php:124–150`),
so use owned audited **stop/resume renewal** and **retire unpaid acquisition** actions. Both are
implemented. Renewal prices follow TLD prices: each renewal invoice uses the price on its issue date.
See [acquisition retirement](acquisition-retirement.md) for its separate proof and audit.
There is no owner-change action.
Since slice 2, every ordinary native price change requires an owned audited transition, even
when its amount equals current retail (`D/Domains/Services/NativeDomainGuard.php:130–131`).
Private exact-object projection authority selects the locked Service and planned values.
Native editor subclasses and route interception have been removed. Scoped model guards
remain the write boundary; the native form-validation limitation above still applies.

## Publication, cancellation and money after closure

All managed product stock must be null, including withdrawn offers. Migrate old zero/positive
values and refuse finite-stock configuration. Withdrawal removes acquisition prices, retaining
product/plan identities; acquisition admission rechecks owned publication, seller, acceptance,
price and eligibility under locks. `NativeCatalogue` creates and withdraws products with
null stock; `NativeStock` guards finite-stock saves and migration 000016 normalizes retained
stock. Native increment/decrement preserves SQL null, so cancellation cannot revive a
withdrawn offer or throw because of managed stock.

Native unpaid cron may cancel old Pending acquisitions without a paid invoice and cancel their
reachable pending invoices, including a shared hosting invoice. That native mixed-invoice policy
is accepted (`P/app/Console/Commands/CronJob.php:124–138`). Native bulk invoice cancellation does
not emit individual model events. A Service after-commit wake and the bounded runtime cursor
inspect owned retirement; cancelled native status alone is not release/refund proof.
Retirement requires positively proven definitely-unsent, unfunded acquisition history and no provider/charge/claim
ambiguity. Partial, processing or late money stays for review. `AcquisitionRetirement` and
`UnpaidAcquisitionProof` implement the separate unpaid release path without an account-credit
marker. Staff retirement requires a fresh reviewed reason; automatic retirement additionally
requires native service and invoice cancellation. Both retain the audit and cancellation intent.

Refuse unsafe paid in-flight ServiceCancellation creation **before** its queued side effects,
and unsafe native status changes, by locked state/proof regardless of caller. The native
immediate listener queues termination, cancels the service and pending invoices
(`P/app/Listeners/CancellationCreatedListener.php:15–30`), while acquisition funding rejects
cancellation records/cancelled services (`D/Domains/Money/Native/InvoiceFunding.php:66–71,131–133`).
Allowing that mutation can strand reconciliation; a terminate no-op alone is insufficient.
Unpaid Pending acquisition cancellations normalize to immediate before native persistence.
For completed holdings, end-of-period cancellation means **stop future renewal**, never registrar
deletion: null expiry cannot reach dated termination, and the cancellation record stops owned billing
(`D/Domains/Services/DomainBilling.php:93–99`). Preserve already-paid obligations for their
existing evidence-based disposition; stopping renewal does not authorize a refund.

Late money or re-payment can set even a cancelled native service Active unconditionally;
cancelled→Active queues no CreateJob (`P/app/Services/Service/RenewServiceService.php:18–28`).
Record a durable discrepancy for staff review, keep terminal/refunded owned state non-spendable,
and never reopen a released reservation or automatically credit excess money. Do not throw in
the ordinary paid loop and block hosting/Credit siblings. Closed acquisitions retain an
immutable payment snapshot; after-commit checks and the fair runtime sweep record distinct
late-money or native Active
discrepancies for staff review. They never reopen registrar work.

Refunds keep their gates: current full signed funding, the exact eligible line, return proof and one
atomic account credit/refund marker. `RefundProof::requireReturnable` owns return proof: definitely-unsent
negative proof or, after a send, the registrar's matched final negative answer
(`D/Domains/Services/RefundProof.php:17–85`). A paid sent-purchase return starts only from staff review;
an unsent one may start automatically, such as a transfer code timeout, and may go back to the original
payment (`D/Domains/Money/Returns/CreditsRejectedRequests.php:99–103`; `D/Domains/Services/TransferInputs.php:181–201`).
Acquisition credit rejects the owned acquisition and cancels its native service
(`D/Domains/Money/Returns/CreditsRejectedRequests.php:130–134`; `D/Domains/Services/NativeDomainGuard.php:218–225`).

## Credentials and unsupported native features

Keep credentials in native encrypted server settings, encrypted before first save; no duplicate
store or credential migration. Verified rotation must preserve the immutable account identity
and pauses processing (`D/Domains/Services/AccountBindings.php:43–48,157–177`). Native encrypted
settings decrypt on retrieval and Edit Server fills every setting into form state
(`P/app/Events/Setting/Retrieved.php:19–26`;
`P/app/Admin/Resources/ServerResource/Pages/EditServer.php:23–29`). Native server-edit admins
therefore have registrar-secret access, the accepted native secret-key boundary. A placeholder
is not secrecy; do not claim otherwise. Retain Registrars page permissions, redacted diagnostics,
account/site binding and verified configuration. A credential digest mismatch holds processing
until verified reconfiguration (`D/Domains/Services/AccountBindings.php:139–153`); native edits
are not identity verification. Preserve key/decryption and retained-history rotation requirements.

Native gateway subscriptions/billing-agreement enrollment for domain services, ServiceUpgrade
flows and owner changes are unsupported. Null expiry does not make subscriptions compatible
with owned renewal invoices. Native billing-method writers remain exposed
(`P/app/Livewire/Services/Show.php:65–82`;
`P/app/Admin/Resources/ServiceResource.php:153–182`); scoped public admission/write guards and
qualification must close those paths without header-action blocking. Catalogue mapping already
refuses upgrade/config links; keep forged-item/import admission checks and immutable ownership.

## Ordered replacement slices and deletion gates

These Option E slice numbers are separate from the original implementation-plan numbering.
Slice 0 records decisions only. The original/proposed identity classifier and ordered locks
in slice 1 remain a prerequisite; no completed slice-1 qualification is claimed at this base.
Keep the existing upgrade rules in [extension conventions](../paymenter-extension-conventions.md#keeping-paymenter-upgradable):
public surfaces, guards at the write, required-capability checks and test-only sha256 tripwires;
no core edits, global interception or runtime version gate.

- **2:** replace broad projection bypasses with exact-object field/value/expected-state authority
  for initial, pricing and refund writers; preserve funding/terminal checks and native status writes.
- **3a:** qualify scoped updating expiry, reduced-editor notice, unsafe mutation/cancellation
  refusals and owned audited stop/resume controls. No removal-only cleanup here.
- **3b:** migrate all stock to null; qualify publication/admission, unpaid/shared-invoice cron,
  bounded unpaid retirement/release, late-money discrepancy and durable sweep. Preserve uncertainty.
- **4:** qualify the untouched native paid path and wake-only hooks together with both 3 parts:
  mixed hosting/domain/Credit, early/sync/duplicate jobs, setup holds, long transfers, failed
  registration, refund and re-paid/late-job terminal behavior. Retain the owned renewal engine.
- **5, removal only:** delete the ProcessPaidInvoiceService binding
  (`D/Domains/Services/NativeDomainGuard.php:21`) and `D/Domains/Services/ManagedPaidInvoice.php`.
  Gate: slices 1–4 qualified together on baseline/candidate, including safe paid cancellation
  and nonthrowing ordinary paid/cron writes. Preserve completion's funding validation if its
  redundant native activation (`D/Domains/Money/Native/InvoiceFunding.php:75–78`) is later removed;
  do not bundle that behavior change into this removal.
- **8:** qualify native Registrars page/server-create installation, permissions, native encrypted
  settings/payload exposure and health under pure E, after 3a. No owned-storage dependency.
- **9, removal only:** after 5 and 8, delete native route remaps and registration
  (`D/Domains/Services/Runtime.php:42–48,54`), Livewire EventBus mount/hydration guards
  (`D/Domains/Services/NativeServerGuard.php:22–29`) and all three `D/Domains/Admin/Secure*`
  classes. Qualify native route caches/stale pages and health without those dependencies.
  Retain scoped lifecycle/account guards and legacy Enom writer exclusion
  (`D/Domains/Services/NativeServerGuard.php:30–49`).

The sequence above records the original qualification and removal gates; implemented
retirement and cutover results are described here and below. Owned credential-storage/migration
slices 6–7 are dropped. Global TrimStrings exceptions have already been replaced by owned raw
POST decoding (`D/Domains/routes/owned.php:7–12`); do not reintroduce them. Passing current
offline suites is not Option E cutover, provider, installed UI or database-concurrency acceptance.

## Lifecycle guard qualification and cutover

Run `php artisan domains:native-expiry` to validate retained managed native dates. A nonzero
exit means dates remain; it changes nothing. With processing paused and native workers drained,
run `php artisan domains:native-expiry --clear`, then validate again before restarting workers.
The explicit command reclassifies each locked service, logs each cleared ID, leaves hosting
and provider-confirmed dates untouched, and is idempotent. Privileged raw/quiet/bulk writes can
still reintroduce dates; repeat validation after maintenance. Installation never silently repairs data.

Cancellation protection uses a retained owned intent before an allowed unpaid native write.
This closes payment/claim admission between creating and the native INSERT. A failed native
INSERT can leave the service safely held; no timeout or resume acknowledgement clears that
intent. Paid and attempted acquisitions require original terminal proof; a succeeded/rejected
label alone is insufficient. Missing protection schema refuses only lifecycle mutation, with a
clear upgrade message. Active native paid-loop saves remain available. See
[native intent storage](native-intent-storage.md). Owned renewal controls are described below.
For a holding without an acquisition row, cancellation checks the current billing anchor and its original renewal completion evidence. Staff-adopted holdings use their verified adoption authority.

## Owned holding controls

Domains staff with Manage domain operations and the specific holding permission can
stop or resume one holding. Each reviewed action requires a one-line reason, checks a 15-minute
actor/domain/action snapshot under the ordered holding locks and appends encrypted before/after
evidence. A stale, replayed or revoked review refuses; 100 retained entries pause further changes
until a reviewed retention mechanism is available. No audit entry or cancellation intent is erased.

Future invoices use retail current at issuance, including the existing retained-price rules.
Stop prevents new paid and complimentary renewal obligations; issued debts remain payable and
issued paid and complimentary obligations keep their existing evidence-based execution path,
including registrar spending. Hold an unsent request before stopping to prevent that spending.
Stop controls domain-expiry renewal billing; separately requested privacy purchases and renewals
remain available. Native end-of-period rows
have the same future-only meaning. Resume may delete only reviewed end-of-period rows; immediate
cancellation and retained acquisition intent require review and cannot be cleared here. Neither
action sends a registrar request, deletes a registration or changes registrar auto-renew.

Owner change, native subscription/billing-agreement enrollment and upgrades remain unsupported.
Unpaid acquisition retirement uses its separate reviewed action and proof; holding controls
do not authorize it.

Native cancellation edits/deletions keep Paymenter auditing when native auditing is enabled;
owned actions additionally require their retained review reason. Disabling native auditing is
a privileged installation choice. Original sent renewal reconciliation ignores later native billing lifecycle
changes while retaining original identity and full-funding checks. An unsent paid obligation
with immediate cancellation stays held for its existing evidence-based refund/review path;
no automatic refund or registrar request is inferred. Management readback already bypasses send
eligibility while retaining its original binding checks. Existing-debt reminders continue;
month-out notices promise no new invoice while future renewals are stopped.

## Paid-invoice override removed

Slices 1–4 passed together with the retained adapter and the unbound native processor before
slice 5 removed the binding and adapter. Native Active means paid; owned request state and
registrar expiry remain authoritative. Ordinary native paid/cron writes continue and unsafe
paid in-flight cancellation remains guarded. Completion's fresh funding checks and native
activation projection are retained. This supersedes the historical paid-adapter description
in storage; remaining native paid internals stay pinned by test-only upgrade tripwires.

## Native editors restored

Slice 9 removes all Secure editor classes, native route remaps and global Livewire
mount/hydrate interception, including the temporary qualification switch. Scoped
installation, lifecycle, identity and legacy Enom observers remain. Native cached routes
and open native pages retain their ordinary editor classes. Prior Secure-class route
caches must be rebuilt and old editor pages reloaded during the drained deployment;
see [native server settings](native-server-settings.md). Historical removal gates above
are superseded by this qualification; native Active still means paid, and owned registrar
state and confirmed expiry remain authoritative.

Native Edit Service handles refused identity, price and delete writes with a danger
notification and public Filament Halt, scoped to that native page, its record and the
matching Save/Delete context. No service or ledger change is saved and no deletion
occurs. Other writers keep the original guard exception and message. Required feedback
capabilities are checked locally; the Registrars page reports missing capabilities while
the guard continues to refuse unsafe writes.

Recalculate Price keeps the native draft-only behavior and its native success notice.
It changes no stored price. Saving a changed recalculated price is refused with the
same guidance as a manual price edit. The native Active expiry
validation limitation above remains unchanged. Native service deletion does not pause
account processing; native server deletion retains its separately reported pause.

On an Active service, native Delete first runs the extension terminate step (a Domains
no-op) and records its native terminate audit event before deletion is refused. The
service, domain and processing are unchanged. The native Delete confirmation stays
open after a refusal, which is Filament Halt behavior. Repeating Delete is refused again.

Refusals from the Properties and Configs tabs and from Services list bulk delete still
raise the original guard exception. Handled feedback for those paths is follow-up work.
