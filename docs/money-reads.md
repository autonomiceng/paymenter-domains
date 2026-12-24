# Domains money reads

## Closed invoice mail (P14)

`Holding\Customer\NativePresenter::invoiceOutcome(User $owner, int $invoiceId): ?Presentation\InvoiceOutcome`
reads native ownership, exact invoice lines and retained operation closures. It works
inside the Paid event's `afterCommit`, before the return sweep. It makes no provider
or gateway calls, takes no locks and writes nothing. Null means no matching closed
Domains line belongs to this owner, or the payment covered only the rest of a shared invoice;
it says nothing about other invoice items.

The result has `kind`, `money`, nullable formatted `amount`, `domains` (names), and
`lines` (each `kind` and `domain`). Kinds are `renewal_cancelled_unpaid`,
`renewal_funds_expired`, `acquisition_cancelled_unpaid`, or `mixed` for multiple
closure kinds. Only the named domains are closed; do not describe other invoice
lines as cancelled. A later domain authority generation does not erase the
closed operation on an older invoice. This display grants no refund authority.

An unsent acquisition also counts as cancelled while its native cancellation
record/intent or cancelled service prevents purchase, before retirement can finish.
It reports `acquisition_cancelled_unpaid`, `pending` and a null amount. A retained
closure snapshot alone does not close a purchase that can still run.

Money is `pending`, `returned` (original payment), `credit`, or `mixed` (both
original payment and credit). `pending` includes unobserved or review outcomes and
new receipts not yet covered by a recorded return. Never promise credit merely
because an invoice closed. AE Stripe owns its automatic closed-invoice
return; Domains' bridge credit is for native payments that cannot be returned to their original method.

`amount` is the total recorded return entitlement, not a guessed receipt amount or
recoverable debt. It is normally null at the initial Paid event, until the return
sweep records an entitlement. A pending result may have a recorded amount whose
completion is still being checked. This read does not advance that check.

Through `Money/StripeGateway.php`, following the AE Stripe
[Caller contract](https://github.com/autonomiceng/paymenter-stripe/blob/main/docs/receipt-returns.md#caller-contract),
invoice money projections use `receiptLedgerProjection` and `receiptReversalProjection` for advisory reads;
locked writers use `receiptLedger`. Pages and the minute job read many invoices at once with
`receiptPostingFactsFor`, `receiptLedgerProjectionFor` and `accountDisputesFor`; without those, or when one
damaged record stops the list, each invoice and customer is read alone. A known AE Stripe row with an incomplete contract does not prove zero
or authorize money. Display paths remain advisory even inside an enclosing transaction.

## Renewal payment clearance

AE Stripe can hold a payment on an invoice before any native payment row exists, so native rows alone never prove
renewal debt unpaid. `Renewal\PaymentClearance` closes or replaces renewal debt only after AE has no payment open on it.

- The decision opens AE's `withReceiptScope` before HoldingLocks, including disabled and deleted configured
  gateway rows. Unpaid retirement, funds closure and new-cycle issuance demand clearance of their exact paid
  invoices before the write, using `invoicePaymentOpen` with no HTTP. Departure demands the full close and
  credit set after validating the confirmation and before closing or crediting any invoice.
- An open payment rolls the decision back. At transaction level zero the runner checks the owner again and
  calls `cancelInvoicePayments` only on the open invoices. Anything but true defers. On success it replays
  the locked decision, including all native proofs and the same open-payment check; contention retries
  also repeat the proof. No earlier cancellation grants authority to a new candidate.
- An unreadable or changed owner never counts as clearance. With no AE Stripe row at all, native
  payment proofs decide alone. Owner pages show a pending invoice past its deadline as under review
  until it really closes.

## Reversed receipts and outside-gateway credit (P05)

`Money\Returns\ReceiptReversals::forInvoice(Invoice $invoice): array` combines the configured
AE Stripe gateway's local `receiptReversalProjection` observations with Domains' retained
returns (the `return_to` decision with its keyed credit rows and allocations). It does not fetch Stripe, allocate a return,
credit/debit an account, or change a service. No observation is not proof of no
reversal. Native invoice ownership must still match the Domains ledger and service.

Each observation keeps the gateway fields and adds:

- `domains_credited_minor`: exact credit from Domains outside the gateway ledger,
  attributed to this native receipt, including unsupported-gateway bridge credit.
- `domains_unattributed_minor`: invoice-wide Domains credit whose older payment
  snapshot cannot prove a receipt split. This repeats as context on observations;
  do not sum it across observations or assign it to a disputed receipt.
- `credit_balance_minor`: fresh current pooled balance in the invoice currency,
  including zero after spending. Zero does not erase recorded credit.

Observations are deduplicated by configured gateway, receipt, kind and ID.
Gateway `credited_minor` stays separate; Domains never adds the same fallback
credit again. Amounts are integer currency minor units. Pooled credit cannot prove
which receipt was spent, a debt amount, or permission to debit/refund.

Staff with View domain costs see current reversal context under Credit on the
existing Registrar request page. Open disputes ask for Stripe evidence before the
deadline; other review outcomes point to invoice and credit history. This manual
reconciliation is needed because pooled balance and older snapshots cannot prove a
safe automatic correction. Resolved observations show their current status rather
than keeping an old inbox alert open. Missing gateway reads ask staff to check the
invoice payment reversal and credit history. No new hold, button or workflow exists.
