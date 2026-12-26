# Development tools

How to run them: [testing](../docs/testing.md).

- `bootstrap.py`: prepares the PHP and MariaDB images, Paymenter and optional AE Stripe with `--download`.
- `test.py`: runs all offline checks with `--all` and writes a private receipt for each phase.
- `affected.py`: picks the tests a change affects and splits them into CI shards, from `tests/affected.json`.
- `native.py`: checks the pristine Paymenter copy and makes a disposable fixture; downloads nothing.
- `build.py`: builds the runtime ZIP and its manifest; `--verify` checks a ZIP against the manifest beside it.
- `php-test`: runs PHP with network and process functions disabled.
- `ote-contract.sh`: the opt-in NameSilo OTE contract run.
- `render-*.py`, `check-*.cjs`: render pages with sample data and check them in a browser.
- `metrics.py`: measures the Domains tree for the CI metrics summary.

## PHP class references

CI resolves the imports and static class names in Domains and test PHP, compiled Blade views included. It does not
follow names in strings or variables. Run the same check with the native fixture:

```sh
python3 scripts/test.py --only tests/test_class_references.py
```

## Hosted Ubuntu runners

On GitHub-hosted Ubuntu 24.04, `bin_dir=$(bash scripts/hosted-php-userns.sh)` admits the binaries rootless namespace
setup needs when Ubuntu restricts unprivileged user namespaces. It prints the folder of the admitted copies, or nothing
when the restriction is off. Pass `--setenv="PATH=${bin_dir:+$bin_dir:}$PATH"` to `systemd-run` and
`DOMAINS_HOSTED_RUNC=${bin_dir:+$bin_dir/runc}` to the suite, as `.github/workflows/ci.yml` does.
