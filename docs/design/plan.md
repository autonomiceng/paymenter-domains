# Domains design decisions

Decision date: 2026-10-17. One MIT Domains extension with permanent Enom and NameSilo drivers.
These decisions replace the earlier cost-floor and unified-retail proposals.

## Architecture and decisions

- `Domains/Domains.php`, namespace `Paymenter\Extensions\Servers\Domains`, initial release 0.1.0.
  One runtime ZIP contains `Domains/` and MIT license; no separate provider extension entries.
- `Contracts/` and `Data/` define the internal seam; `Registrars/Enom/` and `Registrars/NameSilo/`
  own protocols. Services own checkout, funding, operations, billing and presentation. Native
  Paymenter core, authentication, tables and themes remain upstream.
- Native servers bind immutable `(registrar, server ID, account identity, environment)` tuples.
  Credentials stay encrypted; rotation preserves identity. Require positive ownership evidence;
  a label or key hash is insufficient. Processing defaults off with explicit live-site binding.
- One `domains_domains` ledger with globally unique nullable canonical `reservation_name`, plus
  `domains_operations`. Freeze account/generation/attempt/funding evidence. Missing execution and
  sent-null differ. Unknown never authorizes replay, auto-refund or another registrar fallback.
- `domains_tlds` and `domains_prices` belong to registrar accounts: one price table per account,
  per TLD, `catalogue_intent.pricing_rule` stores any override. An absent or null rule uses
  the business-wide default. This yields one exact price per account/TLD/action/term/currency;
  see the [data model](data-model.md). Build no unified retail mode.
- Keep Enom 0.5 margin behavior: a registration or transfer term priced below cost is held from
  sale with a staff alert; a below-cost renewal is still billed and only alerts staff. No floors at
  obligation creation or dispatch, no held shortfalls and no subsidy workflows.
  Keep per-term registration costs and annual renewal/transfer semantics unless a driver needs
  verified additional terms. Unknown cost is not zero. Margin policy does not remove premium,
  eligibility, funding, prior-outcome, complimentary-cap or ownership safeguards.
- A default seller per TLD, independent register/transfer flags and policy revision. Seller switches
  and checkout lock the same policy row; switches affect future bindings only. Existing unpaid,
  paid, uncertain and owned holdings retain their registrar. One global reservation spans accounts.
- Permanent hidden native products per account/TLD/acquisition action; never repoint servers.
  Annual service plans show holder renewal pricing with null native expiry. Confirmed registrar
  expiry/generation drives billing; issued invoices stay immutable. Guard manual native reprice/save.
- Neutral results preserve acceptance/discrepancy/pending/proven rejection/unsent/unknown,
  field-level unknown, exact money and expiry precision/provenance. Ack is not completion.
  Reconciliation is read-only and bounded. No generic spending command escape hatch.
- Provider writes require immutable engine admission and a sealed claim. Retain Enom paid privacy/DNS/DS/glue;
  unsupported NameSilo capabilities remain disabled, with provider differences visible to the engine.
- ID-preserving one-time staging conversion retains native/extension IDs, invoices/credits,
  encrypted inputs, reservations, attempts, refunds and customized notifications. Test the exact
  accepted source schema, dry-run references and empty target. Stop all writers; no dual-write
  bridge or aliases. Stage DDL before cutover marker. Keep legacy history read-only. After new
  financial/provider actions, repair forward rather than restoring an obsolete database.

## Not built

**Move to save.** When a
held domain renews for less at another configured account at a different registrar, offer a
one-click move between our own configured accounts via a registry transfer that adds one year.
Offer from ~90 to 14 days before expiry, only past the transfer lock and where the cheaper
account sells the TLD; copy registrar-hosted DNS first. Same-registrar account moves are not
registry transfers, add no year and remain out of scope unless separately verified.
Customer wording never names a registrar.

## Acceptance and unresolved decisions

- Every boundary runs all available offline suites; receipts disclose omitted/not-implemented suites.
  Native fixture checks do not prove production database concurrency.
- Retain both-holder renewals, repeated switches during checkout/payment/seal/uncertainty, same-name
  account/action/owner races, cancelled-service reservations, complimentary caps and native reprice tests.
- Verify conversion IDs/funding/secrets, package/reinstall/permissions, account-fair schedules and
  absence of old writers. MariaDB paired-connection races and installed UI/theme/ZIP acceptance
  need separately authorized disposable environments.
- Provider acceptance remains open: stable binding, routing/rates, term/premium pricing, contacts,
  auto-renew-off, restore refusal, order/time/charge correlation and transfer terminal evidence.
  NameSilo new sales require an accepted holding-registrar renewal path as well as registration.
- Confirm initial TLD/terms per account before staging.
  Test conversion feasibility against the final accepted schema before any staging cutover.
