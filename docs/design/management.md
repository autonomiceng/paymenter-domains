# Domain management

The engine and provider ports behind owner and staff domain changes.

`DomainManagement::request` authorizes the current native owner or freshly locked
`admin.domains.manage` staff. It freezes actor/reason/input/account/generation and an idempotency
key in a separate operation. Unsupported/unknown capabilities refuse. Holder processing and
native service/annual route/reservation/cancellation checks do not depend on today's seller.
Management writes, DNS/SRV/DS included, need the account's composed management feature (`WriteFeatures`) and
Registrar requests on. Nothing else is saved for them.
The staff domain page edits nameservers, lock, contacts and DNS/SRV through `ManagementForms`, the
owner forms' path, so staff hit the same checks and `authorized_by` credits them: History names
them and the customer sees Staff.

One bounded preparation window runs outside locks. Current owner, staff permission, native
funding, lifecycle, configuration and all original desired inputs are checked again before a
single seal. The exact live request/context/driver grant is consumed once immediately before
one write. A descriptor cannot authorize itself. The account slot is shared with acquisition
and renewal.
A paid order keeps the slot for the whole account interval. A free change gives it back once its answer is
recorded, while ten seconds or more are left; with less, or without a clear answer, the slot runs out by itself.
A change still queued after its run comes back once: a second after a taken slot ends, or at once when the slot is
free. Each scheduler pass first wakes queued changes that were never sent, the newest request first.

Every write obtains fresh owned readback for its named section. Email acceptance means only
that the provider accepted an email request, never delivery or a displayed code. A ten-minute
cooldown covers owner and staff requests. Successful normalized facts are retained encrypted as
append-only `management_readback` evidence rows (`ManagementEvidenceKind::Readback`); the original acquisition's
corrections remain unchanged. Completion does not advance domain expiry, native
service expiry or the renewal billing anchor. Unknown after sealing never re-enters dispatch.
Explicit `reconcile` performs reads only and cannot replay a write/email. After twenty fast
observations, sealed uncertain attempts reserve at most one recovery read per six hours;
reviewed Check status uses a fifteen-minute interval. Reservations commit before I/O and
use the normal account read allowance. The first twenty completed reads stay append-only;
a monotonic recovery number and latest result retain bounded recovery evidence. Crashes
and failed reads spend the interval without reopening dispatch. Expired sealed workers become uncertain; expired unsealed workers become held and definitely unsent, even with writes disabled.

Privacy changes use the existing domain and have no separate invoice. Enom requires an existing service.
The `registrar_privacy` setting stores each registrar’s choice by key. NameSilo defaults to `included` and Enom to `not_offered`.
Eligibility comes from the registrar profile. Checkout saves the choice on the domain and the order.
A completed transfer missing requested protection can get a free correction. Extra protection stays on.
Only a confirmed customer change updates the saved preference. Unlock and auth code requests can proceed
while a privacy change awaits confirmation.

## Enom facts

- Contacts: Enom accepts a write to a role it reports as `NotCollected` and keeps nothing, so a one-role change read
  back as `NotCollected` ends rejected, never confirmed. The owner form sends all four roles.
- Nameservers: an empty list is invalid. A reset to Enom's own DNS is an explicit `use_default` choice, read back as
  Enom's `.name-services.com` set. NameSilo offers no reset.
- SRV: one call replaces the whole list only if every saved HostID is reused before a new row goes without one; Enom
  keeps a record whose ID is left out (`Enom/SrvRecords`).
- Glue: only the exact "Error 545 - Name server does not exist" reply proves a host is absent
  (`Enom/Api/ResponseParser`). A refused add or delete reads the host, and one already as asked is done. A refused add
  that finds another address ends as `glue_host_exists`, any other refusal as `management_provider_refused`, and an
  edit of a missing host ends unsent as `glue_host_gone`.

## Provider adapter contract

Each adapter extends `Contracts/ManagementProtocol`: account-bound capabilities, local action validation,
bounded named `prepare` and read-only `observe`, and one `apply` write through the protected single-use
`write` method. There is no public arbitrary command sender. Preserve the context's
interactive/background origin, deadline and per-wire budget. Each adapter declares its privacy mode: Enom
declares `PrivacyMode::Paid` and maps `privacy_purchase` and `privacy_renew` to provider commands; NameSilo
declares `PrivacyMode::Free` and refuses paid privacy purchase and renewal. Free toggles create no invoice. The shared
`ManagementPayload::normalize(action,payload,name,registrar)` defines canonical shapes; adapters narrow
supported types and limits. Whole-list DNS and provider-specific absence proofs remain adapter-specific.
NameSilo contacts require copy-on-write customer profiles, non-default readback and asynchronous association
confirmation under the contact profile authority. Capabilities an adapter does not support stay explicitly
unsupported (NameSilo: auth-code display).
Auth-code email must not claim delivery or display a code.

No scheduler may replay sealed management operations. Provider identity, origins/rates, Enom management
payload/readback vocabulary and price units still need controlled provider acceptance.

The seal, current funding check and atomic account slot are committed together by `consume`, immediately
before the single exchange. Preparation failures and rejected consume remain unsealed. Queued, held and unpaid
definitely-unsent management requests do not block renewal. `retire` requires current owner/staff permission,
matching frozen identity and no seal.

Neutral inputs: nameservers list; contacts role/contact using the contact field schema; lock boolean;
privacy/email/renewal-off empty input; DNS/SRV records plus preimage_digest; DS tuple;
glue child host and public IP (delete host only). `ManagementPayload::digest(rows,kind)`
hashes sorted canonical records, preserving TXT bytes and ignoring SRV provider host IDs.
Result facts: nameservers, locked, contacts/collected, auto_renew, privacy allowed/exists/enabled/
auto_renew/expiry/cost, records (DNS/SRV/DS), or glue host/IP. Facts stay encrypted and are not DTOs.
Acknowledgement IDs are retained only through the live sent grant, never from observation facts.

Documented Enom validation/policy/glue refusals are normalized separately from unknown errors. A documented
nonfinancial refusal is terminal rejected when readback does not confirm or is unavailable; it retains sealed
provider-refusal evidence and releases peer/renewal blocking. Any sealed uncertain operation, including
nonfinancial actions and auto-renewal-off, still blocks its own domain until resolved; it never blocks
spending on another domain merely because it is nonfinancial. Two sent requests hold less. An auth code email the
registrar's reply never confirmed holds only contacts, the lock, privacy and another email, and closes itself as not
confirmed ten minutes after it was sent, with nothing sent again. A renewal the registrar accepted holds no change
while it waits for its confirmation; one with an unknown reply holds them all. An unanswered settings change
does not block a paid renewal’s own correction to turn registrar auto-renew off. Slot availability is checked before
claim and acquired at consume. A temporary postclaim slot/spending conflict or our own call limit leaves the
request queued and uses no try. A failed preparation is held and queued again after 15 minutes, up to five
times. Both may be claimed again only before any seal; old contexts fail changed-stamp validation, and the
immutable claim identity/history is retained. Beyond the bound, a held definitely-unsent request
requires explicit disposition/refund. Unknown claims never gain this retry encoding; a claim that ended
before its seal is released first and then waits the same 15 minutes. Email cooldown
is rechecked at consume.

Caller reason is allowlisted for internal compatibility only; audit reason is always derived from current
actor ownership.

A staff disposition of sealed-uncertain management may release domain/renewal peer blocking, but must never imply definitely-unsent proof, a refund, resend or
financial settlement; paid financial uncertainty remains separate.

Staff alerts and History give accepted paid registrations and renewals two hours from the send, even if a check
finds a charge difference. After that the usual review rules apply, as they do from the start for a lost reply.
A sent settings change waits for up to five planned reads (`RegistrarCheck::ahead`).

## NameSilo management

The account-bound NameSilo port (`Registrars/NameSilo/Management`) declares free privacy and supports nameservers,
contacts, lock/unlock, privacy toggles, auto-renewal off, auth-code email, registered-nameserver glue, DNS records and
[DS records](namesilo-ds-primitives.md). DNS and DS records change as a sequence of one-record writes, each confirmed against a fresh complete list. A write NameSilo
refuses while the list stays the same [ends the request](management-sequence.md). Paid privacy
and auth-code display refuse before I/O or billing. Interactive calls use `/api`,
background/reconciliation `/apibatch`; the injected sender inherits deadlines, budgets and the
1 MiB response bound. Preparation preserves every frozen desired key; the engine permits only
Enom's `old_ip` and paid `privacy_terms` enrichment (base remains frozen; renewal expected date follows that base, purchase target follows dispatch day).

Contacts require two explicitly authorized operations. `contact_profile` takes role/contact,
creates one non-default profile, retains its original acknowledged ID and exact field readback
in owner/account-bound encrypted evidence. `contacts` takes the same role/contact and reserves
that stage once, internally freezing its operation key; callers cannot supply a profile ID.
Association requires durable creation proof plus fresh named non-default field readback,
then spends its own single grant on `contactDomainAssociate`. Delayed association confirmation
uses read-only reconciliation without reusing either write grant. Profiles are never updated,
shared or selected by caller ID. When the creation reply is lost, the next read looks in the complete
`contactList` for an owned contact with exactly the request's details, by the rule orders use
(`ProfileContactOperations::created`). A match becomes the stage's profile. None ends the stage and its
waiting `contacts` request as refused, so the owner can save again. An incomplete or failed list proves nothing.

An explicit `correction` acquisition key authorizes only separately requested NameSilo
nameserver/contact/privacy/auto-renewal corrections matching the sealed original input. Current
native net payment, owner/staff permission, holding/account/generation and lifecycle are checked
again before seal, including while an owned transfer remains pending for correction. This does
not complete, replay, settle or modify the acquisition, its corrections, expiry or billing anchor.

Email success means request acceptance only. Readback failure/unknown sends remain unresolved without replay.
Completed, key-linked correction siblings may pass acquisition reconciliation's peer check only
with matching management evidence; independently proven original charge/ownership/expiry/flags
still control acquisition completion. Definitely-unsent linked corrections (queued, held or retired) also release
that peer check; consume still checks current acquisition authority. Sealed uncertain corrections
continue to block until staff disposition. Unrelated management does not gain this exception. Idempotent association retries
reuse the originally frozen stage even when a newer matching stage has since been created.
Contact staging/association recheck an explicitly empty supported ordinary registry schema.

NameSilo support: registered-nameserver glue is IPv4 only. The adapter supports glue
add, update and delete (`addRegisteredNameServer`, `modifyRegisteredNameServer`, `deleteRegisteredNameServer`)
with one public IPv4 address per host and refuses IPv6 input before a write (`Registrars/NameSilo/Glue`). NameSilo takes several, but its list then leaves out the host's name
so the shared input takes one address at every registrar. There is no provider
idempotency key: unknown-after-send stays read-only reconciliation and never replays. NameSilo's stated limits are per-account `/api` concurrency 1 with at least
1-second spacing and `/apibatch` concurrency 2 to 4.

## Nameserver switches and DNSSEC

A DS record at the registry names the keys of the DNS host that signs today, so any other nameservers would break the
domain. `OwnerNameservers::refusal` is the one rule. It refuses a switch while a DS record exists and for one day after
our last DS removal. While nobody has read the DS records, it refuses only the registrar's own nameservers, which never
sign. `DsState::nameserversWait` says what to wait for. The customer form, the staff form and the DNS records page ask
when they save. `DomainManagement` asks again under the lock before the send and ends the request unsent as
`nameservers_ds`. A correction after an order brings back the order's own nameservers and is not a switch.

Before a transfer there is no DS list. `OwnerSetup` asks the registry's public RDAP answer instead, and a signed domain
takes only its present nameservers. The signed fact counts even when the rest of the answer can't be used. When the
registry doesn't name every nameserver, no list is saved: a public DNS answer doesn't prove what the registry holds. No
registry answer refuses nothing.

## DNS records page

`/domains/<id>/dns` shows every record the registrar keeps in one list, SRV included. A customer adds, edits or
deletes one record; `OwnerRecords::replacement` puts it into the full list that `ManagementForms` already takes, so
the staff dialog and the page share one save. The page carries a digest of the list it showed, and a save against
another list is refused. A save is built from the records last read, never from a list that shows a change under way.
The types, their fields and their checks are one table, `Management/Records/DnsRecord`.
Enom keeps SRV in a list of its own, so a saved record cannot change between SRV and another type there.

While the domain uses other nameservers, the same page edits the records the registrar keeps for later. Its switch
sends the registrar's nameservers through the nameservers form, so the DNSSEC rule above holds, and the page says what
to wait for. Domains hosted with us and domains whose nameservers are mixed or unread have no page.

A change that is not finished shows `plain` from `ManagementProgress`: the words of the domain page without a request
number or steps, and null when nobody knows the result and only a ticket helps. While that is a nameserver change, the
page does not say whether the records are in use, and once it may have been sent (`sent`), the nameservers before it
are only the previous ones. `OwnerRecords::left` names the records a
request has still to take away and write, so a save that ended halfway comes back in the form with only what is missing.
The form says how it ended (`DnsPage::ending`), and names the registrar only for a recorded refusal.

For Enom records saved on other nameservers, the customer and staff editors reuse a complete DNS and SRV
read for five minutes. That covers moving between records during a short edit. Each save still compares the
registrar's current list before writing. Its confirmed result replaces that list without extending the time
on the other one. A change of nameservers, a failed read or either list missing ends reuse.

The customer page opens from the stored observation. It dates the records by the older of the two reads.
When a read is due, the browser requests the same owner page once with `?check=1`. Without script a link
makes that request. The page shows a reading state until the first list arrives. A failed or skipped read
can leave the last known rows on screen, but those rows never authorize a change. If a form is open, a
change elsewhere updates the surrounding rows while leaving the fields, original row key and digest in place.
An edit whose key disappeared cannot become an addition. Only a single record with the original name and
type can be offered for explicit replacement, and that choice is bound to the list reviewed. An ambiguous or
missing target stays in the form for copying. A customer can check again after a failed read with all the
draft fields attached. That request only reads records.

The switch on this page reads both saved lists when it opens and again at confirmation. A partial read
keeps the switch closed. If the lists changed, the customer sees the new records before asking again.

Enom's SRV list can be unread while the DNS list is there. The page then says so and never calls the list empty or whole.

## Checked changes

A trusted host chooses a case of `Contracts\DomainChanges`. For `Dns`, supply `before` and `after` as
[below](#dns-changes-from-another-extension). The original owner-only API uses the same writer.

```php
$kind = DomainChanges::Dns;
$preview = $kind->preview($actor, $ownerId, $domainId, ['before'=>$old, 'after'=>$new]);
// After the host has consumed the approval and committed its reference:
$result = $kind->submit($actor, $ownerId, $domainId, $reference, $preview['token']);
$result = $kind->status($reader, $ownerId, $domainId, $reference);
```

Pass the authenticated user and the account that owns the domain separately. Show the returned
`change` with its `kind`, `actor_id` and `owner_id`. Keep it together with the opaque `token` privately.
The host obtains approval, sets its lifetime and consumes it once before submission outside any
transaction. Use a unique UUID or its SHA-256 in lowercase hex. A reference belongs to one owner
across actors, domains and changes. Never resubmit to recover from an unanswered call.

The writer checks the customer or the staff member's current View domains and Manage domain
operations permissions under lock. DNS and nameserver changes check staff again at dispatch. The owner can look up a
staff change. Staff with View domains can look up a result with the original owner ID even after
ownership changes. Neither customer can use that past ownership to look it up.

History rows have a nullable `reference`. A checked DNS edit, nameserver change, Auto-renew switch or new renewal order carries the original
owner's reference as 64 lowercase hex digits. UUID callers match the SHA-256 of the lowercase UUID.
Match host labels by all three fields, `owner_id`, `domain_id` and `reference`. The owner ID is
present only for a matching checked request. An ordinary change has no label.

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
Unreadable evidence gives `outcome_unavailable`. Never submit again to resolve any of these cases.

When recorded, a DNS result gives the approved `action` (`add`, `change` or `delete`) and `in_use`.
False means the edit concerned saved records outside the active delegation. An Auto-renew receipt
gives `enabled`. If the switch applied to later years only, `renewal_step` records the advice at
approval (`renew_now` or `support`). Older receipts can lack these qualifiers. Check current
eligibility separately before offering a new order.

### Checked nameservers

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

### Checked Auto-renew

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

### Checked Renew now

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
payment is processing or the invoice is no longer payable. When `early_close_at` is present,
show when the unpaid invoice closes in the customer's time zone. The domain keeps its expiry
and the invoice keeps its due day. The owned domain gives the local closing time in
`invoiceLink['closes']`. The regular renewal deadline (`last_payment`, locally
`invoiceLink['pay_by']`) and its last week (`near`) stay the same. Missing the early
invoice still leaves the regular renewal available.

For one owner's invoice list, call `Reads::earlyRenewalClosures($invoiceIds, $ownerId)` once
per page. It returns the same `early_close_at` Unix seconds keyed by invoice id. Invoices
without an early cancellation time are omitted.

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

## DNS changes from another extension

Use `Contracts\DnsChanges` with the authenticated owner and the Domains ID. Show the owner the
returned `change` fields `domain`, `before`, `after`, `in_use` and any `ttl_seconds`. Store the opaque
`token` from the same response privately on the server with one unique reference per approval.
The token freezes the edit. Your extension must collect the owner's approval, expire it and consume
it once. Commit that decision and the reference before calling `submit` outside a transaction.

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

## Immediate controls

Nameservers, transfer lock, contacts, DNS/SRV and auth-code email save one durable operation,
then enter the interactive engine after the response, after commit. This path has our 75-second
execution budget and needs no permanent worker. The minute scheduler and worker recover the
operation if the response process dies or cannot start. A sealed unclear reply can only be read back.

Under the domain lock, new nonces for the same unfinished setting return its operation. A new
choice retires an older definitely-unsent, unsealed request; claimed or sealed work finishes
first. DNS/SRV share a setting and are the exception: each save holds a whole list, so a new one is refused until the
earlier change finishes, or a new save can replace it because its rest can never be sent. Contact profile creation and contact association share one too. Once a
request has definitely failed, an explicit retry may create a new operation.

Both pages show stored progress on the control. Staff Livewire and the owner-only read endpoint
poll every two seconds, then every ten seconds after thirty seconds. The owner page checks first after half a second. Polls never call a provider.
Completion restores controls and reads confirmed facts; Saved does not mean DNS propagation.
NameSilo uses one contact Save. The same transaction freezes a prerequisite profile operation
and its association request. Each enters the engine with its own deadline, current
authority checks, reservation and sealed one-write grant; only one operation runs per entry.
The next worker entry continues the association after verified creation, without another owner
or staff action. Untouched replacement retires both operations. A proven unconsumed prerequisite
grant also permits a fresh ordinary save, closing the old pair while preserving its seal and
evidence. Sent or possibly sent creation cannot be replaced or replayed.
Shared owner/staff progress shows verified creation awaiting
application, amber support guidance for a lost creation ID, and association readback separately.

Profile readback reuses the registration verifier: exact returned ID, non-default profile,
owner-bound retained proof, exact contact fields and documented US/CA phone equivalence.
Association rechecks that isolated profile and the selected roles. Unknown creation with no
original returned ID cannot continue. Known-ID recovery reads only; an unknown association
also reconciles read-only. No contactUpdate or shared/default profile edit is permitted.
The shared protocol prerequisite descriptor is optional; Enom still enters one operation.

Enom's deployment protocol includes SynchAuthInfo. Live activation gates remain.
Email goes to the domain owner's address at Enom, or NameSilo's administrative contact. The ten-minute cooldown is our rule. Accepted means accepted for sending, never
proof of delivery; no plaintext auth code is returned, displayed or logged.
