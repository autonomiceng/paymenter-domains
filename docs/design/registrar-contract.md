# Internal registrar contract

Immutable typed values and the driver seam between Domains and the registrar adapters.
`RegistrarDriver` exposes named read/reconcile methods with an explicit bound context.
`AdmittedRegistrarDriver` is the writer interface for registration and transfer. Both methods use `AdmittedOperation`;
no generic execute/command/parameter map exists. `Registration/Execution/RegistrationBridge` implements the writer
interface over each registrar's named registration protocol.

## Identity, requests and capabilities

`AccountBinding` fingerprints registrar/server/environment/stable account identity. It stores no
credential or raw account identity. Construction validates shape, not provider ownership; positive
account acceptance is `AccountBindings`. Credential rotation must retain stable identity.
A native server cannot be repurposed once referenced. `RequestContext` fixes binding, origin and
deadline, with a shared mutable `RequestBudget` token counter and an engine-selected clock. Drivers must claim a token before
**each** wire request; binding/deadline refusals consume none. No endpoint/credential lives here.

Query terms are explicit and do not establish eligibility. Input must already be canonical ASCII;
the storefront normalizes it and `DomainReservations` owns reservation. Supported action terms are explicit;
missing capabilities stay unknown. Privacy mode distinguishes paid, free, unavailable and unknown.

`AdmittedOperation` records frozen claim/generation/funding references, exact query, desired-state
digest, known authorized cost and required renewal pre-expiry. Its public constructor **does not grant spending
authority**: the request writer verifies admission, seal, funding and ownership before any write, and
descriptor possession alone is insufficient. Separate fake writers only simulate call logs and check binding/action/term.
Read handles cannot be upgraded to writer handles. A known spending cap is not a retail cost floor.

## Outcomes and evidence

`DriverResult` preserves provider disposition separately from future local lifecycle. Acceptance
or pending requires sent evidence; rejected requires explicit unsent/provider-proof basis and
cannot carry direct or candidate charge evidence; reasons agree with dispositions.
Existing ownership may be prior context for an unsent renewal; it is not proof that this attempt executed. Discrepancy is retained, never a refund/retry signal. Unknown is not rejection.
There is no completion flag: later action-specific ownership/expiry/term/auto-renew/charge checks
own completion. Constructor consistency cannot prove the provider's rejection/correlation claim.

`Evidence` contains normalized server-only facts, no raw response or wire/contact/credential fields.
Array values are copied to sever external PHP references before freezing facts/capabilities.
Null money, premium, availability and domain flags mean unknown; known zero and false remain values.
NameSilo catalogue prices specifically require positive amounts: a provider-level zero price
quarantines that row as unpriceable before neutral quote evidence is created (see [catalogue.md](catalogue.md)).
Order candidates include binding/name/action/term/date/charge and optional opaque reference; zero
or multiple candidates never become unique financial proof. `AttemptEvidence` distinguishes absent,
recorded-null and recorded execution; any recorded execution refuses definitely-unsent attribution.
Attempt input also retains unknown/absent/present seal, optional Enom order/transfer reference and
expected post-operation expiry. Unknown/present seal or provider reference cannot become unsent.
`ReconciliationResult` binds observations to the exact frozen attempt, account, operation and query;
it rejects local unsent attribution, mismatched names/actions/terms and known-reference mismatches.
Only the engine can establish local unsent from its records. Reconciliation cannot write/replay. Read budgets bound the eventual wire adapter's candidate search.

Money retains decimal lexical precision and currency without float arithmetic. Quote evidence keeps
source, observation/validity and annual versus exact-term units; an annual amount cannot impersonate
an undocumented multi-year total. Date evidence preserves date-only versus offset-bearing instant
and provenance, validating zone against offset; unknown timezone is never invented for date-only expiry. No cost floor is encoded.

Result casts/debug/JSON carry summaries only; the explicit `evidence()` accessor is server-only.
Serialization and cloning are refused so evidence cannot silently disappear or enter logs/jobs.
The request writer persists the facts it needs as encrypted evidence rows, and purchase evidence in the attempt's
encrypted `purchase_evidence` column (`domains_operation_attempts`).
Individual fact DTOs contain private financial/domain information and must not enter customer views.

## Evidence limits

Fake Enom/NameSilo tests establish type invariants, bound routing, budgets and uncertainty handling.
They do not prove real provider mapping, contacts, account ownership, admission, actual spending,
registry completion or native lifecycle compatibility. Driver adapters and management capabilities
must carry the retained Enom scenario inventory and separately verified NameSilo acceptance gates.

## Worker completion headroom

Acquisition execution captures its monotonic-clock entry before routing and claim locks. The
300-second worker budget includes those waits and preflight. A final seal requires all 25 request
seconds to end by entry + 270 seconds, reserving 30 seconds for `finish()` and its ordered domain
and operation lock waits. This is bounded headroom, not a guarantee against unbounded database
blocking. The dispatch context uses the same cap, alongside the original started-at window,
360-second lease/60-second cleanup checks and readiness expiry. Refusal holds unsealed work
definitely unsent; it preserves funding and recovery evidence without granting a resend.

The production `RunOperation` job uses the same timeout constant. Its runtime account lookups
and deployment composition run before acquisition entry, as does framework job setup; that
pre-entry work consumes part of the 30-second reserve and must remain bounded. The cap is
relative to acquisition entry, not an assertion about arbitrarily slow job setup. SystemClock
anchors monotonic time only for this execution and returns to wall time between daemon jobs.

Worker finish-cap arithmetic uses UTC instants even on DST-observing sites; native persisted
timestamps retain the configured site timezone for offset-free database round trips.
