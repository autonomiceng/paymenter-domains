# Development tools

- `python3 scripts/bootstrap.py --download` builds the pinned PHP suite image, including native modules.
- `python3 scripts/bootstrap.py` (also accepts `--native`) checks for the prepared image offline.
- `scripts/test.py`: registered offline suites and lint; optional `--suite`, private JSON receipts.
- `scripts/php-test`: runner-only wrapper disabling network/process functions; an uncaught throw in the test or a support file it requires fails the run and names its file; a throw in a shutdown callback still relies on the completion check.
- `scripts/affected.py`: tests a change affects and their CI shards, from `tests/affected.json`.
- `scripts/native.py`: pinned pristine dependency guard and disposable fixture copy; no downloads.
- `scripts/build.py`: builds the runtime ZIP and its manifest; `--verify` checks a ZIP against the adjacent manifest.

See [verification](../docs/testing.md) for native dependency selection, checksum provenance and
coverage limits. Package tests run offline and do not replace installation checks on a deployed site.

## PHP class references

Run the same check as CI with the [native fixture](../docs/testing.md#offline-native-fixture) and an AE Stripe
checkout containing the commit pinned in `scripts/native.py`:

```sh
PAYMENTER_TEST_APP=/path/to/paymenter DOMAINS_TEST_AE=/path/to/paymenter-stripe python3 scripts/test.py --only tests/test_class_references.py
```

The check resolves imports and static class names in Domains and test PHP, including compiled Blade views.
It does not infer names from strings or variables. The optional cart screenshot helper gets BecoAdmin from
the supplied local theme.

## Hosted Ubuntu PHP suites

On GitHub-hosted Ubuntu 24.04, run `bin_dir=$(bash scripts/hosted-php-userns.sh)` before
starting the delegated service. Use `--unshare /usr/bin/unshare` if startup also calls
util-linux `unshare`. The runner user needs passwordless sudo and the system `apparmor_parser`
when Ubuntu restricts unprivileged user namespaces. The helper loads executable profiles for
root-owned copies on an executable mount under `/usr/lib`. It prints that directory, or prints
nothing when the restriction is off. Pass `--setenv="PATH=${bin_dir:+$bin_dir:}$PATH"` to `systemd-run` and invoke the binaries
by name. Domains passes the absolute profiled binary as `DOMAINS_HOSTED_RUNC` to its service.
The job logs identify the kernel, the parent runc executable and its AppArmor label. The
kernel journal records user namespace transitions or denials for the init child.
