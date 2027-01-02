# Renewals

For changes to renewal billing, Auto Pay or a renewal that did not finish. Settings are in
[settings](../settings.md#renewal-invoices), late renewal in [staff settings](staff-settings.md#after-expiry), returns
in [receipt returns](../receipt-returns.md).

| To change | Start at | Test |
| --- | --- | --- |
| When an invoice goes out | `Renewal/Cycle/RenewalCycles`, `DomainBilling` | `tests/renewal-cycles-test.php` |
| What Auto Pay may charge | `Renewal/Cycle/AutoPayAuthorization` | `tests/renewal-autopay-test.php` |
| The send and its proof | `Renewal/Execution/` | `tests/runtime-wire-renewal-test.php` |
| A registrar's answer recorded by staff | `Operations/Reconciliation/` | `tests/registrar-renewal-answer-test.php` |

A renewal that may have been sent is never sent again. A wrong guess buys a second year.

## Auto Pay

AE Stripe owns attempts, retries, recovery and notices. Domains only says whether an invoice may be charged, through
`Contracts\RenewalAuthority`:

- `renewalAutoPayContext(invoiceId)` returns `service_id`, `agreement_id`, `operation_id`, `operation_key`,
  `generation` and the Unix `cutoff`, or null. Read it outside transactions.
- `renewalAutoPayStillAllowed` is asked again under the payment locks, before each confirmation.

Rules:

- Permission is frozen when the scheduled invoice is issued, after account credit. Turning Auto Pay off and on again
  does not bring it back.
- When charging at issue, the cutoff is 00:00 on the due day in `app.timezone`. When charging on the due day, `timing`
  is frozen and the cutoff is 48 hours before the registrar's deadline. If that deadline moves earlier, so does the
  cutoff.
- The first charge and every retry fall before the cutoff. Up to three retries follow a temporary refusal, 48 hours
  apart when charging at issue and at the gateway's interval on the due day. A due-day schedule saved without an
  interval gets one retry after 48 hours.
- Manual, late and unsupported invoices stay payable and are never charged automatically.
- The minute job starts a first charge that was lost. The gateway ignores an invoice it already started.
- Keep a compatible release installed until these schedules end. Older ones refuse a grant with `timing` and `stop_at`,
  and the customer then pays by hand.

## Retries and replacements

- A proved unsent renewal tries again on the same paid invoice, at most three times, at least 15 minutes apart, before
  the registrar's [last moment to send](../settings.md#last-day-to-order).
- A retry is a new attempt row of the same step, numbered by `ordinal`. `OperationWriter` alone adds them. An attempt's
  identity and terms never change.
- A renewal refunded in full can get a replacement invoice by itself. A late one needs staff.
- A correction after an order is queued from its original details under a fixed key. Once sealed it is only read back.

## Record answer

When an Enom registration or renewal lost its reply more than 24 hours ago, or a sent renewal with an order number ran
out of checks, staff can use **Record answer** on the request. It needs its own permission and Enom's final answer for
that account and attempt. The case number is optional, and the request keeps who recorded it.

- Processed: the order number only unlocks an exact read, which must still prove the charge and the new expiry.
- Not processed: the payment goes back once as account credit. It is refused when a check already saw a matching charge
  or a later expiry.

Neither answer allows another send.

## Free renewals

A complimentary registration that the registrar refused closes by itself. Its Paid $0 invoice stays, with no credit or
refund. Imports read the latest [free domains](../complimentary-accounts.md) setting under the customer's lock.
