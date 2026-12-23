# Domains extension work

One MIT Paymenter server extension that sells and manages domains through Enom and NameSilo.

## Where code lives

- `Domains/` is the runtime. [Layout](docs/design/layout.md) names the feature folder that owns each kind of
  code. Put every class in the folder that owns its job, never in a shared `Services/` folder.
- Provider protocols live in `Domains/Registrars/<Provider>/`; the wire clients in `Registrars/<Provider>/Api/`
  name only their own namespace and the shared types listed in `tests/test_registrar_api_imports.py`.
  Other code reaches providers through `Registrars/Dispatch/` and shares types in `Registrars/Contract/`.
- AE Stripe is resolved and called only through `Domains/Money/StripeGateway.php` (checked by `tests/test_stripe_boundary.py`).
- A directory holds at most 40 PHP files of its own (`tests/test_directory_sizes.py`, no exceptions). Split a full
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
| ending, `tld` (`EndingChoices`, `SuggestedEndings`) | TLD |
| seller, sales policy (`SalesPolicy`, `domains_sales_policies`) | Registrar for new orders |
| server, account (`Server`, `domains_accounts`) | Registrar account |
| operation, attempt, intent (`Operation`, `domains_operations`) | Request |
| adoption (`Holding/Adoption`, `domains.adoption.enabled`) | Import |
| processing (`processing_enabled`) | Orders (on, off) |
| catalogue, offer (`Catalogue/`, `domains_tlds`) | TLDs & pricing, For sale |
| holding (`Domain`, `domains_domains`) | domain |
| reconcile, readback | Check at the registrar |
| `provider_expires_at`, billing anchor | Expires |
| `account_fingerprint` | Live account ID |
| TEST, OTE, sandbox environment | Test |

## Tests

- Setup and limits: [verification](docs/testing.md). Build the suite image once with
  `python3 scripts/bootstrap.py --download`.
- One file: `scripts/test.py --only tests/<file>`. Native tests also need `PAYMENTER_TEST_APP` set to a pristine
  copy of the pinned Paymenter release (see `paymenter.version`) with vendor, and `DOMAINS_TEST_AE` set to a paymenter-stripe checkout that has
  `AE_COMMIT` from `scripts/native.py`.
- Test behavior: data and who sees it, status, actions, links, money, refusal reasons, escaping, legal and consent words, accessible
  names. Do not pin other copy; words are reviewed, and a reword must not break a test.
- Before a commit, run the tests the change affects: `python3 scripts/affected.py --files <changed paths> --suite <suite>`
  for each suite in `tests/suites.json` plus `native`; pass the listed paths to `--only`. For committed changes use
  `--base origin/main` instead of `--files`. Add a test the map cannot find through imports or file names under
  `explicit` in `tests/affected.json`.
- Native and UI tests need `PAYMENTER_TEST_APP`. Run MariaDB tests in their own `scripts/test.py` call.
- Register a new non-native test in its `tests/suites.json` category.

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
