# Enom read driver

`Enom/Api/` holds the bounded protocol files. A closed `ReadCommand` enum excludes every mutation. `Client` checks
its Enom UID against the supplied account binding and claims the neutral context before each
request. Acceptance and live-site guards belong to `AccountBindings::reader`; the internal constructor
does not verify ownership.
Transport uses fixed test/live HTTPS POST, no redirects/proxy/retries, 8s connect / 25s total caps
shortened by the context's engine-selected clock deadline, 1 MiB responses and 8 MiB TLD catalogues. XML depth/node
limits apply to injected responses too. Read failures cannot reject a historical operation.
Raw replies/credentials are excluded from generic diagnostics and serialization.

Purchase commands live in `Api/RegistrationCommand.php` and management writes in `Api/ManagementCommand.php`.

## Identity

Account-only `GetBalance` proves the account: only a successful reply with `ErrCount 0`, `Done true` and a readable
balance for the exact UID and token sets the lowercase UID identity. The reply does not echo the UID, and a wrong UID
and a wrong token get the same refusal. Zero balance and no domains are valid.

## Named read normalization

`Driver` implements the neutral read interface. Its private conversion accepts only replies read
inside named paths; no caller can supply a raw reply or financial evidence. `Client` remains an
internal constructor: factories are registered with `RegistrarRegistry` and reached
through `AccountBindings::reader` after provider identity acceptance and the live-site guard.
Suffixes are explicit, including compound endings; there are no default sellable endings.

Protocol parameters have per-command keys and bounded values. Non-UTF-8/NUL XML is refused
before parsing. `ReadResult` holds server-only catalogue/schema/contact facts outside diagnostic
serialization. It is not a customer DTO. Missing facts stay unknown independently.

Product prices deliberately remain lexical values with no invented currency or unit basis.
An acknowledgement never establishes completion, no-charge proof, ordinary renewal grace or write admission.

Private contacts/expiry/renewal-info reads first obtain fresh GetDomainInfo ownership proof with
that same context budget; unknown or another owner blocks the follow-up request. Returned facts
include the proven name and provider reference; ownership is never cached. The
no-Attributes, ResponseCount=0 envelope is a supported empty schema; the count alone does not
prove emptiness when Attributes are present. Enom TEST GetTLDList mixes in IDN and numeric endings; those are
skipped, and a list with no supported ending stays unavailable.
This server-only bag cannot authorize writes. Registration status comes from the request ledger and reconciliation; owned=true by itself never
establishes registration completion.

## Price and order evidence

Catalogue rates keep the selected-term annual registration rate and the annual renewal and transfer rates, in USD.
`quote` exposes exact term totals, advisory for acquisition:
ordinary/premium/availability acceptance remains separate. A failed neutral quote never means
no-price. Only successful explicit `ProductEnabled=false/0` supplies null
catalogue rates, whatever the precision or currency fields say; for other successful replies,
unsupported decimal precision/currency fails instead. Live prices keep Enom's four-decimal limit; extra precision fails the read
instead of withdrawing a prior price. Only database padding is trimmed when excess digits
are zero (shared pricing code owns that mapping). No floats or rounding are used.
`Cost::advisory` validates account, query, units, precision and observation dates before using the exact total.
Quotes use a local age
(default 300 seconds, maximum one day), not a provider charge guarantee. Catalogue reads
use a separate age, the site rule `price_age_hours` (24 to 168 hours, default 48; `Catalogue/CatalogueFreshness`).
`RequestContext::now()` uses the context's deadline clock for these checks.

Enom can round expiry times differently across replies. `Expiry::same` accepts a difference
of up to 60 seconds between timestamps for the same domain. A date alone must match the
Pacific calendar day of the timestamp. Two dates must match exactly. Import and expiry
checks keep the authenticated GetDomainInfo time. If GetDomainInfo has only a date,
the expiry check keeps the GetDomainExp time. Import still requires a GetDomainInfo
timestamp. When rounding spans UTC midnight, a renewal or transfer with a known
prior expiry needs an observed time on the exact term day. The order expiry must
agree with the selected observation.

Renewal assessment authenticates membership then reads GetExtendInfo/Check and, if expired,
GetExpiredDomains using precise instant comparison. Complete quotes require matching ordinary-name prices/currency, term limits,
known hold and corroborated precise expiry. Only the scalar US local-date shape reconciles
against a scalar authenticated precise Pacific expiry across UTC dates; attributed authenticated
expiration shapes fail closed. Date-only/unknown/restorable
facts never infer grace. Grace requires one matching Expired row and one year; restoration is
not authorized. Missing cost stays unknown independently of ordinary provider state. Failed required reads
return Unknown. Unobserved redemption vocabulary stays Unknown; Ineligible reflects Enom's
term and hold refusals without granting admission. Expired inventory is capped at 200 rows.

OrderCharge reads GetOrderDetail for a captured ID and requires a retained successful matching
Purchase/Register or Extend/Renew execution plus one exact successful closed item. Equal header
and item amounts prove USD (`orderbillamount`); different authorized charge
is retained as a discrepancy. Split/unknown/pending orders and UpdateExpiredDomains remain
unconfirmed. Captured-ID BillDate retains local wall-clock seconds with unknown timezone;
a matching retained execution permits the original window widened by -12h/+14h. History
candidates keep Pacific provenance and the strict window. Enom's order list gives only the order ID, OrderDate
and status, with no domain or product type, so each row in the window needs a GetOrderDetail read; a row counts as
settled only when the list says `Order complete` and processed. `Enom/History` reads at most 20 details a turn and
resumes next turn; only a full scan with every order resolved is complete. This is read evidence,
not completion, no-charge proof, unique attempt correlation, replay/refund or spending authority.
The execution input is the request's persisted execution record (`PersistedExecution`) and attempt
evidence; reconciliation decides unique original-attempt charge
acceptance.

An explicitly admitted one-year UpdateExpiredDomains accepts its nested ReactivateDomainName acknowledgement/order ID, then
requires the same exact singleton successful closed Renew item, original order/time binding and
owned full-term expiry as ordinary renewal. An acknowledgement never supplies actual cost or
expiry. Unknown mode/product/charge remains unresolved. Enom acceptance without an ID needs accepted history.

## Live runtime composition

The built-in live path reuses the TEST catalogue, admission, account locks, verified native funding,
one-attempt writes and captured-order reconciliation. The endpoint is
`https://reseller.enom.com/interface.asp`. The site's entry for a live account under
`domains.enom_live.accounts` allows catalogue, registration, inbound transfer, ordinary annual renewal and
the same supported management actions as TEST. No entry allows none. TEST opt-ins never enable live.

Each live account requires a deployment entry keyed by its lowercase UID, the exact account
fingerprint, a canonical HTTPS site equal to the running app URL and the retained account site.
An identity retained as TEST cannot supply live authority. Credential verification does not enable processing or
renewal billing.
Live transfer has no acceptance of its own: it needs the dated reply to cover transfers, read at each send.
Live writes also need Registrar requests on for the account, which is its [approval](live-activation.md). Transfers use TLDs for sale only
while that approval and the transfer answer stand.

The `domains_enom_live_calls` table records daily UTC calls and reserved USD cost in
integer millionths. A single conditional update checks both of our account safety limits before incrementing
them. Registration, transfer and renewal reserve their admitted cost before the durable seal. The physical
wire consumes that same request reservation once. Free management reserves a call with zero cost;
paid privacy remains unavailable, as in TEST. Read calls use the same daily account counter.
Failed, timed-out, uncertain and reserved-but-unsent requests retain usage. UTC rollover refuses
an old reservation; it never creates a fresh send or frees an earlier reservation. A login the
site's list names reads under its entry and daily limit from its first check.
A login no list names keeps the identity/balance read.

Live renewal reserves its admitted cost before the final cost-cap and funding checks. A later
refusal retains that reservation, even though no mutation was sent, matching the conservative
call-counter policy.

Catalogue authority can still compose read-only recovery for retained sealed attempts after every
write switch is off. This applies to TEST and live. Renewal reconciliation requires the captured
attempt, without requiring new-renewal authority. No unsent work gains permission to write.
