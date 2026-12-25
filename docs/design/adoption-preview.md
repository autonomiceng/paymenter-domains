# Adoption preview boundary

[Imports](../adoption.md) are off by default. Preview evidence is never a holding, payment, dispatch
permission or renewal anchor. NameSilo imports read through the deployment's admitted read runtime.

The shared preview depends on `Contracts/AdoptionSource`, selected through the registrar's
explicit import factory. `AccountBindings` rechecks the binding, current credentials and
site before construction and after the unlocked read. A general reader or balance-only
composition cannot supply import authority. Enom and NameSilo each have one
(`RegistrarFactories::enomAdoption` and `nameSiloAdoption`).

`Data/Adoption/AdoptionReadback` carries the exact name/account, nullable opaque reference,
expiry with precision/provenance, explicit auto-renew/ordinary/hold/redemption facts
and adapter command-set version. Unknown facts stay unknown. Preview requires positive
ordinary-domain proof and renewal off; it does not infer these from a TLD price or a
missing reference. Local timestamps without a proven zone refuse. Null references do
not collide with other null references; present references still enforce identity checks.
Mapping and confirmation retain the chosen registrar and the existing native lock order,
replay checks and a second unlocked read before local commit. See [NameSilo import](namesilo-import.md) for the NameSilo adapter and its renewal restriction.

Enom adoption v1 reads only GetDomainInfo, GetDomainExp, GetRenew and GetExtendInfo.
A narrow enum and a transport check enforce that list independently of the general
read vocabulary. One named reader owns a six-request/90-second context, with at
most 25 seconds per exchange and the remaining deadline. It never retries or calls
full readDomain (which also reads privacy and lock). No inventory, order, price,
availability, contact, DNS, email or mutation command is admitted.

The shared Identity and Expiry parsers retain the MIT Enom 444f31c provenance.
Later upstream DNS-read fixes do not change these parsers. Unknown UID/provider ID,
contradictory or unproved expiry, renewal on/unknown, hold/redemption/unknown state,
expired names and expiry beyond ten years refuse. Synthetic fixtures establish local
interpretation only; production provider acceptance remains a separate gate.

Expiry reconciliation reuses the renewal parser: a scalar US date from extend info
may confirm the Pacific calendar day of the exact authenticated timestamp. It never
replaces that timestamp with an invented midnight; contradictory aliases refuse.

## Fresh staff review

`AdoptionReader::preview` requires current view and dedicated adopt-preview permission. It captures revision/intent
digests before unlocked reads, rechecks current native/account/site/catalogue state, and returns normalized evidence in an encrypted, actor-bound review ticket, valid for 120 seconds. No preview row is saved. Effective/requested DNR intent is covered by the reviewed digest.
Ready/refused projections expose no account/provider identifiers, raw replies, credentials or request authority.
TEST is rehearsal only; the import action and writer use the same current permission and review admission rule.

The native service must have null expiry, exact annual registration route, quantity one/USD and matching order owner.
Pending IDs/dates must agree; competing registrar services, unresolved debt or operations without the existing bound
definitive-unsent proof refuse. Another service with the name competes only when Domains sells it or a holding names
it; hosting coexists, with or without a server, and so does another registrar's extension, which staff end first
([imports](../adoption.md)). Retained cancelled peers still require explicit qualification.
Current published renewal retail is grossed through the same native helper; retained/below-cost alerts are shown
without a price floor. Billing and preview share the validated issue/due calendar (21/7 defaults). Existing native
end-of-period cancellation forces effective DNR; the preview never creates or deletes one.

The import page reads only on explicit submission with a reason. On Confirm, a second unlocked read must match the reviewed digest. The writer locks native and extension rows, recaptures local facts and rechecks admission before attachment.

Pending imports compare fresh expiry against encrypted `source_expiry`, falling back to a retained
provider date. Missing/invalid pending source dates require separate qualification; the preview never substitutes a
registrar date for an unknown source date. New matched services without a pending source still require all fresh
provider expiry reads to agree. TEST success is labelled rehearsal; live success can be confirmed only by permitted staff with imports enabled.

Converted pending rows are matched by canonical name even when their reservation is null. Preview preserves their ID and never acquires a reservation; competing names or reservations still refuse.

The committed domain's encrypted, immutable holding snapshot retains the native identity, binding, original expiry, generation and revision, prior-operation stamp, actor, reason, reviewed digest, and the effective do-not-renew flag and exact cancellation ID. Replay matches that digest and the current locked identity without another provider read. An import cannot replace existing holding proof or checkout authority. Missing or unreadable renewal intent stops renewal; the original native cancellation cannot be edited or deleted.

History reads native invoice items referencing the service and the exact invoice items of its renewal operations, scoped to the holding's owner. The import neither creates nor edits invoices, payments, credits or operations. A departed owner's history and late receipts stay with that owner.
