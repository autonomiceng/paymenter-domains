# Paymenter services and domains

For changes that touch a native service, invoice, cancellation or stock. It says what Paymenter does to a domain's
service and how Domains guards it. Paths under `app/` are in the pinned [Paymenter release](../../paymenter.version).
They show how Paymenter behaves and are never a runtime version check.

| To change | Start at | Test |
| --- | --- | --- |
| What a native write may not do | `Holding/Identity/NativeDomainGuard` | `tests/runtime-lifecycle-test.php` |
| The empty native expiry | `Holding/Identity/NativeExpiry` | `tests/runtime-lifecycle-test.php` |
| Cancellation | `Holding/Identity/NativeCancellation` | `tests/renewal-billing-cancellation-test.php` |
| Closing an unpaid order | `AcquisitionRetirement`, `UnpaidAcquisitionProof` | `tests/acquisition-retirement-returns-test.php` |
| Who may refund | `RefundProof`, `CreditsRejectedRequests` in `Money/Returns/` | `tests/native-paid-refunds-test.php` |

## Active means paid

A native **Active** service is paid. It proves no registration, contact, transfer or permission to spend. The domain
ledger, request evidence and confirmed registrar expiry decide. Funding needs the whole invoice's settled payments
(`InvoiceFunding`), whatever the native status says. Domains adds no fifth status and no store of credentials.

## When an invoice is paid

Paymenter's own processor runs after commit and then sends Paid (`app/Observers/InvoiceObserver.php`,
`app/Services/Invoice/ProcessPaidInvoiceService.php`). A new order's line points at its service. A renewal line points
at nothing, so paying it neither renews the native service nor reprices a pending upgrade.

- Create and unsuspend only wake waiting work. Suspend and terminate do nothing. None of them creates a debt, releases
  a hold or repeats a send. The Paid event and the scheduler find the work independently.
- CreateJob sends the native "Service activated" mail after the wake-up, possibly before the registrar confirms. Running
  create again may send it twice. Give the shared `new_server_created` template neutral words. That also changes hosting
  mail.
- A caller may already be in a transaction. The activation guard locks invoices and items, then orders and services by
  key, then the domain, requests and payments, and reads them again on each save.

## The native expiry stays empty

Every native write of `expires_at` on a managed service becomes null. Paymenter's invoice, suspension and termination
queries then skip it, which is why Domains keeps its own expiry and renewal billing. Hosting from the same cart keeps
its own dates.

- One write is refused instead: an increment or decrement that carries an expiry. Eloquent sends it to SQL after the
  event, where it can't be cleared. Don't replace this with a repair after the SQL or a global hook.
- `php artisan domains:native-expiry` lists services that still have a date, for example after raw SQL. See
  [the upgrade steps](../release-runbook.md#upgrade).

## The native editor

Guards refuse only an unsafe deletion, a change of identity, parent or config, an unsafe cancellation of paid work and
a price change outside our own writer. The Edit Service page shows a danger notice and stops. Other writers get the
exception, and so do the Properties and Configs tabs and the bulk delete.

- The form still asks for an expiry on an Active recurring service. The date is accepted and dropped.
- Renewal invoices use the TLD price of their issue date. A saved service price never changes by hand.
- Delete on an Active service runs the terminate step, which does nothing, and logs it before it is refused.
- Anyone who may edit servers can read the registrar credentials there. That is Paymenter's boundary. When saved
  credentials no longer match, processing waits until the same account is verified again.

## Stock

Managed products always have null stock, withdrawn ones included, so a cancellation can't bring an offer back.
Withdrawing removes the prices for new orders and keeps the product and plan.

## Cancellation

- Unpaid: Paymenter's cron may cancel an old pending order with its invoice, shared hosting included. That alone proves
  no release or refund. An order closes only with proof that nothing was sent and nothing paid. Partial, processing and
  late money waits for review.
- Paid and in flight: an unsafe cancellation is refused before its queued side effects, whoever asks. Paymenter's
  listener would cancel the service and its invoices and strand the request.
- Completed: cancelling at the end of the period means "don't renew". It never deletes a registration.
- A row in `domains_native_intents` is saved before an allowed unpaid write, so payment and claims see it. It is never
  cleared, because a paused request could still insert.

Late money can set even a cancelled service Active. Domains records a discrepancy for staff. It never reopens the name
or credits the excess by itself, and never throws in the paid loop, which would block the other lines of the invoice.

## Staff stops

Staff can stop or resume one domain's renewals with a reason. The write rechecks a 15-minute snapshot under lock. Stop
prevents new invoices. Issued ones stay payable and their renewal is still sent, so hold an unsent request first to
stop that. Resume may delete only end-of-period cancellations that staff reviewed. Neither changes anything at the
registrar. After 100 kept entries no more changes are accepted.

## Not supported

Native gateway subscriptions, billing agreements made on the service, service upgrades and a change of owner. The empty
expiry doesn't make them safe. Catalogue mapping refuses upgrade and config links.
