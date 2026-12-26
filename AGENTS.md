# Domains extension work

One MIT Paymenter server extension that sells and manages domains through Enom and NameSilo.

## Where code lives

- `Domains/` is the runtime. [Layout](docs/design/layout.md) names the feature folder that owns each kind of
  code. Put every class in the folder that owns its job, never in a shared `Services/` folder.
- Provider protocols live in `Domains/Registrars/<Provider>/`; the wire clients in `Registrars/<Provider>/Api/`
  name only their own namespace and the shared types listed in `tests/test_registrar_api_imports.py`.
  Other code reaches providers through `Registrars/Dispatch/` and shares types in `Registrars/Contract/`.
- AE Stripe is resolved and called only through `Domains/Money/StripeGateway.php` (checked by `tests/test_stripe_boundary.py`).
- A directory under `Domains/` holds at most 40 PHP files of its own (`tests/test_directory_sizes.py`, no exceptions). Split a full
  folder by job and add the new folder to the layout guide.
- `tests/registrar-reverse-imports.json` lists today's direct provider references. It may only shrink: call
  `Registrars/Dispatch/` instead of adding an entry.
- Literal exception-message matches and silent Throwable catch-alls may only decrease (tests/test_failure_patterns.py).
- Offline tests are in `tests/`, development tools in `scripts/`, design notes in `docs/design/`.
- Tables, their owners, time encodings, encrypted fields, settings stores and lock order:
  [data model](docs/design/data-model.md).

## Code words and UI words

Code keeps its own names; pages use the words in [wording](docs/wording.md). When a change reaches a page,
translate:

| Code says | Pages say |
| --- | --- |
| ending, `tld` (`SuggestedEndings`) | TLD |
| seller, sales policy (`SalesPolicy`, `domains_sales_policies`) | Registrar for new orders |
| server, account (`Server`, `domains_accounts`) | Registrar account |
| operation, attempt, intent (`Operation`, `domains_operations`) | Request |
| adoption (`Holding/Adoption`, `domains.adoption.enabled`) | Import |
| processing (`processing_enabled`) | Registrar requests (on, off) |
| catalogue, offer (`Catalogue/`, `domains_tlds`) | TLDs & pricing, For sale |
| holding (`Domain`, `domains_domains`) | domain |
| reconcile, readback | Check at the registrar |
| `provider_expires_at`, billing anchor | Expires |
| `account_fingerprint` | Live account ID |
| TEST, OTE, sandbox environment | Test |

## Tests

- Read [testing](docs/testing.md) before you run, add or delete a test.
- Before a commit, run `python3 scripts/affected.py --files <changed paths>` and pass the paths it prints to `scripts/test.py --only`;
  `--suite` picks a category from `tests/suites.json` (native when left out).
- Test behavior: data and who sees it, status, actions, links, money, refusal reasons, escaping, legal and consent words,
  accessible names. Do not pin other copy; words are reviewed, and a reword must not break a test.

## Docs

Read a page when your change touches its subject. Each fact has one home; link to it.

| Page | Read it when you |
| --- | --- |
| [README](README.md) | install the extension or turn on registrar writes |
| [CONTRIBUTING](CONTRIBUTING.md) | open a pull request |
| [SECURITY](SECURITY.md) | report a vulnerability |
| [Domains/README](Domains/README.md) | look for the runtime entry points |
| [Layout](docs/design/layout.md) | add, move or name a class, or change what a host panel or theme calls |
| [Data model](docs/design/data-model.md) | change a table, an encrypted field, a setting store, a time column or a lock |
| [Extension conventions](docs/paymenter-extension-conventions.md) | touch anything Paymenter owns |
| [Native lifecycle](docs/design/native-lifecycle.md) | change how native services, invoices, cancellations or editors relate to domains |
| [Testing](docs/testing.md) | run, choose, add or delete tests |
| [Wording](docs/wording.md) | write words a customer or staff member reads |
| [Runtime](docs/runtime.md) | change scheduling, workers, queues or what a theme reads |
| [Release runbook](docs/release-runbook.md) | release, upgrade, roll back or change a deployment setting |
| [Retention](docs/retention.md) | change what is kept or deleted, or customer deletion |
| [NameSilo facts](docs/design/namesilo-provider-facts.md) | change any registrar behavior: confirmed facts, Enom and NameSilo differences, unchecked items |
| [NameSilo API contract](docs/design/api-contract.md) | change a NameSilo command, field or reply code |
| [Enom driver](docs/design/enom-driver.md) | change an Enom read, price or order check |
| [Offer feeds](docs/design/offer-feeds.md) | change price syncs, terms, registry fields or closed TLDs |
| [Catalogue quarantine](docs/design/catalogue.md) | change how an unusable price row is handled |
| [Live approval](docs/design/live-activation.md) | change Registrar requests or Live site settings |
| [Local account enrollment](docs/design/local-account-binding.md) | change how a NameSilo key is connected |
| [NameSilo admitted transport](docs/design/namesilo-admitted-transport.md) | change how NameSilo requests are sent and counted |
| [NameSilo TEST runtime](docs/namesilo-test-runtime.md) | set up or change NameSilo TEST |
| [NameSilo profiles](docs/design/namesilo-profile-operations.md) | change NameSilo contact profiles |
| [Transfers](docs/design/transfers.md) | change transfer checks, codes, sends or completion |
| [Management](docs/design/management.md) | change a domain change: nameservers, contacts, lock, DNS, DS or glue |
| [Management sequences](docs/design/management-sequence.md) | change one-record-at-a-time DNS or DS changes |
| [NameSilo DNS](docs/design/namesilo-dns-primitives.md) and [DS](docs/design/namesilo-ds-primitives.md) | change NameSilo record reads or writes |
| [Observation](docs/design/observation.md) | change scheduled registrar reads or record inventory |
| [Receipt returns](docs/receipt-returns.md) | change refunds, account credit or AE Stripe returns |
| [Complimentary accounts](docs/complimentary-accounts.md) | change free domains for a customer |
| [Reminders](docs/design/reminders.md) | change customer notices or staff alerts |
| [Staff settings](docs/design/staff-settings.md) | change New sales, late renewal, TLD prices or the card fee |
| [Registrar balances](docs/design/registrar-balances.md) | change balance reads or the renewal forecast |
| [Imports](docs/adoption.md), [preview](docs/design/adoption-preview.md), [NameSilo import](docs/design/namesilo-import.md) | change domain import |
| [NameSilo adapter](Domains/Registrars/NameSilo/README.md) | change NameSilo reads, prices or order history |
| [Phone library](Domains/Management/Contacts/Phone/README.md) | update the bundled phone number library |
| [scripts](scripts/README.md), [tests](tests/README.md) | change a development tool or the test layout |

## Provider and upgrade rules

Before changing provider behavior, read [API contract](docs/design/api-contract.md) and
[NameSilo facts and differences from Enom](docs/design/namesilo-provider-facts.md); preserve unknown outcomes and acceptance gates. Before implementation, read
[extension conventions](docs/paymenter-extension-conventions.md). Runtime, billing and UI integration require a
scoped implementation task.

Keep Paymenter core, authentication, bundled gateways and server integrations, themes and native schema upstream.
Use native services and invoices. Registrar spending requires verified funding, current ownership and a resolved
prior outcome. Preserve invoice history, complimentary renewal cycles and uncertain operations. Coexistence with
another registrar must assign exactly one renewal authority per domain.

Paymenter must stay upgradable without extension releases. Follow
[Keeping Paymenter upgradable](docs/paymenter-extension-conventions.md#keeping-paymenter-upgradable): no container
rebinding, native route remaps, global hooks or version gates.

## Data and authority

Provider credentials, customer and contact data, transfer codes and raw account responses belong in local private
storage. Use synthetic public fixtures. Ignored `.local/` research files may exist in a maintainer checkout; keep
them out of commits and packages. Offline work is the default. Authenticated provider calls, account funding,
staging or production access, deployments, migrations and releases need explicit task authority.

Use the configured Git identity and signing settings. Preserve upstream copyright and contributor attribution when
adapting MIT code. Public release claims must match actual evidence.
