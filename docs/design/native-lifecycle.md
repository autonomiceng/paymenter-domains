# Native lifecycle

Native Active means the native invoice is paid. Registration, contacts, transfer progress and registrar expiry stay
Domains facts. There is no fifth native status, no detached acquisition invoice and no credential store of our own.

Paths: `D/` is this repository, `P/` is the pinned Paymenter release. A `P/` path is evidence of how Paymenter
behaves, never a runtime version gate.

## Native billing and registrar state

Native Active does not prove a registered name, ready contacts, a completed transfer or permission to spend. A paid
registration can be held and a paid transfer can stay pending for days. Paymenter has four native statuses
(`P/app/Admin/Resources/ServiceResource.php`). The domain ledger, request evidence and confirmed registrar expiry
decide; acquisition reconciliation sets owned active, expiry, revision and billing anchor together
(`D/Domains/Operations/Reconciliation/AcquisitionSettlement.php`). Funding needs the whole invoice's current net
succeeded payments and frozen identity, whatever the native status (`D/Domains/Money/Native/InvoiceFunding.php`). A
native status or callback never grants a registrar send.

Customers see the Domains list and page, contact setup and transfer-code progress. Native service actions show Manage
domain and Domain status once native Active makes them available (`D/Domains/routes/owned.php`,
`D/Domains/Holding/Customer/OwnedDomains.php`, `D/Domains/Domains.php`, `P/app/Livewire/Services/Show.php`). Staff use
Domains → Domains and Registrar requests (`D/Domains/Admin/Resources/DomainResource.php`,
`D/Domains/Admin/Resources/OperationResource.php`). A native billing label never means registrar completion.

## Paid path and wake-ups

Domains binds no paid-invoice processor; the native one runs. `P/app/Observers/InvoiceObserver.php` runs
ProcessPaidInvoiceService after commit, then emits Paid. Its Service-referenced items call RenewServiceService;
ServiceUpgrade and Credit siblings keep their native processing (`P/app/Services/Invoice/ProcessPaidInvoiceService.php`).
Initial acquisition items keep their Service references; renewal items use their own null-reference billing path.
RenewServiceService queues CreateJob for Pending or UnsuspendJob for Suspended, then calculates expiry, sets Active and
saves (`P/app/Services/Service/RenewServiceService.php`). The managed expiry observer clears that date before SQL.
A caller may already have a transaction when the paid handler starts. The activation guard locks the invoices and
items, then the orders and services in key order, before the domain, operations and payment rows. The guard reads
these rows again on each save, including after a savepoint rollback. Adoption and funding proofs still require
the outer transaction.

The service save now shares a transaction with repricing pending upgrades. Only items referencing that ServiceUpgrade
are repriced. A domain renewal has neither a Service nor a ServiceUpgrade reference, so paying it skips both writes.
Renewal credit follows Paymenter's global "Use credits automatically" setting, as `CronJob::payInvoiceWithCredits` does.

Create and unsuspend only wake eligible work; suspend and terminate do nothing (`D/Domains/Domains.php`). These hooks
never create an obligation, release a hold, replay a seal or infer success. Service wake-ups select queued or waiting
requests, not held ones (`D/Domains/Operations/Work/RuntimeWork.php`). The Paid event and the scheduler recover
independently (`D/Domains/Installation/Runtime/Runtime.php`).

CreateJob tries once and normally sends the native activation mail after the wake-up; UnsuspendJob sends none
(`P/app/Jobs/Server/CreateJob.php`, `P/app/Jobs/Server/UnsuspendJob.php`). Its success means a wake-up, not a
registration. The native "Service activated" mail can therefore arrive before the registrar confirms. Give the shared
`new_server_created` template neutral words (`P/database/seeders/EmailTemplateSeeder.php`); that also changes hosting
mail. A repeated manual create may repeat the mail, and the scheduler does not resend a missed one.

## Null expiry and the native editor

On **updating**, every managed native `expires_at` write becomes null, staff edits included
(`D/Domains/Holding/Identity/NativeExpiry.php`, registered by `NativeDomainGuard::boot` and `NativeIdentity::boot`
before their own guards). Original and proposed identities are scoped first, so a write cannot escape by changing an
ID or parent. SQL date comparisons do not select null, so native invoice, suspension and termination queries skip
these services (`P/app/Console/Commands/CronJob.php`). That is why Domains keeps its own confirmed expiry and renewal
billing. Cron checks the native expiry before recalculating a recurring coupon or issuing a service invoice.
A hosting service from the same cart keeps its own expiry and renewal.

One exception: an instance increment or decrement with non-null expiry extras is refused and logged. Eloquent passes
those extras to SQL after the updating event, so changing attributes cannot clear them. Paymenter has no numeric
Service caller. Numeric price extras and numeric ServiceCancellation reassignment are outside the guard for the same
reason; ordinary cancellation creation and reassignment stay guarded. Do not replace this with post-SQL compensation
or global interception.

Staff use the native Edit Service page. Scoped model guards refuse only unsafe deletion, identity, parent or config
changes, unsafe paid in-flight cancellation and price changes outside the engine. A refusal on that page shows a
danger notice and stops the action with Filament Halt; other writers get the guard's exception. A page-scoped render
hook (`NativeEditorNotice`) says the service is a domain and links its Domains page. Refusals from the Properties and
Configs tabs and from the Services list bulk delete still raise the plain guard exception.

The native form still requires an expiry for Active recurring services (`P/app/Admin/Resources/ServiceResource.php`):
a typed date passes validation and is discarded on update. Native Recalculate Price only edits a draft; saving a
changed price is refused with the same words as a manual price edit. Renewal prices follow TLD prices: each renewal
invoice uses the price on its issue date. Every native price change needs an audited Domains transition, even at the
current retail (`D/Domains/Holding/Identity/NativeDomainGuard.php`). On an Active service, native Delete runs the
terminate step (a no-op here) and records its audit event before the delete is refused.

[Checked Renew now](management.md#checked-renew-now) uses the native invoice decision, with no
repair of previous orders. A new invoice is pending and gets neither automatic credit nor Auto Pay
authority. The regular scheduler finds the same invoice. A previously scheduled payment on a
reused invoice keeps its original authority.

Native server-edit admins can read registrar secrets: Edit Server fills every encrypted setting into form state
(`P/app/Events/Setting/Retrieved.php`, `P/app/Admin/Resources/ServerResource/Pages/EditServer.php`). That is the
accepted native boundary; a placeholder is not secrecy. A credential digest that no longer matches holds processing
until the same account is verified again (`D/Domains/Registrars/Accounts/AccountBindings.php`). Saving a server
unchanged or renamed keeps the credentials and processing; Edit Server saves only declared options.

## Stock, cancellation and money after closure

Managed product stock is always null, withdrawn offers included. Withdrawal removes acquisition prices and keeps
product and plan identities; admission rechecks publication, seller, acceptance, price and eligibility under locks.
`NativeCatalogue` creates and withdraws products with null stock and `NativeStock` refuses finite stock. Native
increment and decrement keep SQL null, so a cancellation cannot revive a withdrawn offer.

Native unpaid cron may cancel old Pending acquisitions and their pending invoices, a shared hosting invoice included
(`P/app/Console/Commands/CronJob.php`). Cron saves each invoice through its model. The immediate cancellation listener
updates pending invoices in bulk without invoice events. A Service after-commit wake and the runtime cursor check
retirement in both cases. A cancelled native status alone is insufficient proof for release or refund.
`AcquisitionRetirement` and `UnpaidAcquisitionProof` close an unpaid acquisition only with proof that nothing was
sent and nothing paid; staff retirement needs a reviewed reason, and automatic retirement also needs native service
and invoice cancellation. Partial, processing or late money stays for review. An unpaid Pending cancellation becomes
immediate before native persistence.

Unsafe paid in-flight ServiceCancellation creation and unsafe status changes are refused **before** their queued
side effects, by locked state and proof, whoever calls. The native immediate listener queues termination and cancels
the service and pending invoices (`P/app/Listeners/CancellationCreatedListener.php`), while acquisition funding
refuses cancelled services (`D/Domains/Money/Native/InvoiceFunding.php`); allowing it could strand reconciliation.
For a completed domain, end-of-period cancellation means **stop future renewal**, never registrar deletion
(`D/Domains/Renewal/Cycle/DomainBilling.php`). Already-paid obligations keep their evidence-based path.

A retained intent row (`domains_native_intents`) is committed before an allowed unpaid native write, so payment and
claim admission see it. It is never cleared automatically or by staff: a paused native request might still insert.
Missing intent storage refuses only lifecycle writes, with an upgrade message; native payment still sets Active.

Late money can set even a cancelled native service Active; cancelled to Active queues no CreateJob
(`P/app/Services/Service/RenewServiceService.php`). Domains records a discrepancy for staff, keeps closed requests
unspendable and never reopens a released name or credits the excess automatically. It never throws in the paid loop,
which would block hosting and Credit siblings.

Two owners decide refunds: `RefundProof` owns the proof (nothing sent, or after a send the registrar's matched final
refusal) and `CreditsRejectedRequests` owns credits and payment returns, including which need staff review
(`D/Domains/Money/Returns/`).

## Unsupported native features

Native gateway subscriptions and billing agreements for domain services, ServiceUpgrade and owner changes are
unsupported. Null expiry does not make subscriptions work with renewal invoices. Native billing-method writers stay
exposed (`P/app/Livewire/Services/Show.php`); scoped guards refuse what is unsafe. Catalogue mapping refuses upgrade
and config links.

## Retained native dates

`php artisan domains:native-expiry` lists managed services that still have a native date; a nonzero exit means some
remain and nothing changed. With processing paused and workers drained, `--clear` clears them, logs each ID and leaves
hosting and registrar dates alone. Validate again before restarting workers, and after raw, quiet or bulk maintenance.

## Holding controls

Staff with Manage domain operations and the holding permission can stop or resume renewal of one domain. Each action
needs a one-line reason, rechecks a 15-minute snapshot under the holding locks and appends encrypted before and after
evidence; 100 retained entries pause further changes. Stop prevents new paid and complimentary renewals; issued
debts stay payable and issued obligations keep their path, registrar spending included, so hold an unsent request
first to stop that. Native end-of-period rows mean the same. Resume may delete only reviewed end-of-period rows.
Neither action sends a registrar request, deletes a registration or changes registrar auto-renew.

[Checked Auto-renew](management.md#checked-auto-renew) changes the owner's preference. It uses
the same unpaid retirement as the domain page. The decision rolls back if cancellation or closure
fails. Only the ordinary page can seek cancellation of an open payment outside the transaction.

Upgrade rules are in [extension conventions](../paymenter-extension-conventions.md#keeping-paymenter-upgradable).
