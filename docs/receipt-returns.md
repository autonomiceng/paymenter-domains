# Returning payments

For changes to how a paid order that never went out is paid back. Read this before you touch `Domains/Money/`.

| To change | Start at | Test |
| --- | --- | --- |
| Any call to AE Stripe | `Money/StripeGateway.php`, the only caller | `tests/paired/` |
| Proof that money may go back | `Money/Returns/RefundProof` | `tests/native-paid-refunds-test.php` |
| The return itself | `ReceiptReturns`, `CreditsRejectedRequests` | `tests/native-paid-refunds-test.php` |
| A dispute | `DisputeRecoveries` | `tests/refunds-test.php` |
| An order without registrar funds | `Money/Allocations/FundsWaits` | `tests/balance-retry-test.php` |

## Rules

- Money goes back only with proof that nothing was sent, or that the registrar finally refused.
- It goes back once. AE Stripe returns card shares to the card under one key per request and receipt. Everything else
  becomes account credit.
- When AE Stripe exists but can't be read, nothing is decided, for other gateways' payments too: it can hold a payment
  that no native row shows yet. Repair it. Never fall back to credit, and never clear a plan or refund by hand to get
  around a `refund_repair` alert. Restore the records, and the refund sweep tries again.
- An amount returned by the worker is an observation, not an instruction to pay.

AE Stripe's side is its
[caller contract](https://github.com/autonomiceng/paymenter-stripe/blob/main/docs/receipt-returns.md#caller-contract).
`StripeGateway::checked` accepts only a gateway that implements `Contracts\ReceiptOwner`.

## Closing an unpaid order

Domains asks AE Stripe before it closes an unpaid order or closes or replaces a renewal invoice. If a payment is open,
`Renewal/PaymentClearance` rolls back and asks AE Stripe to clear it outside the locks. Only a clear answer allows a new
decision. A payment that succeeded, is on its way or can't be read leaves the order.

If the gateway was deleted and its files are gone, only native payments are checked. If its files are still there, it is
asked. A configured gateway with missing code, even a disabled one, keeps the order open and reports
`ae_stripe_repair_required`.

## A return with a card share

1. The locked close stops, the owner of each receipt is checked outside the locks, and the close runs again.
2. The exact receipt, owner and amount are checked under the locks. The plan and AE Stripe's allocation commit together
   and must match.
3. AE Stripe sends after the commit. It owns retries, bank failures and the customer's notices.

Domains keeps no copy of the state. It reads AE Stripe's row (`reserved`, `pending`, `review`, `refunded`, `credited` or
`void`) with the native transactions (`InvoiceMoney::record()`, `InvoiceBalance`):

- `refunded` is complete with the gateway's confirmed refund: the same refund ID and the exact amount. Paymenter then
  raises the refunded amount of the original payment. It adds no negative transaction.
- `credited` is complete with exactly one succeeded negative transaction for the same receipt and the exact amount,
  under its `return_key`.
- `reserved`, `pending` and `review` are never complete, and that money is never available for anything else.
- A missing row, a second match or another amount is unreadable, never complete.

A later bank failure or a new refund may change the state or the refund ID. It never makes a second allocation.


- **Money that arrives after closing.** AE Stripe returns it by itself as `excess`. Domains adopts that once with a
  `closed_adoption` row and never allocates it again. Only the request that adopted it counts it. A closed receipt
  without `excess` gets its own key. A missing automatic return that should be there needs repair. Other gateways'
  payments become credit.
- **A `void` return** proves only that this key was never sent, because of a recorded reversal. After the holds clear,
  the sweep credits the undisputed rest once (`void_release`). Each lost dispute needs staff to release the hold.
- **A domain that left** (`HoldingDeparture`) and a payment on a free order's $0 invoice go back the same way.

## No funds at the registrar

- **Registration or transfer.** The first real shortage starts a three-day limit. A failed balance read doesn't. At the
  end no new claim or seal is allowed, and only an order with complete proof and funding is paid back. A changed or
  possibly sent one gets `funds_wait_review`.
- **Renewal.** It records `renewal_funds` and tries until the registrar's safe last moment, whatever the days. Then an
  unsent one closes, cancels its invoice and is paid back. A possibly sent one, or one without a saved deadline, stays
  for review. It authorizes no new invoice and no late renewal.
- Later payments on a closed renewal go back too, less earlier credits, finished returns and returns still on their way.
  A reversal beyond the rest needs repair and is never taken from the customer.
