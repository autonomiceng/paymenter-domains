# Domains for Paymenter

A [Paymenter](https://paymenter.org) server extension that sells, renews, transfers and manages domain names through
Enom and NameSilo. It is in development: its registrar paths have run against Enom TEST and NameSilo OTE, never a
live account. It targets the Paymenter release pinned in [`paymenter.version`](paymenter.version) and uses Paymenter's
own services, invoices and admin pages.

## Install

```sh
python3 scripts/build.py --output-dir /new/folder
python3 scripts/build.py --verify /new/folder/paymenter-domains-*.zip
```

- Upload the ZIP in Paymenter on a site with no Domains data left from another package. Uploading the same package
  again keeps domains, settings and billing records.
- Restart PHP and queue workers after replacing files.
- A checksum proves the file is intact, not who built it. Take the ZIP from a source you trust.
- Uninstall keeps domain and billing records. A Domains server with a registrar account can't be deleted; turn
  **Registrar requests** off instead.
- A fresh install creates no registrar account and sells nothing.

## Turn on

1. Before boot, set `domains.enom_identity.environment` or `domains.namesilo_account.environment` to `test` or
   `live` in the site configuration. Then rebuild the configuration cache, if the site keeps one, and restart PHP and
   queue workers.
2. In **Domains → Settings → Registrars**, add the account and connect its credentials.
3. In **Domains → TLDs & pricing**, sync prices, tick the TLDs to sell and use **Set up sales** to set their terms and
   the registrar for new orders. If the list is empty, turn off its **For sale** filter.
4. Turn **Registrar requests** on for the account. Registrations, renewals, transfers and changes all follow this one
   switch. On a Live account turning it on is the approval: see [Live approval](docs/design/live-activation.md) and
   the settings in the [release runbook](docs/release-runbook.md#settings-and-safe-defaults).

The site needs shared cache, session and queue workers and a running scheduler ([runtime](docs/runtime.md)).
Imports stay off until a site admin turns them on ([imports](docs/adoption.md)). Staff see registrar balances on
the Registrars page ([balances](docs/design/registrar-balances.md)).

## Develop

Read [AGENTS.md](AGENTS.md) for where code lives and which page to read, [CONTRIBUTING.md](CONTRIBUTING.md) before a
pull request and [testing](docs/testing.md) to run the tests.

## License

[MIT](LICENSE), copyright 2026 Autonomic Engineering. Enom, NameSilo and Paymenter are trademarks of their owners;
this is an independent project.
