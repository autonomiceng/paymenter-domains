# Testing

How to set up, run and choose the offline tests. Synthetic tests make no registrar call: a pass says nothing about
real registrar replies, MariaDB locking or an installed site.

## Setup

1. Build the PHP suite image: `python3 scripts/bootstrap.py --download`. It needs Docker with BuildKit, Linux
   cgroup v2, rootless runc and user namespaces. Repeat `--download` to pick up a new PHP patch. Without
   `--download` it only checks the local image.
2. Native and UI tests also need two checkouts, given as absolute paths:

   ```sh
   export PAYMENTER_TEST_APP=/path/to/paymenter        # pristine pinned release, with vendor
   export DOMAINS_TEST_AE=/path/to/paymenter-stripe    # contains AE_COMMIT from scripts/native.py
   ```

   `PAYMENTER_TEST_APP` is the release named in `paymenter.version`, extracted with `vendor/` and its original
   uncompressed tar at `.paymenter-source.tar`. Follow the download and Composer steps in
   `.github/workflows/native.yml`. The runner checks the commit and hashes and refuses any change to the copy.
3. Export `TMPDIR` to a writable scratch folder.

## Run

- `python3 scripts/test.py` runs every category but MariaDB, which has [its own command](#mariadb). Without
  `PAYMENTER_TEST_APP` it also leaves out native and UI and says so in the receipt.
- `--suite <category>` runs one category from `tests/suites.json`, or `native`.
- `--only tests/<file> ...` runs exact test paths. It adds no lint and does not count as a full run.
- `--suite lint --lint-base origin/main` lints only the PHP changed since that commit.
- `--jobs N` (or `DOMAINS_TEST_JOBS`) sets workers; the default is half the CPUs, one to four. Each worker reserves
  1 GiB of `--memory-mib` (default 2048). A count that does not fit fails and names the count that fits.
  Free memory is `MemAvailable` lowered to the cgroup v2 headroom. Cache that another group holds with `memory.min`
  still counts as free, so on such a host set `DOMAINS_TEST_JOBS` to a count that fits.
- `--fail-fast` stops running checks at the first failure.

Each run writes `$TMPDIR/domains-tests-*/receipt.json` with every command, its exit and output files. A skip, a
partial run or zero tests is not a pass.

## Choose the tests a change needs

```sh
python3 scripts/affected.py --files <changed paths> --suite <category>   # each category in tests/suites.json, and native
python3 scripts/affected.py --base origin/main --suite native             # for committed changes
```

Pass the paths it prints to `scripts/test.py --only`. `tests/affected.json` drives the choice:

- A changed test, and tests that reach a changed file within `depth` hops, are picked.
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
CONVERSION_MARIADB_PHP=/path/to/php-with-pdo_mysql python3 scripts/test.py --suite mariadb
```

It also needs `TMPDIR` and `PAYMENTER_TEST_APP`, and the local `mariadb:11.4.5` image; nothing is pulled. Without
Docker or the image it exits 77, which is a skip, not a pass. `DOMAINS_MARIADB_READ_COMMITTED=1` runs the lock tests
under READ COMMITTED instead of REPEATABLE READ. Run it before a release with a schema step.

### Screenshots

These render pages with sample data for a screenshot beside the approved mock. They boot no site and call no registrar.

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
