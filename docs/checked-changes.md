# Checked changes from another extension

For an extension or panel that changes a domain after its own approval step, such as an assistant. The contracts are
`Contracts\DomainChanges` and `Contracts\DnsChanges`. The rules every change follows are in
[management](design/management.md). Tests: `tests/checked-*-test.php`.

Two rules come first:

- After a lost reply, call `status` with the same reference. Never submit again to settle an unknown result.
- Get the person's approval, give it an end time and use it up once. Commit that and the reference before `submit`, and
  call `submit` outside any transaction.

## Any change

A trusted host chooses a case of `Contracts\DomainChanges`. For `Dns`, supply `before` and `after` as
[below](#one-dns-change-by-the-owner). The original owner-only API uses the same writer.

```php
$kind = DomainChanges::Dns;
$preview = $kind->preview($actor, $ownerId, $domainId, ['before'=>$old, 'after'=>$new]);
// After the host has consumed the approval and committed its reference:
$result = $kind->submit($actor, $ownerId, $domainId, $reference, $preview['token']);
$result = $kind->status($reader, $ownerId, $domainId, $reference);
```

Pass the authenticated user and the account that owns the domain separately. Show the returned
`change` with its `kind`, `actor_id` and `owner_id`. Keep it together with the opaque `token` privately.
Use a unique UUID or its SHA-256 in lowercase hex. A reference belongs to one owner
across actors, domains and changes.

The writer checks the customer or the staff member's current View domains and Manage domain
operations permissions under lock. DNS and nameserver changes check staff again at dispatch. The owner can look up a
staff change. Staff with View domains can look up a result with the original owner ID even after
ownership changes. Neither customer can use that past ownership to look it up.

History rows have a nullable `reference`. A checked DNS edit, nameserver change, Auto-renew switch or new renewal order
carries the original owner's reference as 64 lowercase hex digits. UUID callers match the SHA-256 of the lowercase UUID.
Match host labels by all three fields, `owner_id`, `domain_id` and `reference`. The owner ID is present only for a
matching checked request. An ordinary change has no label.

Results include `kind`, `state`, `operation_id`, `reason` and `next`. The caller can match a non-null
reason with `Contracts\ChangeReason::from`. Follow `next` to correct input, preview again, wait,
open the domain page (`domain_page`), check status, investigate a reference conflict or stop for
denied access. A missing result proves nothing. The host retains any refusal before admission.

For one owner's page, pass up to 1,000 requests to `DomainChanges::statuses($owner, $requests)`.
Each entry has an integer `domain_id`, a `kind` of `dns`, `nameservers`, `auto_renew` or `renew_now`,
and the original `reference`. The result maps each supplied reference to the same answer as `status`.
One reference can name only one kind and domain in a call. The read uses local rows and up to
five queries for the page. The owner must still own the domain, service and order.

Use both `state` and `reason`. A matching receipt gives `confirmed`, including a cold event.
A management change can be `waiting`, `sent` pending readback, `refused` or `unknown` with an
operation id while the outcome remains unresolved. An unknown result with `reason=no_request`
means no matching record is visible. This includes an erased receipt and a reference for
another owner or domain. Losing access to the domain itself gives `not_owner` for every reference.
Unreadable evidence gives `outcome_unavailable`.

When recorded, a DNS result gives the approved `action` (`add`, `change` or `delete`) and `in_use`.
False means the edit concerned saved records outside the active delegation. An Auto-renew receipt
gives `enabled`. If the switch applied to later years only, `renewal_step` records the advice at
approval (`renew_now` or `support`). Older receipts can lack these qualifiers. Check current
eligibility separately before offering a new order.

## Checked nameservers

Use `DomainChanges::Nameservers` with `['nameservers'=>['ns1.example.net','ns2.example.net']]`.
Supply the whole list. Show the domain and both lists, `before` and `after`. For each side with
`before_external` or `after_external` set, say “We can’t see the records there.” A move between two
external providers is allowed. Neither their records nor the result of propagation is known.

Show which hosts serve the shop's zone (`before_local` and `after_local`), especially when a list
includes external hosts too. Show every row in `stop_serving`, `start_serving` and `still_serving`,
grouped by type with mail first. Each list describes the shop's zone. A switch leaves its records
saved. Keep priorities, TXT content, SRV and other record fields and show `ttl_seconds` where
present. An SRV target of `.` means the service is unavailable. A null MX has priority 0 and
target `.` and says the domain accepts no mail.

If `forwarding` contains a URL, show the destination and say that the switch ends this redirect.
NameSilo can forward a domain even when both lists are external. The shop needs a known destination
or evidence that forwarding is off. Other redirects appear as records.

Invalid hosts need corrected input. A conflicting operation needs to finish first. Open the
domain page for incomplete local evidence, DNSSEC protection
(`nameservers_ds`), missing child host addresses (`nameservers_glue`) or a prerequisite change.
The ordinary management writer checks the original delegation, DS records, any required glue
and the affected zone and forwarding again before it sends. A different record order alone
leaves the approval valid. An external change after the last read is possible.
Use status after a lost response. Confirmation means the registrar reported the requested
nameservers and, for NameSilo, that forwarding is off. It cannot establish which records an
outside provider serves.

## Checked Auto-renew

Use `DomainChanges::AutoRenew` with one boolean, `['enabled'=>false]` for Off or `true` for On.
Staff also need the holding's Stop or Resume permission respectively. This changes the owner's
preference. It cannot remove a staff stop, adoption restriction or native cancellation.

Show `before`, `after`, `future_billing` (off, complimentary or priced at issue), and whether the
service has a supported `auto_pay_method`. The expiry and configured issue and due days in
`calendar` describe the regular cycle. Eligibility, price and payment authority are checked at
issue. The switch itself issues no invoice, charges nothing and sends no registrar request.

When `bill_on_next_scan` is true, show `next_invoice` before requesting approval. It gives the
one-year term, current and expected expiry, due date, currency, total, automatic account credit and
balance in minor units. Credit pays all or none. `auto_pay_possible` means the balance may be
collected by the saved method if still authorized at issue. The writer repeats this decision under
lock. An issue window opening, price change or different credit payment stops the switch with
`billing_changed`. `billing_busy` means the transaction rolled back due to contention.

If `renew_now_by` has a date, the next scan cannot give enough notice to issue this term's bill.
Turning On still works for future terms. Show the last order day and offer Renew now when
`renew_now_available` is true. Otherwise direct the customer to support before that deadline.
A returned renewal whose replacement decision is still open stops On with `invoice_review`.
Only the normal recovery or staff decision can authorize a replacement. A later preview will
include any new bill and the credit that could pay it.

Show every entry in `invoices`, including earlier cycles. Each identifies its term, base expiry,
status, due day, total, balance and payments in progress. `payment_state` is `processing`,
`checking` or `reviewing` while an unpaid balance awaits a payment result, and null otherwise.
Show that state in place of Unpaid and leave out prompts to pay. A card payment can be in
flight before any transaction appears in `processing`. Amounts are minor units of the named
currency. Off can `cancel` the invoice and request, `close_request` for an already cancelled bill,
or `keep_processing` until the payment succeeds or fails. Payment can still renew the domain.
A failed payment can leave the bill eligible for cleanup. `unchanged` leaves an obligation alone.
`stop_auto_pay` gives the amount, Unix time and retry flag of a scheduled charge that will stop.
An Off approval that cannot close or safely keep a bill needs the domain page. Preview and submit
use the same locked payment checks. Neither can send a cancellation.

A confirmation includes `event_id` and the saved `enabled` value. A repeat or later status call
returns that choice even if the owner has changed it since. `already_set` requires no action.
A callback can fail after commit. For `outcome_unavailable` check status by reference.

## Checked Renew now

Use `DomainChanges::RenewNow` with `['years'=>2]` for a two-year request. Pass a whole number
of years. Staff also need View invoices and Create invoices. Lookup by staff needs View domains
and View invoices. Approval authorizes only the invoice. The customer pays through the usual
invoice page. Link it using the host's own invoice access checks.

Show the domain, `requested_years`, actual `years`, `expiry`, `expected_expiry`, `due`, `currency`,
`total_minor`, `tax_minor` and `due_minor`. Amounts are in minor units. Show any `earlier_invoices`
closed unpaid. `regular_issue` is the scheduled issue day. Show `early_close_at` (Unix seconds)
only when present. For a new invoice it projects when the unpaid week would end if ordered now.
The week starts at creation. If it ends on or after regular issue, there is no early closure and
the field is null. Approval checks that the same rule still applies even across midnight.
For reuse, the original order fixes the closing instant and approval checks that exact time.
An invoice already eligible to close needs the domain page.

On the invoice page use `Reads::renewalPayment($invoiceId, $ownerId)`. It returns null while
payment is processing or the invoice is no longer payable. When `early_close_at` is present, read
`closing` too. While it is false, show in the customer's time zone when the unpaid invoice closes.
Once it is true that time has passed: show no time, keep the payment button, and say that the
invoice can still be paid and will be cancelled soon if it isn't.
`RequestStatus::earlyCancellation($at, $closing)` has both sentences. Do not promise that the domain
can renew later, because an open invoice does not settle that. The owned domain gives the local
time in `invoiceLink['closes']` and the same flag in `invoiceLink['closing']`. The domain keeps its
expiry and the invoice keeps its due day. The regular renewal deadline (`last_payment`, locally
`invoiceLink['pay_by']`) and its last week (`near`) stay the same.

For one owner's invoice list, call `Reads::earlyRenewalClosures($invoiceIds, $ownerId)` once
per page. It returns the same `early_close_at` Unix seconds keyed by invoice id. Invoices
without an early cancellation time are omitted. When a time has already passed,
show none in the list.

Tax follows the full invoice line and any saved tax rate. A gateway payment with an open result
blocks reuse even before a payment appears on the invoice.
The approved action applies no account credit and starts no charge.

* For `reused=false`, `invoice_id` and `number` are null until issue. Show the last order day
  (`order_by`) and the annual service price (`annual_service_minor`). After approval the native
  writer issues a pending invoice for the selected term. The host should open the resulting invoice.
* For `reused=true`, show the existing `invoice_id`, `number`, `status` and actual term even if
  it differs from the requested term. Link to this invoice immediately. Show any `processing`
  payments and `auto_pay` amount, Unix time and retry flag. A previous payment can still finish.
  Recording reuse preserves that invoice and all collection instructions.

The writer checks the decision again under lock before changing a price or creating an invoice.
A changed amount returns `price_changed`. A different issue decision, due date or payment
returns `billing_changed`. Ask for a new preview. Use the domain page for late, complimentary,
redemption or uncertain orders. This contract cannot repair, cancel or retry an earlier request.

A confirmed result includes `event_id`, `operation_id`, `invoice_id` and `reused`. Only the
invoice decision is confirmed. Payment and registrar renewal have their own outcomes. After
a lost reply use `status` with the original reference. A later reuse has its own receipt and
preserves the original attribution in History.

## One DNS change by the owner

Use `Contracts\DnsChanges` with the authenticated owner and the Domains ID. Show the owner the
returned `change` fields `domain`, `before`, `after`, `in_use` and any `ttl_seconds`. Store the opaque
`token` from the same response privately on the server with one unique reference per approval.
The token freezes the edit.

```php
use Paymenter\Extensions\Servers\Domains\Contracts\DnsChanges;

$preview = DnsChanges::preview($owner, $domainId,
    ['type'=>'A', 'name'=>'www', 'value'=>'192.0.2.1'],
    ['type'=>'A', 'name'=>'www', 'value'=>'192.0.2.2']);
if ($preview['state'] !== 'preview') { return $preview; }
$token = $preview['token'];
$reference = bin2hex(random_bytes(32));

// After consuming the approval, load the saved pair for this owner and domain.
$result = DnsChanges::submit($owner, $domainId, $reference, $token);
// Also works if the submission response was lost.
$result = DnsChanges::status($owner, $domainId, $reference);
```

Pass the exact old row, or null to add. A null new row deletes. Use the editor's string fields
and an empty name for the domain itself. Only the DNS list is supported. A separate SRV list, a
prerequisite or a second write needs the normal page. NameSilo submission reads current inventory.
Preview and status use local data. Under the domain lock Domains checks ownership, binding, both list
digests, the frozen replacement and any planned step. It never replaces an earlier request here.
Before sending, Domains checks the approved nameservers and records against the locked domain and
fresh registrar reads. A delegation change stops the request unsent with `delegation_changed`.

Enom replaces the host list and normalizes host spelling, including unchanged names. It reports no
TTL. The lock covers shop writers only. An outside edit at the registrar between the read and the
write can be lost.

Submission and status return `operation_id`, `state` and `reason`. A repeat with the same owner, domain,
reference and frozen change returns that operation. References are scoped to the owner, who cannot
reuse one for another domain or change. Use `status` with that same reference to recover whenever
submission may have run, even if the token is unreadable. For an unsubmitted edit with an unreadable
or incompatible token (`invalid_preview`), start a new preview and obtain fresh approval.

| State | Meaning |
|---|---|
| `waiting` | Accepted and waiting to send. |
| `sent` | The registrar acknowledged the write. Readback is pending or failed. |
| `confirmed` | The registrar's records confirmed the edit. DNS caches can still show the old answer. |
| `refused` | Check `reason`. Wait for `earlier_request`, preview again for `records_changed`, and investigate `reference_conflict`. A null ID means this call returned no operation. |
| `unknown` | Check status again with the same reference. `no_request` means no matching commit is visible yet. Never issue another write to settle an unknown outcome. |
