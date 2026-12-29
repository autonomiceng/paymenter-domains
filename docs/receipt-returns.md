# Receipt returns

Domains returns proved unsent failed orders through `Money/StripeGateway.php`, its only AE Stripe caller.
The configured native AE Stripe gateway owns its receipt ledger and returns. Its
[Caller contract](https://github.com/autonomiceng/paymenter-stripe/blob/main/docs/receipt-returns.md#caller-contract)
defines the service methods. [StripeGateway::checked](../Domains/Money/StripeGateway.php) requires
an `AeStripe` gateway row and an available `Contracts\ReceiptOwner` interface. It resolves the configured
gateway through Paymenter and accepts it only if it implements that interface.
Native payments from other gateways return as atomic account credit. A known AE Stripe gateway with an incomplete
or unreadable contract refuses money authority instead of falling back to credit, for payments from other gateways
too, because AE can hold a payment before any native row shows it. Domains checks with AE before closing an unpaid
registration or transfer and before closing or replacing renewal debt. If a payment is open, `Renewal/PaymentClearance`
rolls back the decision and asks AE to clear the invoice outside the locks. Only a clear answer allows a fresh decision
under the locks. A successful payment, funds in flight or an unavailable answer leaves the order in place.

For unpaid closure and replacement, deleting the gateway in Paymenter and removing its files leaves only the native
payment checks. If the files remain, Domains still checks the deleted gateway for outstanding payments. If a configured
gateway, even a disabled one, is missing its code or cannot read its records, the order stays open. Staff see a request
to repair AE Stripe and the background job reports `ae_stripe_repair_required`.
Domains checks for lost disputes separately, holding the account and retaining recovery when a loss can be read.

If a locked Close needs a card share, Domains rolls it back, checks each receipt's owner outside the locks, then retries
inside the gateway scope, checking the exact receipt, owner and amount under the locks. The allocation and local
plan commit together, and the plan must match the owner's ledger before commit. The gateway sends after commit. Each
operation/receipt return has one stable namespaced key.
For closed-invoice receipts, the receipt owner exposes the gateway's automatic full return under `excess`. Domains adopts each exact
positive receipt and reads that automatic allocation from the ledger; it never calls allocate for it or issues local credit. The
adoption writes a once-only `closed_adoption` evidence row naming the request and receipt; only that request counts the return.
A closed receipt without `excess` gets its own reserved key.
A missing automatic result needs durable repair, not a second entitlement. Adoption also works when the
positive receipt and completed negative row arrive before Domains sees either. Incremental native non-AE gateway
payments continue through the atomic credit bridge. The automatic key is isolated in the adapter. Completed automatic receipt/reversal pairs are expected closure
activity; unrelated adjustments still raise review.
The gateway must serialize allocations against that receipt, including excess payments and other callers,
perform refund I/O idempotently, reconcile unknown results, and recover interrupted returns automatically.

Domains keeps no copy of return state. Every reader takes the owner's ledger row (`reserved`, `pending`, `review`,
`refunded`, `credited` or `void`) joined with native postings through `InvoiceMoney::record()`. A plan allocation
missing from the ledger, or with another amount, is unreadable: never complete and never available funds. Refunded
and credited rows are complete only with exactly one negative succeeded native transaction whose identity is the
row's `return_key`; that pair tells completed returns from unrelated reversals on a shared invoice. A later bank
failure or a replacement refund may change the state or refund ID. Domains reads the change, never reallocates an
existing return, and leaves fallback money and customer notices with the gateway.
A void shows no send, refund ID or recheck. It certifies that the gateway never sent that key and a recorded reversal blocks it, not that all other reversals are known.
After the account and receipt holds clear, the refund sweep credits at most the remaining undisputed share once. The
credit and its write-once `void_release` evidence row (allocation key and credited minor, possibly zero) commit
under the same locks. Each recorded loss requires the staff hold release.

A renewal closed because its domain left returns the same way: `HoldingDeparture` posts the account credit and reserves the
card shares in its one decision, and money that arrives later follows `ReceiptReturns::close`. So does a payment on the
zero invoice of a complimentary order, which waits until every return is settled.

Local credit, receipt plans and append-only return markers commit under owner/invoice/operation locks. On a
failed proof or an unreadable owner ledger, `refund_repair` is retained in the domain obligation alerts. Review the
request and native invoice owner, issued line and signed adjustments; restore authoritative records through
their supported repair workflow, then the ordinary refund sweep retries. Never clear a plan or issue an
independent refund/credit to work around it. A positive amount returned by the worker is an observation, not
an instruction to pay it again.

The first actual registrar funds shortage starts a frozen three-day acquisition deadline. Read failures do
not start that timer. Readmission, claim and final seal all refuse elapsed waits. The bounded sweep closes
only requests whose complete current no-send proof and funding still hold. Changed or possibly sent work
gets `funds_wait_review`, without a return. Renewals immediately record `renewal_funds` and retain the ordinary
provider-safe boundary from admission (the exact Enom expiry, or NameSilo's ordinary margin).
They may retry until that boundary, regardless of elapsed days. At the boundary a paid, definitely-unsent
funds-short renewal closes, cancels its invoice to fence collection, and uses the same once-only return path.
Unknown attempts or missing retained deadline evidence stay in review. This does not authorize a replacement
cycle or a later grace renewal. No grace deadline is invented here.

Expiry-retired renewals return incremental positive net settlements, less earlier local credits, completed
native returns and pending receipt allocations. A reversal beyond the remaining funds needs repair, never an
automatic customer debit. Overdue local credit notices retain their original delivery identity and recover
only when no handoff occurred; uncertain delivery stays under review.
