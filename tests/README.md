# Offline tests

Run `scripts/test.py` after [bootstrap](../docs/testing.md). `suites.json` lists the
non-native categories and every other test file is native; missing and duplicate paths fail.
`bootstrap.php` supplies the standalone autoloader and assertions. PHP suites use pinned PHP and disabled network/process
entry points; Python checks use the standard library. Receipts identify omitted/unimplemented suites.

Synthetic fixtures use example domains, documentation IPs and placeholder credentials. The provider
and cURL suites preserve read-only dispatch, fallback/unknown classification, exact lexical money,
bounds and redaction. No real provider call is made.

Native checks require an explicitly selected pristine Paymenter dependency. `native-app.php` boots
only the disposable copy; `native-fixture-test.php` proves the harness's migration/model/rollback and
HTTP guards. The failure-exit regression is skipped explicitly when native is omitted. Native tests
install the Domains extension in that copy and exercise checkout, billing, renewal, management, ownership
and staff pages. `test_installed_package*.py` install the built ZIP; other `test_installed_*` files that boot
`Support/installed-app.php` load classes from the installed copy, and those that boot `native-app.php` load the
checkout. The `package` suite builds
and verifies the runtime ZIP, and the `ui` suite drives registration and staff refund pages in a browser.
