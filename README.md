# Domains for Paymenter

An in-development [Paymenter](https://paymenter.org) extension for selling and managing domain names through supported registrars.

**Provider writes ship held.** The native runtime ZIP, installation, retained-data lifecycle and synthetic offline scenarios target the pinned Paymenter release (see [`paymenter.version`](paymenter.version)). Provider paths have been exercised against the Enom TEST and NameSilo OTE test environments. This is development evidence, not a released or live-provider compatibility claim.

The repository follows the layout of [Paymenter Enom](https://github.com/autonomiceng/paymenter-enom). It uses Paymenter's native server extension, services, invoices and administration interfaces.

## Operator enablement

Fresh installation creates no registrar account or sale offer. Verified credentials alone leave account processing off. The runtime includes the Enom and NameSilo senders; registration, transfer, renewal and management are separate write features. On Live accounts each defaults off and needs its deployment configuration, a separate staff acceptance for that account and a reviewed [Live activation](docs/design/live-activation.md). TEST defaults differ by registrar: [NameSilo](Domains/Registrars/Accounts/NameSiloFeatureSettings.php) registration, transfer and management start on, and registration has no staff switch; for Enom see [its account switches](Domains/Registrars/Enom/Accounts). Processing, sale and funding gates apply everywhere.

Enablement requires trusted deployment composition for the exact account binding and explicit staff review in **Domains → Registrars**. **Domains → What you sell** lists the TLDs the account offers. Staff tick TLDs and terms, and each save is recorded in the staff audit. Terms and prices are read only for the TLDs staff turn on. Processing requires a fresh confirmed review, accepted runtime composition and shared cache/session/queue workers. Neither catalogue review nor credential verification alone enables processing, publishes prices, selects a seller or enables sales. Registration also needs eligible current prices, explicit TLD/seller availability and the registration feature/acceptance in that reviewed composition.

Transfers retain their separate write feature, accepted ending/precheck evidence, funded native invoice and owner-supplied transfer code before its deadline. Renewals retain their separate feature and accepted ordinary renewal policy (grace is an additional explicit opt-in); scheduled billing (`domains_billing_enabled`) and manual renewal requests (`domains_manual_renewals_enabled`) default off. Redemption restores are always refused; this build has no restore path. These gates preserve existing obligations and uncertain history; pausing or disabling sales grants no retry, refund or registrar fallback.

Build with `python3 scripts/build.py --output-dir /fresh/output`, then verify the ZIP with `python3 scripts/build.py --verify /fresh/output/paymenter-domains-0.1.0.zip` before native upload. Use a trusted artifact source: checksums establish integrity, not publisher identity. Refresh PHP workers after replacing runtime files. Uninstall retains domain and billing evidence; retained registrar accounts cannot be deleted.

The development checkout adds `domains:test-*` commands through `tests/Support/demo-console.php`; the
released ZIP does not include them. On a local TEST site, `domains:test-facts SERVER --ending=com` adds
an `offer` object for that account and TLD to the saved facts. It includes the TLD id, revision, default or fixed pricing,
registration product presence and annual USD plan price. A missing product or price has null
retail. This read makes no provider requests and does not refresh or publish prices.

## Layout

```text
Domains/    Native runtime and distributable license
docs/       Public development conventions and verification guidance
scripts/    Pinned PHP bootstrap and offline test runner
tests/      Synthetic provider, transport and native package acceptance
.github/    CI, contribution templates, and dependency update configuration
```

Read [CONTRIBUTING.md](CONTRIBUTING.md), [extension conventions](docs/paymenter-extension-conventions.md), and [verification guidance](docs/testing.md). See the [API contract](docs/design/api-contract.md), [runtime boundaries](docs/runtime.md), and [NameSilo facts and differences from Enom](docs/design/namesilo-provider-facts.md). Offline native SQLite acceptance does not establish shared-database locking, real provider acceptance or a production deployment.

## Installation

Install the current Domains ZIP on a Paymenter site with no retained Domains data. Reinstalling
the same package verifies its schema and preserves holdings, settings and billing records.
If activation refuses retained data or an incompatible catalogue contract, preserve the
database and verify the installation. Staff can import individual domains through **Import**.

## License

[MIT](LICENSE), copyright 2026 Autonomic Engineering. NameSilo and Paymenter are trademarks of their respective owners; this is an independent project.

Staff account balances and renewal forecasts: [Registrar balances](docs/design/registrar-balances.md).

Staff see Import domain only when `domains.adoption.enabled` is on and their role has the
import permission. Before turning it on: run an end-to-end check on the site, confirm the
live registrar account and its standard renewal pricing, and check simultaneous staff
and customer edits against the site's database. Then let in-progress customer, order and
service edits finish, and restart web and queue workers.
