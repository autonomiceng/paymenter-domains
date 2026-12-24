# Transfers

Adapted from Enom `444f31ce0bfd07216e5200544bffe863119d0e7d` TransferOrders,
CartOrdering and Rdap, retaining `d2c55e2`'s narrow unclean-close 404 fix.
Reference checkout tip `f7175ff` was inspected; frozen 444f31c supplies imported bytes.

Transfer availability uses the neutral reader's `availability(Action::Transfer)`: `available=true` means
transferable, with independent explicit `premium=false`. Enom requires registered 211 plus positive
Transferable, with premium/platinum/EAP exclusions.

TLDs & pricing decides which TLDs offer transfers. TransferPrecheck checks registrar support. It also requires an annual term, ordinary ASCII identity and a known
registry schema. Only .us accepts a nonempty schema, using the [registration fields](offer-feeds.md)
at checkout and dispatch. The uk/ca/eu/ai/de endings remain off. The site rule
`transfer_lock_days` holds both lock periods: default 60, bounds 0–365. Cached receipts retain the observed rules;
checkout repeats current locking rule reads after the seller/server prefix. No seller change repoints an
existing transfer.

RDAP uses IANA bootstrap, no referrals, bounded HTTPS/DNS safety and a shared neutral request budget/deadline.
Only the selected domain endpoint 404 proves not registered; bootstrap 404 and lookup failures remain advisory
unknown. Exactly receive-error 404 survives an unclean close; partial/write/timeout errors and other statuses
do not. The advisory text promises no credit for possibly-sent provider refusals. A cached receipt is not
dispatch proof.

TransferInputs is the owner POST-body service, returning no code/model. Codes preserve 1–512 single-line
bytes inside encrypted hidden payload only; query parameters, GET, foreign owners, claims, seals, unknown/sent
evidence and closed states refuse. Errors discard internal exceptions, including captured closure data. Before
payment codes can change without starting a clock. After verified full native funding, code replacement ends
at paid_at+30days, at exact UTC seconds. Payment time comes from the earliest native paid audit or unchanged
successful transactions first covering the complete invoice, never callback time. Datetime offsets are
retained; raw audit timestamps use Paymenter's configured PHP/database timezone before UTC normalization.
Missing/edited evidence refuses without inventing a paid clock. The RDAP unknown flag stays in the receipt only. Replay and recovery never reset paid_at. Ordinary
model edits cannot change codes or payment time.

Contact correction stays held, now requires a verified unexpired paid transfer clock, and preserves code,
registry, nameservers and deadline. Registry edits remain unsupported. Other held reasons, including registry
404, cannot accept a new code.

Explicit expireMissingCode(id) retains a transfer-specific definitely-unsent timeout proof and closes the
local domain/service atomically before invoking `Refunds::creditRejected`. No claim/start/seal/provider/charge/fallback/unknown fact qualifies, including null-valued evidence; a code ever
retained prevents the automatic timeout return. Current signed full-invoice funding and the exact native own line
are rechecked for each return or retry. A card share goes back to its original card payment and any other share
becomes account credit (`ReceiptReturns::reserve`). The return and its record commit together, once; a failed
return keeps the rejection for the bounded retry. Reservations/invoices/payments remain; paid transfer reservations cannot
release before the account-credit marker commits, so competing checkout cannot remove the identity required by
a later credit retry. Only that transfer service cancels; unrelated cancellations never block it. No
reservation release is a refund signal. Contact/audit payload is retained under the contact and refund retention rules instead
of source's wholesale purge; no code exists on a timeout.

No network, installation, concurrency or provider acceptance is established by offline SQLite.

## Dispatch and observation

TransferProtocol marks the transfer action on the existing one-use transport. A
registration permission, descriptor, profile handle or saved seal grants no transfer
send. The bound bridge requires the exact TransferPreflight/features/acceptance and
NameSilo profile service. Both protocols send one transfer write, with no retries or
ancillary mutations. Enom TP_CreateOrder retains PreConfig=0, Lock=1, Renew=0,
UseCreditCard=no and all four frozen contact roles; custom DNS/privacy are held.
NameSilo transferDomain uses a fresh non-default four-role profile, explicit privacy
and auto_renew=0, required external nameservers and opaque encoded auth bytes.

The nameservers are the registry's RDAP list. `TransferNameservers` saves it on the order before the first claim, and
an order is claimed only with a list NameSilo takes. Until then we read again at most every 15 minutes and setup lets the
customer name them; at the input cutoff the order gets the existing staff hold. After the claim a usable answer from a
later read replaces the saved list, and a failed one doesn't. The list sent is saved in the attempt's
`transfer_admission`. The customer's own list is in the payload and wins. An ending without public RDAP always asks.
Enom keeps the nameservers by itself and is sent none.

Paid waiting transfers with complete inputs can be explicitly executed. The
original verified paid_at must exist; existing saved codes remain usable after the
edit cutoff. Missing codes remain editable, without an attempt or account write-slot reservation. Two unlocked fresh
provider/RDAP observations precede the seal; current funding, setup, transfer support and lock
settings, acceptance, account and immutable desired state are rechecked under the
existing ordered financial prefix at seal and consumption. No seller dependency is
introduced. Transfer budgets allow 12 requests (including two profile calls and the
initial RDAP bootstrap) within the same 300-second execution/360-second lease;
every exchange remains capped at 25seconds and the actual remaining deadline.

The original seal stores immutable transfer_admission: explicit premium=false, name/year/cost, observed lock
rules, base_expiry and rdap_unchecked. A date that either fresh read saw is kept. Missing RDAP expiry stays null,
with explicit unchecked provenance, and permits advisory dispatch. A known date must be extended by exactly the term.
With a sealed null, completion takes the registrar's expiry when every other check passes, the charge is exactly the
authorized one and the expiry is at least the term after the order was processed (`ReconciliationEvidence::yearAdded`,
also used by `RenewalAuthority`). The old date stays null and the domain's history says that the added year wasn't checked. NameSilo's explicit availability premium=0
is independent ordinary-name proof; missing premium remains closed, regardless of account prices or Active
status.

Enom observation accepts only a single original TransferOrderID and exact domain.
Header 3/detail 5 completes; header 2 or 3 plus an enumerated source failed detail rejects
(Enom TEST closed cancelled orders as 3 with 27; the other failures under 3 are unmeasured);
source pending header/detail pairs (including draft 5/detail 100) remain pending.
Contradictory, missing, multi-domain, wrong-ID and unknown states remain unresolved.
TransferOrderID never becomes billing OrderID. An independently accepted encrypted
`domains_history_acceptance_transfer` contract (`*_transfer_v1`) must prove complete
USD history, timezone, lag and retention. Exactly one charged original domain/action/
year order inside the original send window, account ownership and full added-year
expiry (calendar clamp) are required together. Enom order expiry must corroborate
owned readback. Completion atomically records actual charge, native active/null
expiry, confirmed revision and the transfer billing anchor consumed by renewal billing and admission. Original
ordinary acquisition proof remains available after later renewal anchors advance;
NameSilo renewal Cost remains closed if that proof or matching actual cost is absent.

Completed/Failed/Active strings, charge or owned expiry alone still cannot complete. Fallback 301/302
acknowledgements remain unresolved and never trigger replay.

A fresh domain-endpoint 404 retains transfer_not_registered before sealing; generic terminal encoding and code
replacement stay closed for this staff disposition. Only exact definitely-unsent pre-seal terminal proof
encoded through OperationTerminalProof, or the missing-code timeout, qualifies for a return without staff review.
A sent transfer that finally failed keeps its reservation and an unresolved financial alert; a registrar status
alone never starts a return. Its exit is a reviewed staff answer (`TransferRejections`): staff with
`admin.domains.manage` and `admin.invoices.update` record the registrar's confirmation that this exact transfer
is finally rejected (Enom order reference, or NameSilo rejected status) with the final USD charge and registrar
refund. The request closes as `transfer_fee_absorbed` with the absorbed fee as its actual cost. Once Enom reports that
exact TransferOrderID completed, also in the check that first finds a lost number, neither the answer nor
`RefundProof` accepts a rejection. NameSilo's status names only the domain, so a reviewed case may still explain a
completion left by an older transfer.
`RefundProof::purchaseReturn` accepts only that matching answer, and a staff-reviewed `creditRejected` then
returns the payment as above. Five covered observations and audited bounded resume remain the reconciliation policy.


### Operational gates

Normal matching Pending currently consumes the inherited five-covered-poll cap and raises an unresolved staff
alert; twenty audited resumes bound lifetime observation.

A sent Enom transfer without its TransferOrderID is looked up by name (`TP_GetOrdersByDomain`) in its normal checks,
if it was let out at all (`grant_consumed_at`). `TransferState::sentOrder` takes an order only when it is the one row
dated from 5 seconds before to 30 seconds after that moment, under our login, and the count matches the rows. Its age
is the reply's time minus `orderdate`, so Enom's missing zone does not matter. Enom stamps the reply somewhere between
our asking and its answer, so both ends must fit; if one doesn't, nothing is saved and the next check asks again.
`TP_GetOrder` must then show that order with our one domain, type 1, the same date and a known status, and no other
request for the name may hold the number. The number is saved once as `found_reply` evidence; the unknown reply's own
row stays, and every reader then sees the found one as the reply. No order found, or an unclear answer, proves
nothing: the usual alert stays, nothing is sent again and nothing is refunded. An order made by hand under the same
login, for the same name and in those seconds can't be told from ours if ours never arrived.

Twelve 25-second requests exhaust the 300-second execution budget without the older
ten-request margin; seal/send still require 25seconds of remaining execution time.

Sent rejections keep their reservation; the payment exit is the reviewed staff answer above. Rejected status
combined with owned readback or any charge candidate remains uncertain with a contradiction alert, never terminal.


## NameSilo terminal vocabulary

Provenance: [official WHMCS module namesilo.php](https://github.com/namesilo/whmcs/blob/5afe3fa4657e9c6d28235f73035eaff7b4ebc53b/namesilo.php),
commit `5afe3fa4657e9c6d28235f73035eaff7b4ebc53b` (2026-10-01), TransferSync.
Facts only, no code copied. NameSilo has not confirmed the final status list.

The NameSilo transfer status list (account popup, captured 2026-10-18) supplies 28 exact
strings, retained alone in the test fixture: 9 pending, 1 completion candidate, 5 needs-action,
10 rejected and 3 deliberately unknown. `Transfer Completed` remains only a candidate.
`Wait Authorization Code` requires the owner to supply an authorization code;
`Domain is Private` requires disabling privacy or WHOIS masking at the current registrar.
Both reuse the existing `transfer_needs_action` wait (the sent transfer stays pending) and staff alert, alongside
missing/incorrect codes and locked domains. `Transfer Timed Out`, `Time Out` and
`Transfer price changed` retain uncertainty and a staff alert because finality and charge
outcomes are unconfirmed. Case/space variants, empty, null and other strings remain unknown.
Needs-action holds remain observable without granting code edits, replay or refunds;
owned readback or any charge candidate instead retains uncertainty with a contradiction alert.
Sent rejection retains reservation/financial uncertainty; owned readback or any charge
candidate contradicts rejection and retains uncertainty/alert without a terminal marker.

Completion requires exact Active account readback, auto-renew off and frozen expected privacy (dispatch's
default off is frozen in transfer_admission), one accepted original-window USD transfer charge under the
no-ID history completeness/lag/retention/timezone rules, and exactly one full calendar year from the immutable
pre-send expiry. Optional status `expiration` must be a valid date agreeing with getDomainInfo; malformed or
conflicting evidence stays unresolved with an alert. absent original sealed ordinary proof retains Cost, with
no backfill.


Late contact correction preserves the code-entry cutoff. A paid, definitely-unsent contact hold
may use audited owner/staff readmission after that cutoff only with a valid code and an
owner-input `code_saved_at` stamp strictly before the original deadline. Missing/unverifiable
stamps fail closed, including retained codes predating this evidence. The original payment,
registry, funding and attempt facts stay frozen. Readmission stays held for staff review;
it never reopens code/setup entry, queues a transfer or changes the existing staff-release cutoff.

Late corrected transfers remain held under the existing staff-release cutoff. The
owner copy makes no continuation promise; staff see that release is unavailable
and can review account credit using the unchanged funding and unsent proof.
