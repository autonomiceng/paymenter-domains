# Domains for Paymenter

This MIT extension sells and manages domains through Enom and NameSilo. Follow [CONTRIBUTING](CONTRIBUTING.md)
for scope, commits, attribution and pull requests. Report vulnerabilities through [SECURITY](SECURITY.md).

## Before changing code

- Read the [extension conventions](docs/paymenter-extension-conventions.md#keeping-paymenter-upgradable).
  Keep Paymenter, its schema, gateways and themes as shipped. Do not use container rebinding, route remaps, global hooks
  and version gates so Paymenter can upgrade independently.
- Use native [services and invoices](docs/design/native-lifecycle.md). Preserve invoice history and complimentary
  renewal cycles. Give each domain one renewal authority. Verify funding for the term and current ownership before
  spending. Resolve an unknown order outcome before sending again.
- Work offline with synthetic fixtures. Keep credentials, customer data, transfer codes, raw replies and private
  `.local/` files out of commits and packages. Authenticated provider calls, funding, staging or production access,
  deployments, migrations and releases require explicit permission. Claim only what you verified.

## Where code goes

Follow the [layout](docs/design/layout.md) under `Domains/`. Group classes by job. Keep shared services out of a
catch-all folder. Split and document a directory before it exceeds 40 direct PHP files. Only
`Domains/Money/StripeGateway.php` resolves or calls AE Stripe.

Under `Domains/Registrars/`, reach providers through `Dispatch/` and share types in `Contract/`. Each provider's `Api/`
may reference only itself and [allowed types](tests/test_registrar_api_imports.py). Shrink existing exceptions as you
work. Never add direct provider references, [literal exception-message matches or silent Throwable
catch-alls](tests/test_failure_patterns.py).

## Build and test

Read [testing](docs/testing.md) for Linux prerequisites, optional AE Stripe coverage and receipts. From the root,
bootstrap after cloning or changing pins. Only bootstrap downloads dependencies. The build verifies the ZIP and manifest
in a fresh `dist/`.

```sh
python3 scripts/bootstrap.py --download
python3 scripts/test.py --all
python3 scripts/build.py
```

Before committing, run `python3 scripts/affected.py --files <changed paths>` for native tests. Repeat with
`--suite <category>` for each affected category in `tests/suites.json`. Pass paths after each shard label to
`python3 scripts/test.py --only <paths>`. Run MariaDB separately.

Check data, access, actions, status, links and money. Assert wording only for refusal reasons, escaping, consent,
legal text and accessible names. Follow the [word list](docs/wording.md#words) on pages and in mail.
Call a holding a domain.

## Guides by change

| Change | Read first |
|---|---|
| A table, encrypted field, setting or lock | [Data model](docs/design/data-model.md), [retention](docs/retention.md) |
| What Enom or NameSilo is sent, or how a reply is read | [How they behave](docs/design/namesilo-provider-facts.md), [Enom](docs/design/enom-driver.md), [NameSilo API](docs/design/api-contract.md), [NameSilo accounts](docs/design/namesilo-accounts.md) |
| Changes to an owned domain | [Management](docs/design/management.md), [DNS](docs/design/dns.md), [NameSilo records](docs/design/management-sequence.md) |
| Transfers, imports | [Transfers](docs/design/transfers.md), [import checks](docs/design/adoption-preview.md) |
| Renewals, Auto Pay | [Renewals](docs/design/renewals.md), [Paymenter services](docs/design/native-lifecycle.md) |
| Refunds, free domains | [Returning payments](docs/receipt-returns.md), [free domains](docs/complimentary-accounts.md) |
| Prices, sales, staff settings | [Offers](docs/design/offer-feeds.md), [prices and sales](docs/design/staff-settings.md), [settings](docs/settings.md) |
| The minute job, reads, notices | [Background work](docs/runtime.md), [reading domains](docs/design/observation.md), [notices](docs/design/reminders.md), [balances](docs/design/registrar-balances.md) |
| What a theme, panel or other extension calls | [Host page](docs/design/host-surface.md), [checked changes](docs/checked-changes.md) |
| Words on a page | [Wording](docs/wording.md), [what people can do](docs/features.md) |
| Installing, Live, upgrading, restoring | [README](README.md), [Live approval](docs/design/live-activation.md), [release runbook](docs/release-runbook.md), [support decisions](docs/support.md) |
