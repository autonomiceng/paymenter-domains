# Domains for Paymenter

A [Paymenter](https://paymenter.org) server extension that sells, renews, transfers and manages domain names through
Enom and NameSilo. It is in development: its registrar paths have run against Enom TEST and NameSilo OTE, never a
live account. It targets the Paymenter release pinned in [`paymenter.version`](paymenter.version) and uses Paymenter's
own services, invoices and admin pages.

## Install

From a trusted checkout, build a ZIP with Python 3 and check it before upload. Use a fresh output directory
(`dist/` by default). Keep the adjacent `manifest.json` for verification. A checksum proves integrity only.

```sh
python3 scripts/build.py
python3 scripts/build.py --verify dist/paymenter-domains-*.zip
```

1. [Install Paymenter](https://paymenter.org/docs/installation/install) if you need a stock site.
   Start with no Domains data from another package. Pause legacy Enom processing.
   In the admin panel open **Extensions → Available Extensions → Ready to Install / Upload → Upload Extension**.
   Upload the ZIP as built. Paymenter puts it in `extensions/Servers/Domains/` and runs the install hook.
2. [Check the installed schema](docs/release-runbook.md#verify-an-upload). In **Extensions → Servers**, create
   the first server with a name and **Server** set to **Domains**. Paymenter loads the extension through this
   record. A fresh installation has no connected registrar account and sells nothing.
3. Rebuild any route cache and restart PHP and queue workers. Check that **Domains → Settings → Registrars**
   shows the server. Leave registrar requests off until the site is ready.

For an upgrade, upload the new ZIP through the same page and keep the existing servers. Follow the
[upgrade and removal steps](docs/release-runbook.md#upgrade-or-remove) before replacing any files.
Uninstall retains domain and billing records.

## Turn on

1. Before boot, set `domains.enom_identity.environment` or `domains.namesilo_account.environment` to `test` or
   `live` in the site configuration. Then rebuild the configuration cache, if the site keeps one, and restart PHP and
   queue workers.
2. In **Domains → Settings → Registrars**, open the server and connect its credentials.
   Add another account there for a second registrar.
3. In **Domains → TLDs & pricing**, sync prices, tick the TLDs to sell and use **Set up sales** to set their terms and
   the registrar for new orders. If the list is empty, turn off its **For sale** filter.
4. Turn **Registrar requests** on for the account. Registrations, renewals, transfers and changes all follow this one
   switch. On a Live account turning it on is the approval: see [Live approval](docs/design/live-activation.md) and
   the settings in the [release runbook](docs/release-runbook.md#settings-and-safe-defaults).

The site needs shared cache, session and queue workers and a running scheduler ([runtime](docs/runtime.md)).
Imports stay off until a site admin turns them on ([imports](docs/adoption.md)). Staff see registrar balances on
the Registrars page ([balances](docs/design/registrar-balances.md)).

## Develop

Follow [testing](docs/testing.md#setup) for Linux prerequisites and optional AE Stripe coverage. From a clone,
`python3 scripts/bootstrap.py --download` prepares the dependencies and `python3 scripts/test.py --all` runs
the offline tests including MariaDB. See [AGENTS.md](AGENTS.md) for code ownership and
[CONTRIBUTING.md](CONTRIBUTING.md) before a pull request.

## License

[MIT](LICENSE), copyright 2026 Autonomic Engineering. Enom, NameSilo and Paymenter are trademarks of their owners;
this is an independent project.
