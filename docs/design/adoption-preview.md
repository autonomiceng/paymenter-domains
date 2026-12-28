# Adoption preview boundary

[Imports](../adoption.md) are off by default. Preview evidence is never a holding, payment, dispatch
permission or renewal anchor. NameSilo imports read through the deployment's admitted read runtime.

The shared preview depends on `Contracts/AdoptionSource`, selected through the registrar's
explicit import factory. `AccountBindings` rechecks the binding, current credentials and
site before construction and after the unlocked read. A general reader or balance-only
composition cannot supply import authority. Enom and NameSilo each have one
(`RegistrarFactories::enomAdoption` and `bootstrapNameSilo`).

`Data/Adoption/AdoptionReadback` carries the exact name/account, nullable opaque reference,
expiry with precision/provenance, explicit auto-renew/ordinary/hold/redemption facts
and adapter command-set version. Unknown facts stay unknown. Preview requires positive
ordinary-domain proof and renewal off; it does not infer these from a TLD price or a
missing reference. Local timestamps without a proven zone refuse. Null references do
not collide with other null references; present references still enforce identity checks.
Mapping and confirmation retain the chosen registrar and the native lock order,
replay checks and a second unlocked read before local commit. See [NameSilo import](namesilo-import.md) for the NameSilo adapter and its renewal restriction.

## Account discovery

The list, refresh and exact checks require the [view and preview permissions](../adoption.md).
Pending and active local services get a fallback row only if no account in the same
environment lists the name. Other services still count when checking for conflicts.
Only confirmation requires enabled imports and all five permissions.
`Contracts/InventorySource` adds page reads to an account-bound import reader. Enom reads
[GetDomains](https://api.enom.com/docs/get-domains) with Tab=IOwn, Display=100 and Start=1.
Start, end and the next position must agree with DomainCount. [NameSilo](namesilo-import.md)
uses its batch route. Each account gets a 90-second background context, with the shared
48-of-60 read limit and daily headroom for checkout. Pages run sequentially without retries.

`ImportInventory` rejects the whole account on a missing page, bad date, repeated name or
inconsistent count. A failed account keeps eligible local services available for exact checks.
Canonical claims are compared within each environment. Existing holdings hide matching names
except pending imports. Verified departures release their old service. The cache holds the check time, counts and hashes of actionable listed names per account
fingerprint. A failed scan clears the count. After commit only a name present in that
check reduces the count. The check time stays the same. The account page never fetches inventory.
Inventory provides no ownership, renewal or billing evidence.

## Exact reads

Enom exact verification reads only GetDomainInfo, GetDomainExp, GetRenew and GetExtendInfo.
A narrow enum and a transport check enforce that list independently of the general
read vocabulary. One named reader owns a six-request/90-second context, with at
most 25 seconds per exchange and the remaining deadline. It never retries or calls
full readDomain (which also reads privacy and lock). No inventory, order, price,
availability, contact, DNS, email or mutation command is admitted.

Unknown UID/provider ID, contradictory or unproved expiry, renewal on/unknown, hold/redemption/unknown state,
expired names and expiry beyond ten years refuse.

The [Enom expiry comparison](enom-driver.md) checks GetDomainExp and GetExtendInfo
against the precise GetDomainInfo timestamp. A matching date can corroborate that
timestamp. Conflicting fields refuse the import.

## Fresh staff review

`AdoptionReader::preview` requires current view and dedicated adopt-preview permission. It captures revision/intent
digests before unlocked reads, rechecks current native/account/site/catalogue state, and returns normalized evidence in an encrypted, actor-bound review ticket, valid for 120 seconds. No preview row is saved. Effective/requested DNR intent is covered by the reviewed digest.
Ready/refused projections expose no account/provider identifiers, raw replies, credentials or request authority.
For test accounts, `AdoptionSite` requires test payments and no live registrar account.
Preview binds that result to the ticket. The writer checks again, and `HoldingIdentitySource`
requires the recorded environment to match the current account and still be allowed before
it authorizes a renewal. Registrar sync continues through normal account processing.

The native service must have null expiry, exact annual registration route, quantity one/USD and matching order owner.
Pending IDs/dates must agree; competing registrar services, unresolved debt or operations without bound
definitely-unsent proof refuse. Another service with the name competes only when Domains sells it or a holding names
it; hosting coexists, with or without a server, and so does another registrar's extension, which staff end first
([imports](../adoption.md)). Retained cancelled peers still require explicit qualification.
Current published renewal retail is grossed through the same native helper. Review warns when cost is unknown
or the renewal price is below cost. Only a below-cost warning stays on the domain. Neither sets a price floor.
Billing and preview share the validated issue/due calendar (21/7 defaults). The cutoff notice applies only to
the original unexpired term. A native end-of-period cancellation forces effective DNR. The preview never
creates or deletes one.

Review import requires an ownership reason. An optional original order day for a new
service enters the reviewed intent and ticket. The order and service alone get that day
at site midnight, stored in the app time zone. Blank uses the current time. Existing
services reject the field. Without a service, `AdoptionDraft` uses unsaved
native models with null IDs. The same checks bind the owner, product, annual plan, quantity,
USD price, tax, current funding, role, calendar and revisions. Both native create grants are
required when confirming a draft and checked again under lock.

On confirmation the second unlocked exact read must match the review except for read times.
After locking the users and invoice history, the writer inserts any new order, pending
service and domain property directly, avoiding provisioning and mail. It rechecks the real
native rows, cancellations, account, holding and locked local facts before activation.
The new service has no billing agreement or native expiry. Reuse leaves any saved payment
method and existing stop intact. The reservation, attachment
and activation share the transaction. A failure rolls all inserts back. New services keep
both the draft digest and the final digest with assigned IDs for local replay.

Pending imports compare fresh expiry against encrypted `source_expiry`, falling back to a retained
provider date. Missing/invalid pending source dates require separate qualification; the preview never substitutes a
registrar date for an unknown source date. New matched services without a pending source still require all fresh
provider expiry reads to agree.

Pending holdings are matched by canonical name even when their reservation is null. Preview keeps their ID and takes no reservation; Confirm takes it (`AdoptionCommit`). Competing names or reservations still refuse.

The committed domain's encrypted, immutable holding snapshot retains the native identity, binding, original expiry, generation and revision, prior-operation stamp, actor, reason, reviewed digest, and the effective do-not-renew flag and exact cancellation ID. Replay matches that digest and the current locked identity without another provider read. An import cannot replace existing holding proof or checkout authority. Missing or unreadable renewal intent stops renewal; the original native cancellation cannot be edited or deleted.

History reads native invoice items referencing the service and the exact invoice items of its renewal operations, scoped to the holding's owner. The import neither creates nor edits invoices, payments, credits or operations. A departed owner's history and late receipts stay with that owner.
