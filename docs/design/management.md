# Domain management

The engine and provider ports behind owner and staff domain changes.
Source: Enom `444f31ce0bfd07216e5200544bffe863119d0e7d`, accepted fixes through
`f7175ff`, MIT copyright Autonomic Engineering. No provider acceptance is established offline.

`DomainManagement::request` authorizes the current native owner or freshly locked
`admin.domains.manage` staff. It freezes actor/reason/input/account/generation and an idempotency
key in a separate operation. Unsupported/unknown capabilities refuse. Holder processing and
native service/annual route/reservation/cancellation checks do not depend on today's seller.
DNS/SRV/DS require `domains_dns_tools` (default false); management writes require the independent
`WriteFeatures.management` and account acceptance (both default false).
The staff domain page edits nameservers, lock, contacts and DNS/SRV through `ManagementForms`, the
owner forms' path, so staff hit the same checks and `authorized_by` credits them: History names
them and the customer sees Staff.

One bounded preparation window runs outside locks. Current owner, staff permission, native
funding, lifecycle, configuration and all original desired inputs are checked again before a
single seal. The exact live request/context/driver grant is consumed once immediately before
one write. A descriptor cannot authorize itself. The account slot is shared with acquisition
and renewal. Paid privacy refuses unresolved account spending instead of assuming an in-flight
charge is zero. Unknown cost/balance refuses sending; no retail/cost floor exists.

Every write obtains fresh owned readback for its named section. Email acceptance means only
that the provider accepted an email request, never delivery or a displayed code. A ten-minute
cooldown covers owner and staff requests. Successful normalized facts are retained encrypted in
append-only `attempt.management_reads`, with action/key/generation/time; original acquisition
`attempt.corrections` remains unchanged. Completion does not advance domain expiry, native
service expiry or the renewal billing anchor. Unknown after sealing never re-enters dispatch.
Explicit `reconcile` performs reads only and cannot replay a write/email. After twenty fast
observations, sealed uncertain attempts reserve at most one recovery read per six hours;
reviewed Check status uses a fifteen-minute interval. Reservations commit before I/O and
use the normal account read allowance. The first twenty completed reads stay append-only;
a monotonic recovery number and latest result retain bounded recovery evidence. Crashes
and failed reads spend the interval without reopening dispatch. Expired sealed workers become uncertain; expired unsealed workers become held and definitely unsent, even with writes disabled.

Paid privacy creates one positive USD native null-reference invoice line using locked `domains_privacy_price`
and native exclusive tax once. It is independent of domain renewal and cannot activate or annualize a Service.
Issued routing/price/membership is immutable. Sending requires the entire native invoice's current net
succeeded funding. Purchase expects one year from dispatch day (source ±one-day date tolerance); renewal
requires the originally observed privacy base plus exactly one year. A captured original order ID and
full-year readback are both required. Fresh GetOrderDetail must match that captured ID, one domain/item,
successful/closed status and exactly one year before confirmation. Acknowledgements are retained before
readback; missing original acknowledgement cannot be invented by observation. Read-only resolution requires
current readable binding, independently of write gates, staff rights or lifecycle pauses. Staff can return the
payment of a paid, held, definitely-unsent request once (`Refunds::refundHeld`, then `creditRejected`): a card
share goes back to its original card payment and any other share becomes account credit (`ReceiptReturns::reserve`).
A sealed or unknown request cannot be returned this way. The return keeps the acquired domain and native
financial history.

## Source scenario inventory

| Frozen source behavior | Target test or explicit disposition |
| --- | --- |
| DomainManager/DomainOperations owner, staff, stale permission, active service, unresolved sibling and duplicate request | `management-test`: stranger, staff revocation, native drift, repeated key/write, completed evidence; native holding checks reuse the renewal holding checks |
| Empty nameserver list / UseDNS=default | Owner reset is an explicit confirmed `use_default` intent under a fresh nameservers form key and the existing engine grant. Enom alone accepts it and requires default-DNS readback. Bare empty lists remain invalid. |
| ModifyNS/GetDNS canonical hosts and Enom default nameserver equivalence | `management-test`; source-equivalent `.name-services.com` sets are normalized before readback comparison |
| Contacts one role/all four in one request; optional fields; collected roles; malformed/conflicting aliases | `management-test`; the owner form always sends all four, so a NotCollected role is skipped; a one-role request read back NotCollected can never confirm and ends `rejected`, not uncertain, because Enom accepts writes to roles it no longer keeps; `Contacts::read` and existing `enom-read-test` retain attributed fields/NotCollected/conflicting aliases; no account profile mutation |
| SetRegLock/GetRegLock and provider renewal-off | `management-test`; nullable flags never fabricate desired state; customer provider-renewal enable remains unsupported |
| epp_email success/unknown/cooldown; epp_sync acknowledgement | Email action tested with cooldown; acknowledgement-only sync has no retrieval result and is explicitly unsupported. No plaintext auth-code capability |
| billPrivacy/purchase/renew/full-term expiry/unknown/unsent refund | `management-privacy-test`; source invoice retail semantics retained; provider spending uses fresh known cost/balance |
| EnableServices/DisableServices existing subscription | `management-privacy-test`; toggles have no invoice; free privacy ports use the same actions without paid assumptions |
| SetHosts complete 0–50, all source types, MX-only preference, TXT bytes, stale preimage | `management-records-test`; `ManagementInput` retains A/AAAA/CNAME/URL/FRAME/MX/MXE/TXT; an empty list is a reply with `DomainServices/HostRecords` (True or blank) and no `host` |
| SetDomainSRVHosts service/protocol/target/uints; a name below the domain sent as `TCP.office`; unordered readback; explicit empty srv-records container | `management-records-test`; each send reuses the HostIDs read just before it (`Enom/SrvRecords`), because Enom keeps a record left out when the same call adds one without an ID |
| Add/DeleteDnsSec tuples; zero/single/repeated KeyData; count/duplicate/mixed/error refusal | `management-records-test`; accepted source algorithm/digest sets retained; unknown schemas refuse |
| Glue child-domain validation; public IPv4/IPv6 CIDRs; add/update/delete, fresh old IP, binary IP equality; unknown≠absent | `management-records-test`; only exact known 545 missing-host response proves absence. At both registrars a refused add or delete reads the host, and already as asked is done. A refused add that finds another address ends as `glue_host_exists`; any other refusal ends as `management_provider_refused`. An edit of a missing host ends unsent as `glue_host_gone`. Either way the address read is saved and nothing is tried again |
| Unknown mutations/read-only reconciliation/no refund or replay | All three new suites; missing original paid ID remains unresolved |
| Snapshot refresh/known-glue merge, safe client DTOs/masked email/CSRF/confirmation fields, staff forms, jobs | Shared refresh and projection come from retained facts; presentation, forms and staff workflows live in the owner and staff pages |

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
unsupported (NameSilo: auth-code display). NameSilo DS writes stay off until reviewed registry facts allow them.
Auth-code email must not claim delivery or display a code.

No scheduler may replay sealed management operations. Provider identity, origins/rates, Enom management
payload/readback vocabulary and price units still need controlled provider acceptance.

The seal, current funding check and atomic account slot are committed together by `consume`, immediately
before the single exchange. Preparation failures and rejected consume remain unsealed. Queued, held and unpaid
definitely-unsent management requests do not block renewal. `retire` requires current owner/staff permission,
matching frozen identity and no seal; unpaid privacy is owner-only, requires an untouched native
pending/cancelled invoice, and cancels that invoice. Paid or financially touched requests cannot retire.
Paid privacy requests require enabled management gates
and the owner before any provider read/invoice.

Neutral inputs: nameservers list; contacts role/contact using the contact field schema; lock boolean;
privacy/email/renewal-off empty input; DNS/SRV records plus preimage_digest; DS tuple;
glue child host and public IP (delete host only). `ManagementPayload::digest(rows,kind)`
hashes sorted canonical records, preserving TXT bytes and ignoring SRV provider host IDs.
Result facts: nameservers, locked, contacts/collected, auto_renew, privacy allowed/exists/enabled/
auto_renew/expiry/cost, records (DNS/SRV/DS), or glue host/IP. Facts stay encrypted and are not DTOs.
Acknowledgement IDs are retained only through the live sent grant, never from observation facts.

Late native payments on proven unsent privacy retirements are returned once (`Refunds::creditLate`): a card
receipt goes back to its original card payment, or a return the gateway already made is adopted
(`ReceiptReturns::adoptClosed`); other receipts become account credit. Staff can retry a failed return. Older or
unresolved evidence stays in review, with no new purchase or history deletion.

Documented Enom validation/policy/glue refusals are normalized separately from unknown errors. A documented
nonfinancial refusal is terminal rejected when readback does not confirm or is unavailable; it retains sealed
provider-refusal evidence and releases peer/renewal blocking. Any sealed uncertain operation, including
nonfinancial actions and auto-renewal-off, still blocks its own domain until resolved; it never blocks
spending on another domain merely because it is nonfinancial. Paid privacy refusals remain financially
uncertain: no sent or possibly-sent request is credited. No refusal label creates unsent proof. Account
spending checks include paid invoices/acquisition/renewal spending only. Slot availability is checked before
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

## NameSilo management

The account-bound NameSilo port (`Registrars/NameSilo/Management`) declares free privacy and supports nameservers,
contacts, lock/unlock, privacy toggles, auto-renewal off, auth-code email, registered-nameserver glue and DNS records.
DNS records change as a sequence of one-record writes, each confirmed against a fresh complete list. A write NameSilo
refuses while the list stays the same [ends the request](management-sequence.md). DS writes stay
off until reviewed registry facts allow them (`DsRegistryPolicy::DEPLOYMENT_FACTS` is empty today). Paid privacy,
auth-code display and DS without those facts refuse before I/O or billing. Interactive calls use `/api`,
background/reconciliation `/apibatch`; the injected sender inherits deadlines, budgets and the
1 MiB response bound. Preparation preserves every frozen desired key; the engine permits only
Enom's existing `old_ip` and paid `privacy_terms` enrichment (base remains frozen; renewal expected date follows that base, purchase target follows dispatch day).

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

NameSilo support reply 2026-10-18: registered-nameserver glue is IPv4 only for now. The adapter supports glue
add, update and delete (`addRegisteredNameServer`, `modifyRegisteredNameServer`, `deleteRegisteredNameServer`)
with one public IPv4 address per host and refuses IPv6 input before a write (`Registrars/NameSilo/Glue`;
`management-glue-namesilo-test`). NameSilo takes several, but its list then leaves out the host's name
(recorded 2026-12-22), so the shared input takes one address at every registrar. There is no provider
idempotency key: unknown-after-send stays read-only reconciliation and never replays. NameSilo's stated limits are per-account `/api` concurrency 1 with at least
1-second spacing and `/apibatch` concurrency 2 to 4.

## Nameserver switches and DNSSEC

A DS record at the registry names the keys of the DNS host that signs today, so any other nameservers would break the
domain. `OwnerNameservers::refusal` is the one rule. It refuses a switch while a DS record exists and for one day after
our last DS removal. While nobody has read the DS records, it refuses only the registrar's own nameservers, which never
sign. `DsState::nameserversWait` says what to wait for. The customer form, the staff form and the DNS records page ask
when they save. `DomainManagement` asks again under the lock before the send and ends the request unsent as
`nameservers_ds`. A correction after an order brings back the order's own nameservers and is not a switch.
Where our pages can't change DS records (`DsState::off`), `DsState::REMOVE` sends the customer to a ticket and
`DsState::REMOVE_STAFF` sends staff to the registrar account and then Sync now.

Before a transfer there is no DS list. `OwnerSetup` asks the registry's public RDAP answer instead, and a signed domain
takes only its present nameservers. The signed fact counts even when the rest of the answer can't be used. When the
registry doesn't name every nameserver, `DnsReader` is asked for the NS set, and when that fails too, no list is saved.
No registry answer refuses nothing.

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

Enom's SRV list can be unread while the DNS list is there. The page then says so and never calls the list empty or whole.

## Immediate controls

Nameservers, transfer lock, contacts, DNS/SRV and auth-code email save one durable operation,
then enter the interactive engine after the response, after commit. This path has our 75-second
execution budget and needs no permanent worker. The existing minute scheduler/worker remains
recovery if the response process dies or cannot start. Claims and send seals are unchanged;
a sealed unclear reply can only be read back. Privacy keeps its existing payment and queue path.

Under the domain lock, new nonces for the same unfinished setting return its operation. A new
choice retires an older definitely-unsent, unsealed request; claimed or sealed work finishes
first. DNS/SRV share a setting and are the exception: each save holds a whole list, so a new one is refused until the
earlier change finishes, or a new save can replace it because its rest can never be sent. Contact profile creation and contact association share one too. Once a
request has definitely failed, an explicit retry may create a new operation.

Both pages show stored progress on the control. Staff Livewire and the owner-only read endpoint
poll every two seconds, then every ten seconds after thirty seconds. Polls never call a provider.
Completion restores controls and reads confirmed facts; Saved does not mean DNS propagation.
NameSilo uses one contact Save. The same transaction freezes a prerequisite profile operation
and its association request. Each enters the existing engine with its own deadline, current
authority checks, reservation and sealed one-write grant; only one operation runs per entry.
The next worker entry continues the association after verified creation, without another owner
or staff action. Untouched replacement retires both operations. A proven unconsumed prerequisite
grant also permits a fresh ordinary save, closing the old pair while preserving its seal and
evidence. Sent or possibly sent creation cannot be replaced or replayed. Existing correction/profile
operations remain compatible. Shared owner/staff progress shows verified creation awaiting
application, amber support guidance for a lost creation ID, and association readback separately.

Profile readback reuses the registration verifier: exact returned ID, non-default profile,
owner-bound retained proof, exact contact fields and documented US/CA phone equivalence.
Association rechecks that isolated profile and the selected roles. Unknown creation with no
original returned ID cannot continue. Known-ID recovery reads only; an unknown association
also reconciles read-only. No contactUpdate or shared/default profile edit is permitted.
The shared protocol prerequisite descriptor is optional; Enom still enters one operation.

Enom's accepted deployment protocol now includes SynchAuthInfo. Existing saved management
acceptance deliberately stops matching: review and save management acceptance for the expanded
command set before enabling these controls on that deployment. Live activation gates remain.
Email goes to the domain owner's address at Enom, or NameSilo's administrative contact under its existing
API contract. The ten-minute cooldown is our rule. Accepted means accepted for sending, never
proof of delivery; no plaintext auth code is returned, displayed or logged.
