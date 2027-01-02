# Testing

Read this before you run or add a test. The offline tests use synthetic data and make no registrar or
payment calls. You can run them from this repository alone. A pass covers the named fixtures and says nothing about a live account or a site's theme.

## Setup

Use a full Git clone on Linux x86-64 with Python 3.12+ and access to a local rootful Docker daemon with BuildKit.
The runner uses cgroup v2 with memory and swap limits, a systemd user session, rootless `runc`, `unshare` and
unprivileged user namespaces. Run as your normal user. No host PHP, Composer, Node or database is needed.

```sh
python3 scripts/bootstrap.py --download
python3 scripts/test.py --all
python3 scripts/build.py
```

Bootstrap builds the PHP 8.4 image with Chromium and the database driver, pulls the pinned MariaDB image and
downloads the Paymenter source named in [paymenter.version](../paymenter.version). It checks the tar and lock
hashes before installing Composer dependencies with scripts and plugins disabled in Docker. It verifies the
installed packages and the pinned AE Stripe export, both under the ignored `.cache/`. Repeat after pin changes.
Without `--download`, bootstrap only checks the local PHP image.

AE Stripe is optional. On a fresh clone add `--without-ae` to bootstrap for Domains alone. The runner announces
missing pairing coverage and still runs the standalone money and refund cases. Both suite receipts report
`ae_stripe.verified` and `ae_stripe.skipped_checks`, including checks within files that still pass.
A named `tests/paired/` file requires the partner. Add it with `python3 scripts/bootstrap.py --download --only native`.
A supplied but invalid export fails setup. Move stale `.cache/ae-pair` aside before fetching a new pin.

To reuse existing inputs, set `PAYMENTER_TEST_APP` to the absolute path of a pristine pinned release with
`vendor/` and the uncompressed source tar at `.paymenter-source.tar`. Set `DOMAINS_TEST_AE` to a local checkout
containing `AE_COMMIT` from `scripts/native.py` to export it when absent. Never point tests at an installed site.

## Run

- `--all` runs [MariaDB](#mariadb) first, then lint and all offline categories, including native and UI.
  Each phase writes its own receipt. A failed or skipped database run stops the command.
- `python3 scripts/test.py` runs the second phase alone. Without Paymenter it leaves out native and UI and
  records `fixture-free` coverage. With Paymenter but no AE Stripe it records `standalone`.
- `--suite <category>` runs one category from `tests/suites.json`, or `native`.
- `--only tests/<file> ...` runs exact test paths. It adds no lint and does not count as a full run.
- `--suite lint --lint-base origin/main` lints only the PHP changed since that commit.
- `--jobs N` (or `DOMAINS_TEST_JOBS`) sets workers. The default is half the CPUs, one to four.
  `--memory-mib` sets the worker reservation budget (default 2048). MariaDB always runs serially.
- `--fail-fast` stops running checks at the first failure.

Each run prints the path to its private `receipt.json` under the system temporary directory or a writable
`TMPDIR`. Check `complete`, `coverage`, omitted tests and every command's result. A skip, a partial run or
zero tests cannot qualify a release. The [build](../README.md#install) verifies the ZIP and manifest in a fresh `dist/`.

## Choose the tests a change needs

```sh
python3 scripts/affected.py --files <changed paths> --suite <category>   # each category in tests/suites.json, and native
python3 scripts/affected.py --base origin/main --suite native             # for committed changes
```

Pass the paths after the shard labels to `python3 scripts/test.py --only`. Keep MariaDB in a separate call.
For example, to rehearse a ZIP upload, retained reinstall, removal and upgrade on stock Paymenter, run

```sh
python3 scripts/test.py --only tests/test_installed_package_fresh.py tests/test_installed_package_upgrade.py
```

`tests/affected.json` drives the choice:

- A changed test, and tests that reach a changed file within `depth` hops, are picked.
  After the usual picks and any widening, remaining slots go to tests that import a helper in
  `tests/Support/` that imports the changed file under `Domains/`.
- `explicit` adds tests no file reference finds. `core` files and files that reach a quarter of all tests widen the
  pick. `every_change` tests run for any change but a docs-only one. `no_tests` files reach no test.
- `nightly` tests run only with `--all` or when that test file changed. A test belongs there when its failure is real
  but smaller breakage: not wrong money, a lost or wrongly renewed domain, a repeated registrar order or charge, wrong
  access or a leaked secret, lost data, a broken install, upgrade or restore, or a weekly flow that stops working. Add
  its path to `nightly`; a listed path that no longer exists stops the plan.

A new test file is native unless it is listed in its `tests/suites.json` category.

## CI

- `.github/workflows/ci.yml` checks repository hygiene, runs the categories that need no Paymenter checkout, parses
  shipped PHP on 8.3 and calls the native workflow. No UI or MariaDB test runs there: run those yourself.
- `.github/workflows/native.yml` runs the native tests `scripts/affected.py` picks: for a pull request its change, for
  a push to main what the push changed. It caps a change at 120 tests in up to six shards. Its daily scheduled run
  uses `--all` and never blocks a pull request. Run it by hand with a base, paths or all.
- Require the `Native / Status` check. Shard names change with the plan; Status passes only when the plan and every
  shard passed.

## Runs a person starts

### NameSilo OTE contract

Only with separate authority for the sandbox account, and for `--write` its funds. CI never runs it.

```sh
export NAMESILO_SANDBOX_API_KEY=...                                   # never a file
PAYMENTER_TEST_APP=/path/to/paymenter scripts/ote-contract.sh --self-test
scripts/ote-contract.sh --read --max-requests N
PAYMENTER_TEST_APP=/path/to/paymenter scripts/ote-contract.sh --write --max-requests N
```

- OTE blocks 18:00 to 20:59 UTC, so the script refuses then.
- `--max-requests N` (1 to 60) caps the requests of every phase but `--self-test`.
- The sender allows only `https://ote.namesilo.com`, no redirects or retries, one generated `.com` for one year.
- `--write` buys that name. As far as its requests last, it then sets the nameservers, unlocks and locks it, turns
  auto-renewal off, adds and deletes one TXT record, and renews the name for one year. Its funds must cover both.
- It keeps a mode 0600 `attempt-private.json` with the name, amount and time before it buys. Never copy it into logs,
  fixtures or commits.
- Exit 3 prints `purchase_unresolved: true`: a purchase may have gone through. Keep the receipt and the attempt file,
  and never repeat that write. For a registration run
  `--reconcile --attempt-receipt <receipt.json> --max-requests 15`: it only reads, and its answer allows no new write.
  It refuses a renewal: look for that order in the sandbox account.

### MariaDB

```sh
python3 scripts/test.py --suite mariadb
```

The runner uses the suite image's PHP client and a disposable, socket-only MariaDB 11.4.5 server pinned by
digest. The Docker context must use a local Unix socket. Keep `TMPDIR` short enough for a 107-byte socket path.
Tests never pull images. A missing daemon or MariaDB image skips the run (exit 77). An existing PHP launcher
with `pdo_mysql` can be supplied through `CONVERSION_MARIADB_PHP`.
`tests/test_staff_plans_mariadb.py` counts the rows each query of the staff domain and request lists and their alert
counts reads beside a long history, and fails when one reads most of it. Run it when you change one of those queries.
Set `DOMAINS_MARIADB_READ_COMMITTED=1` for READ COMMITTED in place of REPEATABLE READ.

### Screenshots

The optional host renderers need `PAYMENTER_TEST_APP` set to the canonical path of the app
printed by bootstrap (use `realpath`) and the PHP shared libraries on the host. They render sample data
for screenshots, boot no site and call no registrar.

- `python3 scripts/render-storefront.py SHELL_DIR OUTPUT_DIR`: search and pricing pages.
- `python3 scripts/render-reminders.py OUTPUT_DIR [test paths]`: customer mail, or the page a render test names,
  such as `tests/domain-page-render.php` or `tests/Support/pricing-scale-render.php`.
- `python3 scripts/render-owned.py SHELL_DIR OUTPUT_DIR [records]` and
  `python3 scripts/render-observations.py SHELL_DIR OUTPUT_DIR`: owner pages.
- `SHELL_DIR` holds a rendered site page, `ref-domains-register.html`, and its built assets.
- `node scripts/check-pricing-filter.cjs DIR` and `node scripts/check-row-labels.cjs`: browser checks of the pricing
  filter and of labels from 320 to 1920 pixels wide. They need Node.js, Playwright and Chromium.

## Supported PHP

Runtime code targets PHP 8.3 and 8.4, as the pinned Paymenter release does. The suite image runs 8.4; CI parses every
shipped file on 8.3 and checks that no 8.4-only syntax or function is used.
