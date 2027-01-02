# Settings

For the person who runs the site: every setting, its default and what it changes. Staff screens save with a current
permission, a fresh confirmation and a reason. Upgrade steps are in the [release runbook](release-runbook.md).

## Site configuration

These are Laravel config keys, for example in `config/domains.php`. They are not environment variables. After a change,
rebuild the config cache, if the site keeps one, and restart PHP and the queue workers. Use PHP booleans, integers and
decimal strings: the string `"true"` or a numeric spend limit refuses sends.

| Key | Default | What it does |
| --- | --- | --- |
| `domains.enom_identity.environment` | Unset | `test` or `live`. Lets Enom accounts connect, show a balance and, on TEST, sell. Live needs the list below too. |
| `domains.namesilo_account.environment` | Unset | The same for [NameSilo](design/namesilo-accounts.md). |
| `domains.enom_live.accounts`, `domains.namesilo_live.accounts` | Empty | The Live accounts that may send: [Live accounts](#live-accounts). |
| `domains.enom_test_sends_per_day`, `domains.enom_test_sends_per_minute` | `1000`, `600` | [TEST send limits](#enom-test-send-limits). `0` refuses all. |
| `domains.namesilo_test.daily_call_cap`, `.daily_spend_limit_usd` | `1000`, `1000.00` | The same for NameSilo TEST, as our own limits. |
| `domains.adoption.enabled` | Off | Lets staff confirm [imports](adoption.md). |
| `domains.provider_send_guard` | `null` | A callable asked before each registrar request: [send guard](#send-guard). |
| `domains.support_url` | Unset | Where "Contact support" goes while tickets are off: an `http:`, `https:`, `mailto:` or `tel:` link. |
| `domains.time_zone` | `app.timezone` | The calendar for dates on our pages and for what reads as past due. An invalid name means UTC. Billing days always follow `app.timezone`. |
| `domains.site_dns_default.nameservers` | Unset | The first default nameservers. It never moves a choice staff saved. |
| `domains.test_payments` | Unset | `true`, or a callable returning true, when the shop takes test payments only. Imports on TEST accounts need it. |

A theme can also set `display_zone`, `renewal_card`, `renewal_failure`, `renewal_preview`, `moment_init` and
`demo_tag_view` under `domains`. Each is read where the page prints that fact.

## Staff settings

Under **Domains → Settings** and on each account's page under **Registrars**.

| Setting | Default | Notes |
| --- | --- | --- |
| **Registrar requests**, per account | Off | The one switch for registrations, renewals, transfers and changes. Off also stops new renewal invoices. Issued invoices stay payable, and paid work waits until it is on again. |
| **New sales**, per account | On | Off stops registrations and transfers in. Everything else goes on: [new sales](design/staff-settings.md#new-sales). |
| **API calls**, per account | 600 a minute at Enom; search may use 40% of the day | See [call limits](design/live-activation.md#call-limits). |
| **Late renewal** | Off | [After expiry](design/staff-settings.md#after-expiry). Turn on **Block Restorations** in NameSilo's API Manager first. Enom Live needs [evidence](#enom-late-renewal-evidence). |
| **Early renewal** | Off | Lets owners order before the scheduled invoice: [below](#renewal-invoices). Off stops new ones only. |
| Renewal invoice days | Issued 21 and due 7 days before expiry | Whole days, `3 ≤ due < issue ≤ 365`. Issued invoices keep their amount, term and dates. An unreadable saved value refuses new invoices. |
| Price age | 48 hours | 24 to 168. How long new orders may use a saved cost. |
| Expiry reminder emails | On: 60, 30, 7, 3 and 1 days before, 3 after | Paid missing-code and account-credit notices go out even when this is off. |
| WHOIS privacy | Included at NameSilo, not offered at Enom | [Where it applies](design/namesilo-provider-facts.md#where-namesilo-and-enom-differ). |
| Default pricing and card fee | | [Prices](design/staff-settings.md#tld-prices). |

`transfer_lock_days` (60, from 0 to 365) has no form. It sets both transfer lock periods.

Paymenter's own **Use credits automatically** is on by default. A scheduled renewal invoice uses it before Auto Pay.
Anyone with Paymenter's server edit permission can read the saved registrar credentials.

## Live accounts

A Live account needs one entry in its registrar's list and **Registrar requests** on. There is no switch per action.

1. Set the app URL to the site's canonical HTTPS address, for example `https://billing.example.com`.
2. Connect the account. A login the list does not name can be identified and read its balance, nothing more.
3. Copy **Live account ID** from its page. Add the entry with the fields below and restart PHP and the workers.
4. Sync prices and choose the TLDs to sell. TEST settings give a Live account nothing.
5. Turn **Registrar requests** on. That [approves](design/live-activation.md) the account and binds it to this site
   for good. A copied site, another login or a login once saved as TEST is refused.

Turn **Registrar requests** off before you verify a login again. Requests already sent are then only read, with their
original request key and account. TEST results and settings copied from another site never count for a Live account.

Enom entries are keyed by the lowercase login. NameSilo entries are a plain list.

| Field | Meaning |
| --- | --- |
| `fingerprint` | The exact **Live account ID** |
| `daily_call_cap` | Integer, default `0` |
| `daily_spend_limit_usd` | Decimal string, default `"0.00"` |
| `evidence` | The registrar's dated answer: [below](#live-evidence) |
| `late_renewal_evidence` | Enom only, for late renewal: [below](#enom-late-renewal-evidence) |

The limits count calls and admitted cost per login and UTC day, across servers and actions. They are reserved before a
send. A failed or timed-out request keeps its count. Enom keeps an unsent one too; NameSilo gives it back when the
request stopped before the wire. An unreadable limit refuses sends. A limit bounds what we authorize, not what the
registrar charges: a different charge goes to staff and never permits a second write.

### Live evidence

The registrar's written answer, or your own reading of the Live account's order history. Keep the redacted original
elsewhere. Never build it from test data, and never guess a value: a contract the reader doesn't support needs code.

| Field | Value |
| --- | --- |
| `fingerprint`, `site` | This account and this site's canonical URL |
| `confirmed_on` | `YYYY-MM-DD`, not in the future |
| `reference`, `sha256` | A safe case or document number, and the hash of the kept original |
| `currency`, `complete_history` | `USD` and `true` |
| `history.registration`, `.renewal`, `.transfer` | `timezone` string, `lag` and `retention` in whole seconds |
| `portal_controls`, NameSilo only | `reject_invalid_contacts`, `restore_disabled` and `auto_replenishment_disabled`, all `true` |

Leave `.transfer` out while you don't sell transfers. Without it only transfers stop. Each account reads it again at
every send, and a transfer answer added later is picked up on the account's next turn.

### Enom late renewal evidence

Ask Enom to confirm the rules below for your account first. If its answer differs, the reader must change before you
add this. Without valid evidence late renewal stays closed on Live.

- `contract` is `enom_grace_v1`, `expiry_timezone` is `America/Los_Angeles`, `deadline` is `expiry_plus_delete_day` and
  `price` is `getextendinfo_check_renewal`. They name the one reader we have, not a promise by Enom.
- `reference`, `sha256` (64 lowercase hex digits) and `verified_at` (UTC, DATE_ATOM) identify the answer.
- Enom must confirm the time zone of GetDomainInfo, the Renewal DeleteDay offset and reactivation flags of
  GetTLDDetails, that the GetExtendInfo and Check prices match, and the fee and term of UpdateExpiredDomains.

## Enom TEST send limits

Each Enom TEST login has a daily limit in the shared call ledger and a minute limit in the cache. Servers with the same
login share them. **API calls → Edit** replaces both numbers. Values run from 0 to 100000. An invalid value or an
unreadable count refuses sends. Failed and timed-out requests count. Each daily window lasts 24 hours from its first
send. Clearing the cache resets only the minute count.

Versions before December 26, 2026 (commit `cf13bdc91`) counted TEST requests in the cache. Going from or to one of them
starts the 24 hours again. To keep the limit, stop every TEST request, reads too, for 24 hours first.

Before you go back to a version without **Calls per minute**, set a changed Live value back to 600.

## Renewal invoices

- Scheduled invoices go out from the issue day, for as long as the customer still gets the usual days to pay, at most 7,
  before the [last day to order](#last-day-to-order). With the default days that ends 8 to 10 days before expiry. This
  can be after the regular due date. A complimentary renewal only starts before its regular due date.
- An invoice the customer asks for is due on the regular due date, or the same day once that date has passed.
  A late renewal invoice is due the same day.
- **Renew now** needs **Early renewal** on. It works up to the last day to order and for terms ending within ten years.
  Repeating the request reuses its invoice. A cancelled or disputed cycle needs staff, never a second invoice.
- An unpaid early invoice closes after 7 days if that is before its issue date. Otherwise it stays as that cycle's
  invoice (`RenewalCycles::earlyCloseAt`).
- **Auto-renew** is on until the owner turns it off. Off cancels the unpaid invoice and stops later ones. An invoice
  with a processing payment stays, and goes if that payment fails. A partly paid invoice refuses Off until staff cancel
  it, which returns the payment. The switch never changes auto-renew at the registrar, and a staff stop outranks it.
- Scheduled USD invoices use account credit first, then AE Stripe charges the rest under the agreement frozen at issue.
  Manual and late invoices are never charged automatically. Retries are in [renewals](design/renewals.md#auto-pay).

### Last day to order

The expiry date is not the deadline to renew. Start with the invoice:

- **Check 20 days before expiry.** By default the scheduled invoice goes out 21 days before. With other invoice days,
  check the day after the issue day. Every domain that should renew needs an invoice by then.
- **If it is missing, act the same day.** Open the domain in Domains and fix what stops it, such as **Registrar
  requests** or **Auto-renew** being off, or an import without a confirmed price. The next billing run then makes the
  invoice. By default, 10 days before expiry is the last day to count on for this.
- **After that, no new invoice is made by default.** Turn on **Early renewal**, and the owner can use **Renew now** once
  the cause is fixed. With it already on, the owner can order before the scheduled invoice too.
- **Have the invoice paid at least a week before expiry.** A payment, a registrar balance or an unclear request can take
  days.

Three days before expiry is the last day to count on for an order or a payment. It is in time at both registrars, in
every time zone. After expiry only [late renewal](design/staff-settings.md#after-expiry) is left, where it is on and the
domain qualifies.

For developers: `BillingCalendar::lastDay` decides the exact last day to order, and `RenewalRetries::sendUntil` the
exact last moment to send.

## Price reads

A successful price read is due again after 24 hours. A failed one retries after 2, 10, 60 and then 360 minutes and shows
**Sync failed**. **Sync prices** asks for a read one minute after the last attempt at the earliest. Enom reads prices
only when the account may read its catalogue: a Live login without an entry shows **Sync failed** without a call to
Enom, so check the settings before the connection. A price check in the cart covers one order and refreshes nothing
else.

Keep price reads on while sent requests wait for an answer, and leave part of the daily limit for renewals.

## Send guard

A site can audit or refuse each physical registrar request with a callable:

```php
fn(string $registrar, string $environment, string $command, \DateTimeImmutable $utcNow): void
```

- `$registrar` is `enom` or `namesilo`, `$environment` is `test` or `live`. The class
  `Registrars\Accounts\ProviderSendGuard` lists every command. Credentials, parameters and replies are never passed.
- Throwing, or an invalid value, refuses the send and discards the exception. Enom treats it as not sent.
- Live reservations stay counted after a refusal. An Enom TEST request refused here is not counted.
- It must return quickly: its time comes out of the request's deadline.
- It covers every read and write we send. A site that registers its own exchange owns its own policy.

## Request body limits

Set PHP `post_max_size` and the web server's body limit. `RawPost` refuses a declared body over 1 MiB and reads at most
one byte more, but Laravel may buffer the body before our code runs.
