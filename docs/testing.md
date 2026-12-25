# Verification

Set `DOMAINS_TEST_FIXTURE_COSTS=1` to record fixture setup CPU and database preparation counts for native PHP commands in the suite receipt.

## Standalone browser checks

Run these examples from the repository root. Prepare the [suite image](#suite-setup) and
[offline native fixture](#offline-native-fixture) first. Export `TMPDIR` as a writable scratch
directory. The renderer needs the host libraries for PHP and GD. The browser checks use local
Node.js, Playwright (tested with 1.60.0) and Chromium. Set `NODE_PATH` if Playwright is installed
in an external `node_modules` directory and `CHROME_BIN` to use a different browser executable.

### Pricing filter

```sh
PRICING_RENDER_DIR=$(mktemp -d "${TMPDIR:?Set TMPDIR}/pricing-render.XXXXXX")
python3 scripts/render-reminders.py "$PRICING_RENDER_DIR" tests/Support/pricing-scale-render.php
node scripts/check-pricing-filter.cjs "$PRICING_RENDER_DIR"
```

This checks 599 source rows, popular order, filtering, counts, empty results, Show all and no-script fallback
at desktop and phone widths, plus the scrollable activation cost table. It blocks network requests and saves
screenshots and a receipt. It does not establish installed-theme or live activation acceptance.

### Row labels

Check that words in customer labels stay intact at widths from 320 to 1920 pixels.

```sh
node scripts/check-row-labels.cjs
```

### Page fixtures

`scripts/render-storefront.py` renders the search and pricing pages with synthetic data. Render the domain page with:

```sh
DOMAIN_RENDER_DIR=$(mktemp -d "${TMPDIR:?Set TMPDIR}/domain-render.XXXXXX")
python3 scripts/render-reminders.py "$DOMAIN_RENDER_DIR" tests/domain-page-render.php
```

Rendering alone does not verify layout. Compare the pages with the approved mock as described in
[rendered data and links](#rendered-data-and-links).

## Rendered data and links

`tests/staff-domains-list-test.php` reads full domain and customer names and each row's record links from the
rendered staff Domains table. `tests/test_domain_page_artifact.py` checks that one heading names the domain in the
invoice-due Blade fixture with populated history. Screenshots beside the approved mock cover visual presentation.
Set `DOMAINS_PANEL_SETUP` to a PHP file that configures `$panel` and returns its
built theme to render with a host skin. The UI suite (`tests/test_staff_refund_browser.py`) uses the image’s Node.js,
Playwright 1.60.0 and matching Chromium headless shell.

## Suite setup

Build the PHP suite image with `python3 scripts/bootstrap.py --download`, then run
`scripts/test.py` offline. Bootstrap without `--download` checks the local image only.
The Dockerfile pins the amd64 Debian trixie base by digest. Each explicit build refreshes
apt metadata and installs the newest PHP 8.4 packages offered by trixie and its security
archive. On a cached host, repeat `--download` to pick up a new patch. Docker can reuse
the browser layer. Setup requires Docker with BuildKit.
In CI, `.github/actions/php-suite-image` points the runner's Docker at Google's Docker Hub mirror
(`mirror.gcr.io`), which falls back to Docker Hub for a digest it lacks. It then loads the built image
from the Actions cache, keyed on the recipe hash plus the ISO week, so CI refreshes PHP patches weekly
and on any recipe change. A miss builds the image and saves it. Pull requests reuse the image main
saved, or one they saved themselves. A slow or unusable cache, or a failed save, only costs a build.
Execution requires Linux cgroup v2, rootless runc, user namespaces, GNU tar and a delegated
memory scope. Direct invocation can request a 2 GiB, zero-swap systemd user scope.

Each invocation inspects the image ID and reuses a host-local read-only extraction for that ID.
On a cache miss, the runner extracts the image to a temporary directory and publishes it by
renaming the completed directory. The cache lives in `domains-php-suite` under `$XDG_CACHE_HOME`
or `~/.cache`. Each invocation starts one OCI container under the admitted controller with its
own mount targets and a read-only root filesystem. Tests share read-only PHP and vendor files.
Each native case receives its own application and database. The runner reaps each process
tree and records file limits, peak memory and exit status. Each suite image receipt records
the image ID, checkout tree, PHP version and installed Debian PHP package versions. Reuse
evidence only for the same image ID. The separate MariaDB boundary keeps its existing service and driver.

## Suites and receipts

See [scheduling and fail-fast receipts](test-scheduling.md) for concurrency, memory reservations, ordering and measurements.

`tests/suites.json` lists the provider, contracts, UI, runner, package and MariaDB categories.
Every other `*-test.php` and `test_*.py` file under `tests/` is native and runs in sorted order.
Listed paths must exist and appear once. Files named `test_*_mariadb.py`, `test_runner*.py` or
`test_package*.py` must be listed in that category; `*-test.cjs` files are refused until a
JavaScript runner exists. Lint covers every runtime/test PHP file.
Unknown, missing or explicitly unimplemented suites fail. Default runs execute all implemented
categories, omitting native and UI without a dependency. Empty categories are unimplemented.
`--suite` selects categories and receipts disclose omissions. Synthetic tests do not prove provider acceptance.
Native `test_client_scripts.py` needs Node.js on PATH, renders the shared client script and every
including view with real Blade, then checks each inline script with `node --check`.

For change checks, `scripts/test.py --suite lint --lint-base origin/main` lints PHP changed against
that commit, including staged, unstaged and untracked files under `Domains/` and `tests/`.
Deleted files are omitted. The PHP 8.3 compatibility check still runs over all shipped PHP.
Lint uses the parallel worker pool (`--jobs` controls its size). Receipts record `lint_base`;
omit the option for complete lint at merge and release.

Clean environment/PHP settings disable URL streams, cURL execution, sockets, process launch and mail.
Exception arguments are hidden except in explicit redaction cases; synthetic namespaced cURL inspects
configuration without sockets. These are runtime guards, not an OS sandbox. Native PDO loads only SQLite.
Failure, timeout (60 seconds), or changed runtime bytes stops the run; timeout kills the command process
group and nested children before fixture cleanup. The runner writes a private `domains-tests-*/receipt.json`
under the temporary directory. It records
exits, partial outputs, hashes and omitted/unimplemented categories, including setup failures. Final dependency
guard failures preserve results. Laravel suites must mark completion: framework error rendering can return zero.

## Offline native fixture

The same prepared image includes the native modules. Supply a pristine extracted release archive with vendor
and the original uncompressed tar at `.paymenter-source.tar`. Follow the download and Composer install steps in
[the native workflow](../.github/workflows/native.yml). For native tests, also supply a
[paymenter-stripe](https://github.com/autonomiceng/paymenter-stripe) Git checkout containing
`AE_COMMIT` from [scripts/native.py](../scripts/native.py). The runner exports that commit to
`.cache/ae-pair`. Replace the example paths below with absolute paths.

```sh
export PAYMENTER_TEST_APP=/canonical/path/to/paymenter
export DOMAINS_TEST_AE=/canonical/path/to/paymenter-stripe
```

The dependency guard checks the pinned Paymenter release in `paymenter.version`: its commit, the SHA-256 of its
uncompressed official source tar and the SHA-256 of its `composer.lock`. `scripts/paymenter_pin.py` documents the keys
and fails, in the runner suite, on any other tracked file that repeats one of them.
It verifies every upstream archive file and installed package name/version/dist reference, rejecting .env/cached config/symlinks.
No source substitutions are permitted.
Vendor fingerprints prove runtime source immutability, not independent archive authentication of every dependency. Source dependencies are never written.

The runner copies source/vendor to a private disposable fixture, uses synthetic environment values,
migrates an in-memory database, blocks stray HTTP and removes the copy afterward. Coverage includes upstream
schema/model/transaction/HTTP guards, manually invoked Domains foundation migrations, standalone retained-schema
verification, global reservation/rollback and synthetic account/site/credential binding guards. These fixture-only
checks have no Domains entry point, billing, production registrar identity verifier or installed extension; SQLite cannot prove MariaDB locking, concurrent checkout or financial correctness.
Supply the dependency explicitly. `scripts/test.py` uses the provided release archive.

CI runs the native suite too: see [native tests in CI](native-ci.md).

## Packaging and limits

`scripts/build.py` builds the runtime ZIP with its `manifest.json` and verifies an existing ZIP with `--verify`; the
[release runbook](release-runbook.md#qualification-and-installed-candidate) has the commands. `tests/test_package.py`
covers deterministic ZIP and member SHA manifests, license equality, canonical output, no overwrite, and refusal of
private files, unsafe paths and symlinks. The native `tests/test_installed_package*.py` tests build the ZIP and exercise
native upload, install, reinstall and upgrade in a disposable Paymenter copy on SQLite.

Package support adapts Enom `d2c55e2` scripts/build.py and its package tests. Runner/native fixtures adapt that
revision's scripts/test.py, tests/test_runner.py, tests/paymenter-test-app.php and tests/enom-native-app.php with MIT notices preserved.

Passing offline tests never establish real writes, sandbox acceptance, transfer completion,
SMTP delivery, browser accessibility, installed ZIP compatibility or production pricing.
See the [checks with no recorded result](design/namesilo-provider-facts.md#checks-with-no-recorded-result). Provider/environment acceptance requires separate authority.

Enom protocol tests require DOM in standalone/provider and native runs. The image includes
`php8.4-xml`. The standalone `php-test` wrapper enables DOM and
BCMath, which retail pricing uses, without the native test modules.

Enom named read normalization is exercised by `tests/enom-read-test.php` with synthetic XML and
a synthetic accepted-binding factory. Price absence differs from failed reads; ownership, expiry
precision, unknown flags, registry requirements and contact redaction have no provider dependency.

`namesilo-read-test.php` covers NameSilo for bound deadline reads, explicit annual account
price acceptance, null premium, date-only expiry and bounded unresolved history candidates.
`namesilo-pricing-test.php` exercises the real accepted-binding and quote→rate→snapshot path in
native SQLite; failed quotes retain price revisions/freshness. Fixtures are synthetic only.

`enom-money-test.php` covers Enom for exact source quote/renewal/order-charge evidence
and `enom-pricing-test.php` for its real CatalogueRate → PriceSnapshot persistence, failed-read
retention and below-cost renewal behavior. All transport is synthetic; no provider calls occur.

`offer-feed-test.php` exercises both registrars' offer feeds through the shared feed run with synthetic
transports; native SQLite does not establish provider or MariaDB acceptance.

`native-catalogue-test.php` covers permanent native identities, account-specific products,
exact-term projections, annual holding plans, withdrawals and malformed mapping refusals.
Synthetic SQLite publication is not MariaDB concurrency or installed hook acceptance.

It also refuses incoming/outgoing native upgrade and config-option links, tests withdrawn-plan
sort order, and discovers product IDs before primary-key locking to avoid a broad native products scan.

Fixture orders use `readyCheckout()`: the same cart component and checks, without rendering the page. Tests of the cart
page use `commerceCheckout()`.

`cart-admission-test.php` invokes vanilla Livewire Cart checkout in the disposable fixture:
shared hosting/domain invoices, distinct names on one separated product, positive below-cost coupons,
zero net, stale/seller-switched/direct-link checks, receipt tampering, malformed input and explicit
premium=false. Native tokenizer is enabled from the image’s `php8.4-common` package for Blade/Livewire.
Source map: Enom `444f31c` CartOrdering fields/admit → CartAdmission + CheckoutEligibility;
native mixed-cart/coupon/quantity/source scenarios → cart-admission-test.

Native `invoice-binding-test.php` exercises real mixed/multi-year checkout, synchronous immutable
ledger creation, encrypted checkout/estimated-cost facts, same-product annual holder retail, retained
coupon usage accounting and null expiry. Repeated item events are read-only; a second-line exception or global cross-account
name conflict rolls back all invoice/service/ledger/stock writes. Full-invoice funding excludes
pending/failed payments, nets succeeded reversals, refuses paid-status-only/partial funds, changed
native routes/owners/references and expired transaction contexts. Synthetic SQLite evidence does
not establish MariaDB paired races or provider/installed-engine acceptance.

`contact-setup-test.php` adapts Enom `444f31c` registration-setup and contact recovery
scenarios: native four-role collection, Enom/NameSilo field and phone differences, frozen encrypted
invoice snapshots, paid-only audited correction, owner/account profile isolation and retained schema.
Recorded-null execution, seals, sends, ambiguous evidence and NameSilo 301/302 purchased discrepancies
cannot become unsent recovery/refund. Contacts close without credit; `.us/.ca/.eu`, unknown/nonempty
registry schemas and arbitrary attributes remain disabled. Fixtures make no provider calls.

`operation-claims-test.php` and `operation-recovery-test.php` exercise the real native checkout/funding/claim/seal path with
synthetic preflight and writer objects: before/after-seal failures, stale workers, one-use dispatch,
reversals and changed owner/generation/reservation/processing/payload/cancellation, deadline/capability
refusals and old-seller dispatch. Cost above retail remains allowed; unknown outcomes retain names.
SQLite establishes sequential behavior only; MariaDB
races, installed queues and action-specific completion/reconciliation remain later acceptance gates.

`operation-contacts-test.php` adds actual frozen contact validation before
claim and seal, postcommit paid holds without attempts/grants, audited release, finance evidence
refusing recollection/nonbillable closure, both model guards and immutable contact policy audit.
Finance fixtures now collect real native owner contacts at checkout. All provider work is synthetic;
SQLite does not establish MariaDB interleavings or installed queue/provider acceptance.

The write-bridge, boundary and preflight tests use the real checkout/financial seal plus synthetic
named registration ports. Enom `444f31c` request gates, frozen-holder dispatch, unknown-send and
post-read financial scenarios map to disabled gates, one-use grants, exact costs, three-read budgets,
pre/post-seal evidence and owner/funding/reservation/generation/account/acceptance changes and recorded-null uncertainty.
Fresh evidence requires explicit nonpremium availability, matching term, USD cost/balance and exact
sufficient funds (including 18-digit amounts). No current-seller or retail floor applies at dispatch.
These tests do not cover provider acceptance, MariaDB races or installed queues.

The registration-enom and registration-namesilo tests compose actual RegistrationPreflight, account gates,
financial seal/consume and bounded injected protocol ports. Enom 444f31c default-DNS purchase,
NS follow-up/readback, lost ancillary responses and incomplete/pending purchases map to retained acceptance
or uncertainty. NameSilo covers fresh owner/account/payload profile creation/non-default readback,
300/301/302, auto-renew removal/readback, stale/default/mismatched proof and no replay/refund.
Sibling protected-method attacks must make zero port calls; policy identity and real preflight
are required for protocol composition. All exchanges are synthetic.
Authority changes and a transient completion failure retain original acceptance/correction evidence;
missing/different/closure-only NameSilo profile composition refuses before claim with zero requests.

Reconciliation tests use real provider read adapters with injected offline transports and native funding locks.
Enom frozen `444f31c` reconciliation-registration maps to exact captured order/domain/term/status/charge,
dedicated expiry, purchase-expiry discrepancies, unique completion and idempotent repeated reconciliation.
Provider-disposition maps to cancelled services, reversed payments, changed generation/evidence,
expired/late/missing/null executions, unresolved alerts and definitely-unsent-only terminal encoding.
Automatic-refresh maps to five-poll bounds and observation without billing-anchor changes until proof.
NameSilo covers no-ID native completion, exact vocabulary,
completeness/pagination, zero/multiple/credited/unknown-status rows, lag, retention, timezone/DST and budget
exhaustion. All provider facts are synthetic; these suites establish no live history/identity acceptance,
MariaDB interleavings, installed UI/queue, renewal/refund/transfer execution or notification delivery.

Registration reconciliation cases run in four native suites sharing `Support/reconciliation-fixture.php`: `reconciliation-test`, `reconciliation-dns-test`, `reconciliation-clock-test` and `reconciliation-history-test`. Separate databases bound the growing checkout fixture state and keep each process below its unchanged 120-second deadline.

`reconciliation-recovery-test` exercises the registration double-persistence residual with both same-result persistence attempts failing: provider-only unique recovery, zero/multiple candidates unresolved, and exactly one original send.

`renewal-admission-test` composes native checkout, registration completion and real Enom reads over
an injected transport. Frozen Enom `444f31c` renewal-admission scenarios cover ordinary/exact expiry
boundary/grace/restore, exact multi-year costs, below-cost alerts without a floor, premium/unknown
cost, exact/unknown balance, current owner/ID, auto-renew off, disabled seller flags, account rotation,
paused spending, stale generation/revision/expiry and changed authority during reads. Tests assert
bounded reads outside locks and no invoice/operation/native-expiry mutation. NameSilo's no-ID completed
holder still refuses its unknown restoration-safe path; no synthetic Active/date inference enables it.
SQLite fixtures do not establish MariaDB races, installed runtime composition or live account acceptance.

`renewal-namesilo-test` extends native no-ID reconciliation with ordinary admission,
replacing the blanket NameSilo refusal described above. It covers matching actual charges,
changed-charge refusal and prevention of admission-proof backfill, as well as
two-day UTC margin/offset/midnight boundaries, exact Active vocabulary, missing quotes, budget,
nonpremium local proof/immutability, auto-renew/balance and post-read authority checks. Reads are
synthetic, bounded and outside transactions; admission changes no invoice, operation or native expiry.
Enom ordinary/grace/restore regressions remain in `renewal-admission-test`.

The renewal-billing and native-renewal-guard tests adapt Enom444f31c (DomainBilling revision b561b9f):
confirmed 21/7 calendar, native null-reference invoices, fixed multi-year obligations, repeated billing,
manual/scheduled gates, old-seller retail, below-cost/unknown-margin alerts, native paid/cron expiry,
immutable issued debt and actual Filament recalc/persistence methods under an explicit transaction. Tax, plan-null/coupon, configs,
annual mapping, zero-price and stale-price/lifecycle scenarios run offline against the pinned Paymenter release.
These suites do not prove provider renewal, refunds, reminders or installed MariaDB races.

Renewal tests cover split offline execution, safety, cycles, completion and NameSilo execution suites.
They cover real native payment/credit routing, late/preference/stale obligations, retained unpaid
replacement keys, audited complimentary fixed terms/caps, final provider rechecks, one-attempt
writes and unique charge/expiry completion across repeated anchors. Provider ports are injected
synthetic exchanges; no registrar network or installed scheduler acceptance is claimed.

The refunds, refund-evidence and refund-renewals native suites cover fresh staff rights,
account-credit once/retry, atomic credit/marker rollback, reentrant refusal, exact/full signed
funding, mixed invoices, contact holds, null/presence refusals, real typed prewire outcomes,
unsuitable fixed renewal terms and late retired payments. Source: Enom444f31c/d1392a8 Refunds.
These are offline SQLite checks; paired MariaDB concurrency and installed native hooks are not covered.

`transfer-inputs-test.php` covers native transfer checkout, owner POST-only encrypted code,
fixed payment cutoff/recovery, contact isolation and transfer-specific timeout credit/retry.
transfer-rdap-test ports frozen444f31c/d2c55e2 bootstrap/domain404, narrow TLS-close,
lock-day/calendar/status/unsafe-endpoint scenarios. All exchanges are synthetic; no transfer
write, HTTP route/UI, scheduler, provider/MariaDB or installed-runtime acceptance is claimed.

The transfer-status, transfer-dispatch and transfer-completion suites cover both
bounded one-use transfer protocols, repeated provider/RDAP admission, explicit premium
proof, fixed input/funding gates, status contradictions, unique original charge plus
full added-year/ownership proof, native funding races, transfer renewal anchors and
unsent-only credit. Exchanges are injected; no provider or installed acceptance is claimed.

Synthetic `management-test.php`, `management-records-test.php` and
`management-privacy-test.php` cover engine authorization/one-use dispatch/readback, Enom DNS/SRV/DS/glue,
and native paid privacy plus definitely-unsent refunds. Frozen Enom444f31c is provenance.
All exchanges are injected; no provider or installed-extension acceptance is claimed.

`management-refusal-test` covers documented/system/contradictory provider refusals and the binding no-sent-credit boundary.

Native offline suites have a 120-second per-process deadline on shared, nice/ionice-limited hosts.
Installed-package lifecycle commands have a 300-second outer deadline because they run multiple
individually bounded PHP phases. Their 45- or 120-second phase deadlines remain in force. The
60-second summary above applies to other categories. Provider request deadlines remain independent.

NameSilo management: `management-namesilo-test`, `management-namesilo-contacts-test` and
`management-namesilo-boundary-test` cover free capabilities, bounded routes/readback, separate
one-write profile staging/association, uncertain recovery, frozen preparation and paid-acquisition
correction authority. All inputs and transport responses are synthetic; installed/provider acceptance remains open.

`management-preparation-test` preserves next-day Enom paid privacy dispatch targets and refuses
wrong-action enrichment or changes to frozen renewal obligations.

The observation-budget, observation, observation-namesilo and observation-catalogue suites use real read adapters
with synthetic transports to cover durable wire quotas/route caps, old holders, stale-read
rejection, pending windows, restart/lease/resume, correction links and unchanged authority.
Regressions cover local quota deferral/reset, exhausted-pending acquisition phases, reversed
management execution order and durable catalogue failure holds without extending prices.
No installed schedule, provider acceptance or concurrent MariaDB guarantee is established.

### Owner pages

`owned-pages-test.php` exercises current native/ledger ownership, capability labels,
held contacts, pending transfers, safe correction states and real Blade rendering.
`PAYMENTER_TEST_APP=<pinned source> python3 scripts/render-owned.py SHELL_DIR OUTPUT_DIR`
renders synthetic owner DTOs inside the supplied site shell. It uses a disposable PHP runtime copied
from the prepared suite image and reads `SHELL_DIR/ref-domains-register.html`. It writes pages to
`OUTPUT_DIR` and copies them back into `SHELL_DIR` as `ui33-*.html` (`ui34-*.html` with `records`).
It does not boot the extension, read registrar state or enable processing.
The owner action/management suites cover exact encrypted code bytes, paid UTC cutoffs,
immutable setup, purchase grammar, native CSRF, atomic replay, engine requests and synthetic readback.
They also verify unresolved-peer/cooldown affordances and the explicit Enom default-DNS reset;
empty nameservers never imply a reset, and NameSilo does not offer one.

### Staff views

`staff-domains-test.php` uses pinned native Filament list, view and activity components:
16 permission combinations, deferred filters, current-role revocation, foreign binding exclusion,
unknown evidence, exact nested costs and HTML/Livewire secret boundaries. The optional
`staff-domains-render.php OUTPUT_DIRECTORY` renders static native panel fixtures with synthetic
records and the pinned compiled Filament stylesheet. Browser captures cover 1440/1024, light/dark.
`staff-domain-page-render.php OUTPUT_DIRECTORY` captures the Domains list and the domain page when active,
sync failed, demo paused under Enom Test mode, missing expiry, under review and pending order.
No provider requests, staff writes, installed registration or production acceptance are established.
The staff fixture also records Paymenter's native `*` role semantics (all read permissions,
no mutation actions) and paid-rejection credit-review selection; that SQL queue includes already
credited rows. Each row distinguishes credit markers from candidates.
The extension entry and a server row activate native admin discovery, even for a disabled row.

### Owner record controls

`owner-record-confirmation-test.php` covers the DNS records page: one changed record leaves the others as they were, a list that changed meanwhile, another customer's domain, a refused save, and the switch with its DS rule, also when the registrar can't give the DNS list. `domain-page-render.php` renders each state of the page and of the row that leads to it.
`owner-records-test.php` and `owner-record-errors-test.php` exercise native controllers and real Blade for DS and child nameservers. They cover queued grants/readback, preimages, exact TXT bytes through native trimming, retained server-side SRV IDs, bounded public-record retry responses, field scoping, replay, current ownership, unsupported tools and 50-record limits. Private request fields are neither rendered nor flashed. Contact and nameserver inputs share the engine limits and common input partials.

`render-owned.py SHELL_DIR OUTPUT_DIR records` adds synthetic record/error/held/max-record and shared regression fixtures to the existing owner renderer. Paths are CLI arguments; the supplied site shell and assets remain external. Reference: MIT Enom `444f31ce0bfd07216e5200544bffe863119d0e7d`, DNS/glue partials, DomainController record paths, shared styles/script and glue/single-DS regressions.

These are presentation checks, not installed provider acceptance. DNS/SRV editing needs a complete current record read first. Enom glue shows only confirmed changes made here, not a complete provider list.

### Staff operation review

The native staff-operation suites cover independent default-deny actions, locked fresh authorization,
required reasons for money actions, immutable before/after audit, one-use keys, stale/binding refusals, exact unsent
account credits, bounded read resumes and explicit refunded-renewal replacement. Paid sent/unknown
outcomes keep their account spending holds and cannot be released or credited by these actions.
`tests/staff-operations-render.php OUTPUT_DIRECTORY` renders the native queue, views, the four
confirmations and reason refusal with synthetic data; capture at 1440/1024 in light/dark.
`tests/staff-request-page-render.php OUTPUT_DIRECTORY` captures Registrar requests and the request page
when not sent, pending, under review, unconfirmed after payment, completed, and cancelled and refunded.
No resource or permission registration is installed by these fixtures.

### Staff TLD pricing and setup

Native Filament list, term-price detail and two-registrar setup use saved facts only.
Independent view/cost permissions, unknown/below-cost labels, stale refresh, foreign binding
and HTML/Livewire credential secrecy are checked offline. Native action tests cover reason/confirmation,
stale/replayed keys, current permissions, encrypted audit, margin holds, seller/holder separation,
acceptance narrowing/recovery and fake-only credential/probe paths. Default setup performs no I/O.
`tests/staff-tld-pricing-render.php OUTPUT_DIRECTORY` captures TLDs & pricing and the TLD page when prices are synced,
when sync failed with its stored cause, and with no registrar for new orders, across two registrar accounts (one demo).
`tests/retail-preview-test.php` saves **Edit prices** from the TLD page and checks that it publishes the
amounts its preview showed. `tests/tld-pricing-publish-test.php` checks that every settings action has a place
and that saving **Edit prices** publishes the previewed prices with new revisions, keeps below-cost holds and alerts, publishes default-pricing followers
account by account (a failure is named, saving again repairs it, a disabled account is skipped)
and refuses stale costs without changes. The TLD render also captures the price preview (below cost,
Default pricing, stale costs) and the Default pricing dialog.
Source layout/labels adapt Enom `444f31c` TldResource and EnomSetup (MIT).

### Neutral reminders and obligation alerts

`reminders-test.php`, `reminder-required-test.php`, `reminder-transfer-test.php` and `reminder-safety-test.php`
use native mail/queue fakes, exact invoice evidence and both registrar accounts.
They cover retained customization, unknown/missing/held alerts, below-cost invoices,
UTC catch-up, fair bounded cursors, paid-code deadlines, real account credit,
preferences and uncertain handoff without automatic replay. No provider transport.
`PAYMENTER_TEST_APP=<pinned source> python3 scripts/render-reminders.py OUTPUT_DIR`
renders all customer template branches as native HTML/text and the changed staff
surfaces with the pinned mail shell and compiled Filament CSS. Output is external.

### Initial managed-record observation

`observation-records-test.php` composes the real Enom read seam with injected transport,
account-fair work, encrypted complete/unknown inventories, sequence ordering, stale identity
refusal and owner Blade/POST gates. GET advice uses bounded history without row locks.
Enom glue is partial confirmed local history. `observation-namesilo-records-test.php` covers NameSilo DNS and DS record reads.
No provider calls, installed schedule or production database acceptance is established.

Render complete, unknown, partial, stale-generation and many-record owner pages offline with
`scripts/render-observations.py SHELL_DIR OUTPUT_DIR`, using the pinned native fixture.

### Native runtime registration

`runtime-install-test.php`, `runtime-presenter-test.php`, `runtime-notices-test.php`, `runtime-worker-test.php`, `runtime-wire-registration-test.php`, `runtime-wire-renewal-test.php`, `runtime-wire-management-test.php` and `runtime-lifecycle-test.php` cover retained lifecycle verification, singleton hooks, activation refusal/audit, paired owner-scoped theme DTOs, mandatory notices with schedules off, encrypted audit rotation and no-resend notification review. They use pinned native SQLite fixtures and fakes only. This is not provider, MariaDB or delivered-mail acceptance. See [runtime composition](runtime.md).

## Opt-in NameSilo OTE contract test

Run only with separate authority for the sandbox account and (for `--write`) its funds.
The runner is excluded from `tests/suites.json`, default suites and CI. Prepare the PHP suite image before the run.
Supply the key through `NAMESILO_SANDBOX_API_KEY` in the environment. No credential file is loaded by the runner.

```sh
# Offline guards; with PAYMENTER_TEST_APP this also exercises the actual registration path.
PAYMENTER_TEST_APP=/canonical/path/to/paymenter scripts/ote-contract.sh --self-test
# Check the UTC clock before each authorized run.
date -u
scripts/ote-contract.sh --read
date -u
PAYMENTER_TEST_APP=/canonical/path/to/paymenter scripts/ote-contract.sh --write
```

Both live flags refuse 18:00–21:00 UTC, with another check before every request and after
spacing waits. The sender permits only HTTPS `ote.namesilo.com`, exact Sandbox `/api` or
`/apibatch` origins, no redirects, proxies or retries, at most 60 sequential requests with
at least 1 second between starts. Purchases are limited to one generated random .com,
one registration year and at most one renewal year; explicit `auto_renew=0` and registration
`private=0` are enforced. Nameserver changes use NS1/NS2.NAMESILO.COM; DNS work is one TXT.
No caller-provided name, URL or command is accepted by the CLI.

`--read` checks balance, .com/.net prices and availability, bounded domain/order inventory
and the OTE `/apibatch/getAccountBalance` route. `--write` repeats reads before composing
the real registration preflight, sealed engine grant, profile proof, purchase mapping,
parser and adapter inside a disposable native SQLite fixture. Local identity, funding and
catalogue policy are explicitly synthetic; actual preflight reads remain real and missing
premium/contact/quote proof holds the write. The fixture never adopts another account domain.
A durably accepted production registration is followed by owned readback, bounded order/charge correlation,
NS, lock/unlock, repeated auto-renewal removal and TXT add/list/delete with readback.
Since the public renewal reference omits `auto_renew`, the write phase probes exactly one
annual renewal with that parameter only after active owned, future-expiry, auto-renew-off
readback. Request acceptance cannot establish whether an undocumented parameter was honored.
A blocked production gate is recorded; the runner does not fabricate proof to force a write.

A private `$TMPDIR/domains-ote-*/receipt.json` records request attempts before sending, shapes,
code values, parser/fixture mismatches and boolean evidence checks. Captures replace the query
key with `[redacted]`, omit all scalar account/contact/order/DNS values and unknown field names,
and assert credential variants are absent. Child output/errors are discarded; raw replies remain
in memory only. Receipts are never fixtures or committed. No account identifiers or domain names
are stored. Possibly sent purchases exit 3 and print `purchase_unresolved: true`; investigate before
another authorized write run. Exit 0 means observation completed; inspect mismatches separately.

This proves only the observed OTE contract. It does not enable production processing or establish
account identity, full history coverage/timezone/lag/retention, exact-term/premium guarantees,
restore safety, MariaDB races, installed integration or causal renewal-flag support. The real
reconciliation adapter is exercised without inventing history acceptance; incomplete evidence stays
unresolved.

Contact-profile diagnostics: `--profile-read --max-requests 7` repeats the six read probes,
then reads contact inventory without creating a profile or attempting a purchase. It needs the
same pinned native fixture as write mode to reconstruct the synthetic frozen contact. Its private
receipt contains only closed field-presence/type/exact-match booleans, shape/default categories
and current claim/binding checks. Inventory is diagnostic only, never creation or ownership proof.
Write receipts separately name the first failed readback predicate, current authority checks,
retained proof and a closed hold category. Production still requires fresh creation/readback.

The profile probe now records `exact_match` separately from the documented US/CA hyphenated-phone
equivalence and reports `profile_read_gate` only for one valid non-default identity match.
The contact readback contract test covers singleton/list projection, missing identity, changed
phone digits, malformed formatting, and unknown metadata without retaining live values.

Single-name registration availability has a separately correlated read-only probe in `--read`
(seven requests), with ordinary-name and exact registration-price/balance shape checks for that
probe name. This is not funding authority for the separate write, which keeps its own fresh
preflight and sequence reserves. The offline native OTE fixture reproduces the observed `available.domain` row object, including numeric metadata.
Nested-wrapper acceptance is limited to one requested registration name; malformed/missing evidence
cannot grant purchase permission. Existing list and unavailable/invalid contracts remain covered.

### Lost-attempt OTE reconciliation

`./scripts/ote-contract.sh --reconcile --attempt-receipt /private/prior/receipt.json --max-requests 15`
performs one bounded read-only investigation of a redacted unresolved registration receipt.
It permits only listOrders/orderDetails/listDomains/getDomainInfo at the guarded transport;
it sends listOrders, one inventory page and budget-bounded details for literal two-minute-window
headers. No domain is selected from inventory. Provider timestamps have no accepted timezone;
literal-window and internally consistent synthetic registration/amount counts are diagnostics only.
The original random name and authorized amount were not retained in the old redacted receipt.
Zero, one or multiple candidates therefore remain `ambiguous`, including empty inventory or history;
exit 3 preserves the original unknown purchase. There is no write/resume path in this mode.
The normal time, credential, host, receipt and no-retry guards apply; use an explicit cap of 2–15.
`ote-reconciliation-test.php` runs only synthetic transports in the offline contracts suite.

### Retained OTE purchase evidence

New writes persist `attempt-private.json` with mode 0600 before purchase dispatch. It contains
only the generated name, exact authorized decimal amount, term, route and UTC dispatch time.
It is separate from the redacted receipt; never copy it into logs, fixtures or commits. A renewal
archives the initial file privately as `registration-attempt-private.json` before replacing it.
Unknown registration replies invoke the real driver reconciliation in the same process, using
that original file and the remaining request budget. The closed observation is `registered_in_account`,
`not_registered` (exact account absence, empty successful orders and available nonpremium name),
or `ambiguous`. Matching account ownership requires a unique exact-name/term/amount order before
sandbox sequence continuation. These observations never complete native financial operations or
accept production history completeness/timezone. Only `registered_in_account` continues the sequence.
Both `not_registered` and `ambiguous` stop with exit 3 and never retry.
A separately authorized diagnostic `--write --registration-context interactive --max-requests N`
selects the existing interactive API route inside the runner only; background remains the default
for registration and renewal. A separately authorized renewal continuation may use `/api` as described
below. Unknown renewals reconcile read-only in the same invocation before the sequence can continue.
`ote-purchase-evidence-test.php` uses synthetic transports only and is part of contracts.

### Purchase-only OTE diagnostic routes

Separately authorized `--registration-context interactive` now reroutes **registerDomain only**;
RegistrationProfiles contactAdd/contactList and all other calls retain their production routes.
`--renewal-context interactive` similarly changes only renewDomain, and requires the continuation below. Defaults stay background.
Every code other than 300 records only its code and closed category in the receipt; raw string
detail is retained solely in the private mode-0600 attempt file, including pre-purchase refusals.
Credential-bearing detail is refused. Archived attempts and private details remain receipt-redacted.

Unknown renewal replies reconcile read-only in the same invocation, including transport failures:
exact owned-name expiry versus the retained pre-renewal date plus one year, and bounded order
history/details for the attempt window. Exactly one category is retained: renewed, not_renewed
(unchanged expiry and no matching order), or ambiguous. Renewed needs a unique exact-term/amount
order and full-year expiry; uncertainty is never promoted to a successful acknowledgement.
These sandbox observations do not accept production timezone/history completeness or settle charges.

Only after a separately approved batch renewal reconciles not_renewed, one explicit continuation
may use `--renewal-only --renewal-context interactive --attempt-receipt /private/prior/receipt.json
--max-requests N` (N at least 8, within the remaining total grant). It requires matching private
registration/renewal evidence and a recent dispatch, claims the prior evidence once before reads,
rechecks the original expiry, permits no contacts/registration/management, and renews the same name
once. Failure or ambiguity stops. The initial registration phase must not be repeated to continue.
The synthetic contracts and opt-in native self-test cover purchase-only routing, private refusals,
renewal categories, failed/partial reads, exact order correlation and consumed continuation proof.

The private snapshot now also names the purchase command and renewal expiry baseline; closed
renewal category and non-success details are private metadata. Updates preserve original evidence
with synced mode-0600 temporary files and atomic replacement. Continuation checks the retained
request count plus its explicit limit against 60, and the transport requires its claimed /api route.

## Native initial records

`runtime-records-test.php` exercises the registered observation seam with accepted synthetic ports, processing pauses, daily cadence, held manual recovery, numeric DNS/SRV presentation and source-ID preservation. Staff record holds use allowlisted current-identity reasons. Customer unknown-state notes distinguish ordinary checks from manually resumed checks. All reads stay offline; native renders accept output and supplied-shell paths as arguments.

Stopped scheduled-read coverage includes a domain-read failure while processing is paused, re-enabling without automatic retry, current-phase/binding exclusion and audited manual recovery. Staff alerts verify the exact resume-action label, bound request link and missing-request guidance.

## Supported PHP

Runtime source targets PHP 8.3 and 8.4, matching the pinned Paymenter release. The offline runner uses
Debian’s PHP 8.4 packages. A separate CI job parses every shipped
PHP file on PHP 8.3 and runs `tests/php83-compatibility-test.php`.
The token guard also runs with offline lint and the registered runner suite. It rejects
40 PHP 8.4 global functions from PHP NEWS (including Intl, OPcache, PCNTL, PgSQL and
Sodium additions), asymmetric visibility, property hooks and unparenthesized
`new` dereferences, with synthetic accepted/rejected fixtures. Namespaced user functions
and imports are resolved without executing source. This targeted check is not exhaustive:
dynamic function names, extension availability and untested runtime behavior remain
outside it. Passing it does not establish installed Paymenter or provider acceptance.

Storefront catalogue parity exercises real public endings/checks with separate malformed native
price/setup-fee, altered-marker and duplicate marker-set products. Healthy and registration-only
endings remain usable; stale, below-cost and unknown-cost acquisition evidence never leaks.

Cold public catalogue coverage compares one and ten terms across distinct selected price tables,
checks every amount against strict offer resolution, and bounds ending/check query growth.
Fresh-call invalidation covers native stock/plans, TLD and seller flags/revisions, rules, account
identity, acceptance revisions and current-price proof. Query logging forbids display writes;
only explicit synthetic availability checks read the provider port.

Holding provenance tests check billing, renewal proof, reminders, direct dispatch, observation and owner/staff presentation with purchased holdings and unverified imports.

### Runtime archive verification

`python3 scripts/build.py --output-dir /fresh/output` builds the complete native runtime.
References reachable from the entry point and native Admin discovery, plus literal
boot/view/migration paths, determine included roots. Source README files and tooling stay out.
Sorted uncompressed entries use fixed metadata, avoiding compression-toolchain variance.
The embedded `Domains/manifest.json` hashes all payload files. The adjacent release
`manifest.json` hashes every ZIP member, including the embedded inventory, and the ZIP itself.
Run `python3 scripts/build.py --verify /fresh/output/paymenter-domains-0.1.0.zip` before upload.
Checksums detect corruption, not publisher identity; obtain artifacts from a trusted source.
Package tests build the real tree twice, verify every member, omit referenced roots and
refuse converter paths, tampering, unsafe names, symlinks, collisions and oversized files.

### Native archive lifecycle acceptance

The native suite verifies the built ZIP before passing an upload copy to the pinned
Paymenter's real UploadExtensionService. A second disposable app copy uses installed files
without the source-tree runtime autoloader. The suite image includes `php8.4-zip` and its libzip dependency.
Fresh-process boot checks migration history, installed classes/pages/routes and one scheduler.
Same-ZIP reinstall and file-removal/reinstall via native Install preserve
raw ledgers/settings and all prior migration records; only account update timestamps are
normalized because native pause touches them. Native server deletion calls disabled then
refuses retained accounts; the separate uninstall hook also retains data. Upload-time schemas
are verified before repeating the native upgrade command as an idempotency check.
Customized notification templates are retained on reinstall.
Converter injection and a modified embedded manifest are rejected before native upload.

### Default-held registration from installed bytes

The installed-package fixture starts a third fresh native Install and proves no catalogue
ending/offer, no admitted native cart line and no checkout order/service/invoice/operation.
An adversarial native cart row with positive stock/price must receive the specific neutral
checkout refusal and roll back. Identity verification and audited catalogue review leave
processing off without accepted runtime composition and shared workers. A backfilled queued
registration cannot reach a provider executor; the real registration writer refuses with
`write_disabled` before engine resolution or wire calls. Transfer and renewal feature gates
remain independent and default off. No provider requests or live acceptance are implied.

Worker-deadline regressions in `operation-recovery-test.php` cover the 245-second last-send
boundary, refusal beyond it and claim-lock waits that consume the same entry budget. Late contact
recovery in `Support/late-contact-matrix.php` commits and explicitly retains the staff review hold
without adding queued jobs. Synthetic clocks and SQLite do not establish production lock latency.

Operation clock regressions cover elapsed fall-back boundaries and native datetime round trips. Operation rate regressions cover unchanged preclaim states, the durable 60-second retry, one eventual send and staff release of disabled writes.

## Opt-in MariaDB suite

Run MariaDB separately through the local suite limiter, by suite name or exact MariaDB test paths.
Set `TMPDIR` to a private scratch root, `PAYMENTER_TEST_APP` to the pristine pinned Paymenter
archive (with vendor and `.paymenter-source.tar`), and `CONVERSION_MARIADB_PHP` to a supported host PHP with
`pdo_mysql`; then run
`python3 scripts/test.py --suite mariadb`. No installed application or provider is used.
Docker or the existing `mariadb:11.4.5` image being absent produces a clear skip receipt;
there is no image pull. A skip exits 77, records incomplete acceptance in both receipts,
and is never MariaDB evidence. The runner admits one daemon before it seals any command
environment: `DOCKER_HOST`, else the endpoint of the caller's current Docker context. It must
be an existing local `unix://` socket; every MariaDB command gets it as `DOCKER_HOST`, no other
Docker setting reaches them, and the receipt records it as `docker_daemon`. No daemon to admit
is a skip, never a default socket. The runner starts one `dom-schema-` container for the run, labelled with its private
owner, with no network, published ports or persistent volumes, and stops it after success or failure; a harness
run directly starts its own. The files run on it one after another, and each creates and drops its own databases.
After each file the runner compares the server's databases, users and connections with those it had before the file,
fails a file that left any of them, naming what it left, and starts a fresh server for the next file. A server that
fails then ends the run, and the file's row keeps its own result with the error; a container Docker does not remove fails the run.
`tests/test_schema_mariadb_guards.py` checks the harness refusals and that check without Docker.

Lock order, as native checkout (Cart locks the customer before inserting its invoice):
every Domains writer locks the customer, then invoices, then what hangs off them, and reads
payment rows last (`HoldingNativeLocks::transactions`). Inside core's payment transaction
Domains only locks the invoice for status changes, reads native remaining and owner evidence plainly on the
same connection (AE owns funding when booted). While AE is not booted, it vetoes an unverified Paid update (remaining
above zero, or an AE owner present) without losing the payment.
A paid cancelled invoice with a still-sendable renewal stays cancelled
(`NativeDomainGuard`); after commit that renewal closes and its payment, or a complimentary receipt's,
returns as account credit (`Refunds::creditRenewalReceipts`, swept by `Refunds::creditRetired`).
`tests/test_receipt_lock_order_mariadb.py` pauses a receipt inside core's transaction beside
another customer's full decision and beside the same customer's checkout, including the actual Paid gate.
Set `DOMAINS_MARIADB_READ_COMMITTED=1` for the READ COMMITTED server proof (default REPEATABLE READ);
only the former checks a debit after the first core read. Domains does not check isolation; registrar spend
is separately verified. `tests/test_checkout_lock_order_mariadb.py`
holds a checkout on its customer row while Record answer and contact recovery wait on it.
`tests/test_user_deletion_mariadb.py` holds a receipt's invoice: deletion waits, then
refuses the retained customer. Lock proofs run on prefixed tables only; the schema files run with and without a prefix.

`registration-nameservers-test.php` runs both registrars through the real registration preflight
and native claim/finish path with a synthetic writer. Empty hosts, excessive counts and invalid
labels hold unsealed as `nameservers_required`, with zero reads/writes and a specific staff label;
Enom privacy refusal keeps precedence and valid inputs still seal. Claimed nameserver holds keep
definitely-unsent rejection and once-only account credit; unknown execution evidence blocks both
recovery proofs. Both registrars exercise staff refund and terminal-rejection recovery.

Registration reconciliation covers captured execution with a null order reference: a saved,
covering history acceptance permits Enom history reads and unique completion without replay.
Terminal-proof checks assert held/sealed/expired lifecycle reasons before exercising refusal
and re-read persisted reservations afterwards. Their example placeholders use the operation
fixture's sole published suffix, `.com` (`Support/commerce.php`).

## Coverage notes

Coverage details are in the [testing coverage index](testing-coverage.md), with area files in
`testing-coverage/`. Add new notes to the matching area file; this file keeps setup and suites.

## Parallel offline suites

`python3 scripts/test.py --jobs 4 --memory-mib 4096` requests four workers. An explicit
`--jobs` or `DOMAINS_TEST_JOBS` count that exceeds the memory budget or available host
memory fails at setup. CPU-based defaults shrink to fit. `--jobs 1` keeps serial execution.
`DOMAINS_TEST_JOBS` sets the default; otherwise it is half the CPU count, between one and four.
Each command starts with a fresh view of the shared app and its own temporary directory. An overlay keeps what it changes
in its case root, which is removed with it; every command sees the app at the same path. Each worker owns its PHP runtime.
Source and the shared app are checked before commands start and after the run. A full run compiles PHP and Blade sources once
from its own tree and commands read those opcodes; runs with `--only` read the Paymenter dependency's opcodes kept from
earlier named runs and compile the rest themselves.
Console output prints each command's block as it completes; receipts keep scheduled
plan order and indexed output files.
Receipts add `jobs` and command `seconds` for concurrency and timing.
Installed-package commands (`test_installed_*.py`, including NameSilo enrollment) drain the pool and run alone unless `DOMAINS_TEST_CGROUP` is set.
With it set, at most two installed lifecycles run concurrently (one with two workers). See [test scheduling](test-scheduling.md) for UI checks.
Command `started_seconds` and `finished_seconds` are monotonic offsets from run start;
the finish includes the integrity check, so receipts can verify that commands did not overlap.
The first failure stops new work; running commands finish by default. `--fail-fast`
cancels those peers. The standalone MariaDB suite runs serially.
In parallel runs, writes to `Domains/`, even when restored, fail.

Public registry expiry tests use synthetic bootstrap/HTTP bodies, endpoint DNS and clocks.
They retain date/instant precision, reject ambiguous expiry and unsafe endpoints, and
share the transfer client's strict selected-endpoint 404 classifier. No WHOIS fallback,
registrar operation, live RDAP acceptance or customer notification is exercised.

Registry work tests cover default-off/profile-independent enrollment, owner and native stamp
rechecks, exact claims, crash recovery, independent retry/circuit/429 policies and urgent
freshness transitions. RDAP and DNS reservations precede wire attempts; local deferral preserves
fresh facts. Delegation tests cover TTL-spaced classification confirmation and overflow cohorts.


Domain summary tests check batched native and ledger ownership, registrar nameserver evidence and bounded query counts. Nameserver template actions check staff authorization, optimistic revisions and replay protection.

### Focused iteration and timing evidence

Select focused tests from changed files and source dependencies: direct assertions, imports/requires,
shared fixtures/transitive consumers and source-wide scanners of changed bytes. Unchanged tests can catch
runtime regressions; `--only` does not expand dependencies. For adoption/registrar seams, use the
[source triggers and complete focused command](testing-coverage/adoption-focused.md), including the unchanged
`tests/adoption-preview-test.php` mid-read matrix. For native marker identity/public enrollment, use the
[native identity focused command](testing-coverage/native-identity-focused.md), including shared transfer and identity
consumers and separately recorded MariaDB scenarios.

The PR boundary runs `python3 scripts/test.py` with the pristine native dependency and prepared PHP suite image.
For focused iteration, `--only` selects exact registered test paths:

```sh
python3 scripts/test.py --only tests/test_runner.py tests/test_native.py
python3 scripts/test.py --only tests/test_installed_package_fresh.py
```

The second command requires the [offline native fixture](#offline-native-fixture). Selection follows scheduled plan
order, deduplicates paths and adds no implicit lint. Unknown paths, invalid manifests or mixing `--only`
with `--suite` fail; `--suite` still selects categories. Focused passes are not full boundary acceptance:
receipts record `only_tests`, `omitted_tests` and selected/omitted categories. `complete` covers the selected
plan and its dependency/runtime guards.

Every command, including lint, prints a JSON timing row with command index, execution `seconds` and integrity
`guard_seconds`; indexed stdout/stderr files are unchanged. Receipt `timings` records setup, command scheduling
and final guards; `run` includes execution/guards but excludes setup, receipt writing and cleanup. Parallel
command/guard totals sum worker time, not elapsed wall time; measure full wall time around the runner separately.

The [native paid](testing-coverage/native-paid.md) and [staff release](testing-coverage/release-parity.md) guard maps describe the focused tests.

`provider-send-guard-test.php` checks all three physical registrar senders with synthetic cURL,
all named command routes, UTC metadata, default-null sends and closed failure paths.
`provider-send-guard-operation-test.php` checks a funded native registration's guard refusal,
retained unsent evidence, staff release and later one-time dispatch without changing its debt.

`staff-hold-release-audit-test.php` repeats a paid native request’s Hold and Livewire Release
cycle, checking exact completed audit reasons/counts, no reason modal and its History request URL.

OTE order regressions use synthetic identities with observed title-case descriptions and
6.99/8.99 subtotals. `namesilo-read-test.php` and `ote-renewal-probe-test.php` retain
wrong-name/action/term refusals and unknown history acceptance. `ote-order-window-test.php`
models the observed same-day end-date omission through the runner's real correlation path.
`ote-collection-shapes-test.php` covers DNS and inventory singleton objects, empty/multiple
rows, malformed records, unknown fields, normalized success caches and original receipt shapes.
These offline cases do not accept provider history semantics or authorize purchase retries.
