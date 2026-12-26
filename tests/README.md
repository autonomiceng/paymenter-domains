# Offline tests

Setup and commands: [testing](../docs/testing.md).

- `suites.json` lists the non-native categories. Every other `*-test.php` and `test_*.py` file is native. A path that
  is missing or listed twice fails the run.
- `affected.json` maps changed files to the tests they affect.
- `bootstrap.php` supplies the standalone autoloader and assertions. `native-app.php` boots the disposable Paymenter
  copy; `Support/installed-app.php` boots an installed ZIP.
- `test_installed_package*.py` build the ZIP and install it in a disposable Paymenter copy.
- Fixtures use example domains, documentation IP addresses and placeholder credentials. No test calls a registrar.
