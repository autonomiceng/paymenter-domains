# Paymenter extension conventions

These are implementation constraints. They apply to the pinned Paymenter release in [`paymenter.version`](../paymenter.version).

## Native integration

Use a native server extension under `Domains/`. The class is `Paymenter\Extensions\Servers\Domains\Domains`, extending Paymenter's `App\Classes\Extension\Server`.

Expose configuration under Paymenter's native Servers interface and extension-owned administration resources. Keep Paymenter application, authentication, gateways, themes, and native table definitions unchanged. Each managed domain uses one native Service and the normal native invoice/payment lifecycle. A second subscription or direct registrar payment flow would duplicate billing authority.

## Keeping Paymenter upgradable

Paymenter must take new upstream releases without an extension release. Ship an extension release only when an upgrade actually breaks something.

- **Public surfaces only.** Use the extension base classes and their hooks, service providers, our own routes and tables, Eloquent model events and observers, Filament registration, Paymenter events, jobs, config, and the documented theme mechanism.
- **Never intercept Paymenter globally.** Do not rebind or subclass Paymenter services in the container, remap native routes, add global Livewire, middleware or request hooks (including `TrimStrings::skipWhen` or `TrimStrings::except`), replace database resolvers or query builders, monkeypatch, or edit core or vendor files.
- **Cart refresh is narrowly scoped.** `CartCheckoutRefresh` listens only to the exact native Cart component's
  mount, hydrate, render, customer cart edits, checkout call and dehydrate lifecycle. Opening the cart reads only the
  database: staff's off-sale choices and the saved prices, in the same number of queries for any cart. A registrar is asked
  when a name joins the cart and again at checkout, where the names without a current check go together (one list call, or
  up to six checks at once). The accounts of a cart are asked side by side within one deadline and each name keeps its own
  outcome, so a slow, stopped or refusing account or a product that can't be sold costs only its own names. The notice
  lists every name that isn't confirmed, and the next click asks only about those. The order still needs a confirmed
  answer for every name. Registration checks finish before the native transaction;
  the signed page memo binds acceptance to the displayed lines and retail. No other component, native class,
  route, request or database resolver is changed. Native Cart and Livewire lifecycle dependencies are pinned in
  the checkout upgrade tripwire. Saved retail preserves notices across tabs. A missing or stale displayed quote needs a new click because only
  the customer can accept a changed price. The same checkout call accepts one whole order contact from the theme through
  request-local input. Shared registrar/TLD validation runs before the native order and again inside invoice binding;
  invalid contacts roll back the native order, invoice and service together. Recovery uses the same contact fields,
  paid-identity/unsent locks and audited replacement, then wakes the registration queue.
- **Never gate on the Paymenter version.** No supported-version list at runtime, and no refusal, pause or banner just because the version changed. Disable behavior only on evidence that it is broken.
- **Guard invariants at the write.** A scoped observer refuses only the specific invalid change, logs it, and tells staff. Native renewals and saves continue for everything else.
- **Check required hooks, not versions.** If a feature depends on a Paymenter class, event or listener, verify it at boot. If one is missing, pause only that feature and show staff exactly what is missing.
- **Pin remaining internals in tests.** Where a guarantee still depends on Paymenter internals (template overrides, a core base class, native write paths), extend the sha256 upgrade tripwire. It runs only in tests and CI, names the changed files and the code that depends on them, and is never regenerated automatically. Update a hash only in the same reviewed change that re-checks or fixes the dependent code.
- **Qualify releases in CI.** A new Paymenter release runs the full suites, which include the tripwire (`tests/data/paymenter-upgrade-hashes.json`). A green run needs no extension release.
- **Exceptions are architecture decisions.** A change that cannot follow these rules states why in its pull request and adds a tripwire before merge.

## Known exceptions

There are no known exceptions.

## Ownership and spending

Domain ownership is an explicit registrar assignment. A hosting service's domain property alone does not authorize registration, observation, billing, or renewal.

Represent paid, custom-priced, and explicitly complimentary domains separately. A zero retail price alone does not authorize registrar spending. Verify settled funding, current ownership, server/account binding, and prior-operation outcome before a write. Keep money in integer minor units or another exact representation; distinguish retail prices, quoted provider cost, and confirmed final charge.

An unknown result remains unknown until authoritative evidence resolves it. Provider timeouts and malformed replies are not definite failures. Retrying a renewal can buy another year; queue retries must not repeat uncertain writes.

Use native encrypted settings for credentials, explicit test/live account binding, and one deliberate switch for Live spending. Default processing off. A copied database must never turn Live spending on.

## Packaging and retained data

`scripts/build.py` builds a ZIP with a single `Domains/` wrapper, not `extensions/Servers/Domains/`, and the MIT license.

Use extension-owned tables and identifiers, with a reviewed schema. Preserve registrations, invoices, and operation evidence through upgrades and uninstall. NameSilo must never write Enom-owned tables or take over existing Enom domains implicitly.

## Attribution

New extension material is MIT-licensed to Autonomic Engineering. Code adapted from [autonomiceng/paymenter-enom](https://github.com/autonomiceng/paymenter-enom) at commit `444f31ce0bfd07216e5200544bffe863119d0e7d` has the same copyright holder, so `Domains/LICENSE` covers it. Code adapted from any other source keeps its original notice. Name the source file and revision in the commit that adapts it.
