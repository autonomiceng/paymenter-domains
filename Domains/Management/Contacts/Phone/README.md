# Bundled phone number library

`PhoneNumber` reads phones with [libphonenumber-for-php-lite](https://github.com/giggsey/libphonenumber-for-php-lite)
(Apache-2.0). Paymenter extensions cannot add Composer packages, so the upstream release archive ships here unmodified,
with its `LICENSE.txt` and our `NOTICE`. `PhoneNumber` loads its classes straight from the archive through PHP's `zip://`
wrapper (Paymenter requires the zip extension) with an autoloader appended after Composer's, so a copy that Paymenter
installs itself wins. Every test runner and the release ZIP use this same file; nothing is downloaded.

## Version bump

1. Download `https://api.github.com/repos/giggsey/libphonenumber-for-php-lite/zipball/<tag>` and check that the commit
   in its ZIP comment is the tag's commit.
2. Replace the archive here, named `libphonenumber-for-php-lite-<version>.zip`, and `LICENSE.txt` if it changed.
3. Update `PhoneNumber::LIBRARY` and `PhoneNumber::LIBRARY_ROOT` (the archive's top folder), the version and commit in
   `NOTICE`, and the path and SHA-256 in `BUNDLED` in `scripts/build.py`, which refuses any other archive.
4. Run `tests/order-contact-form-test.php` and `tests/test_package.py`.
