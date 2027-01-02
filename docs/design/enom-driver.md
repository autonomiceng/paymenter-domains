# Enom

For changes to what we read from Enom or how we judge its answers. Differences from NameSilo are in
[provider facts](namesilo-provider-facts.md#where-namesilo-and-enom-differ), writes to a domain in
[management](management.md#enom), prices in [offers](offer-feeds.md).

| To change | Start at | Test |
| --- | --- | --- |
| A read command or its limits | `Registrars/Enom/Api/ReadCommand`, `Client` | `tests/observation-enom-reader-test.php` |
| A purchase or a management write | `Api/RegistrationCommand`, `Api/ManagementCommand` | `tests/test_installed_package_enom_management.py` |
| Comparing expiry dates | `Registrars/Enom/Expiry` | `tests/adoption-enom-test.php` |
| Proving a charge | `OrderCharge`, `History` | `tests/renewal-enom-history-contract-test.php` |
| Live limits | `Registrars/Accounts/CallReservations`, `EnomLiveCalls` | `tests/enom-live-transfer-runtime-test.php` |

## Reading

- Reads go by HTTPS POST to the fixed TEST or Live address, without redirects, proxy or retries: 8 seconds to connect,
  25 in total, 1 MiB a reply and 8 MiB for the TLD list. XML depth and size are limited too.
- Get a reader from `AccountBindings::reader`. It proves the account and the site. `Client` alone proves neither.
- Contacts, expiry and renewal facts are read only after a fresh GetDomainInfo shows that we own the name.
- A missing fact stays unknown on its own. A failed read never proves that an earlier request failed.
- What Enom says about prices, registry questions and contacts stays on the server. Never log it, put it in diagnostics
  or show it to customers as it came (`ReadResult`).
- `GetBalance` proves an account: only a clean reply with a readable balance counts. It doesn't echo the login, and a
  wrong login and a wrong token look the same.
- TEST's TLD list mixes in IDN and numeric endings, which are skipped. A list with none we support is unavailable.
- An ending needs no questions only when the reply has no attributes and a count of zero.

## Prices

Prices stay text with Enom's four decimals. More digits fail the read rather than withdraw a price. Only
`ProductEnabled=false` means that there is no price. A quote is good for 300 seconds by default and never promises what
Enom will charge.

## Expiry

Enom rounds times differently in each reply. `Expiry::same` accepts 60 seconds between two times for one domain. A date
alone must be the Pacific day of the time, and two dates must be equal. The time from GetDomainInfo wins. When it gives
only a date, the expiry check uses GetDomainExp, and an import refuses. Near midnight UTC, a renewal or transfer needs
an observed time on the exact day of the new term.

## Can it be renewed

A renewal needs membership, GetExtendInfo and Check to agree on an ordinary price, the term, no hold and the expiry.
Grace needs one matching row in GetExpiredDomains and one year. A missing date, an unseen status word or a failed read
stays unknown. It is never taken as grace, and redemption is never renewed.

## Proving a charge

- With an order number, GetOrderDetail must show our one item, closed and successful, for the same action. Item and
  order amounts must be equal, which proves USD. Another amount than authorized is kept as a difference for staff.
- Order times have no zone, so the window is widened by 12 hours back and 14 ahead.
- Without a number, `History` reads the order list and up to 20 details a turn. The list shows no domain, so each row in
  the window needs its detail. Only a complete scan with every order settled counts.
- A late renewal (UpdateExpiredDomains) needs the same proof. Its acknowledgement gives neither cost nor expiry.
- Who decides is reconciliation, never this driver. A split, pending or unknown order stays open.

## Live

Live uses the same code as TEST with the address `https://reseller.enom.com/interface.asp`. It sends only with the
[site's entry](../settings.md#live-accounts) and [approval](live-activation.md). A login saved as TEST can't become
Live.

`domains_enom_live_calls` counts calls and reserved cost per UTC day. One update checks both limits and adds to them. A
purchase reserves before its seal, and keeps the reservation when it fails, times out or is never sent. At midnight UTC
an old reservation is refused and never turned into a new send. Free changes count as a call without cost.

Reads for sent requests go on after every switch is off. That never lets unsent work go out.
