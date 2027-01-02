# How NameSilo and Enom behave

Read this before changing what we send to either registrar. It holds what NameSilo confirmed, where the two differ, and
the live checks nobody has run. Commands are in the [API contract](api-contract.md), Enom's reads in
[Enom](enom-driver.md).

## What NameSilo confirmed

- **Lost replies.** After a timeout, read the domain and the order history first. There is no idempotency key and no
  maximum price. Status or expiry alone never proves a charge, and a purchase is never sent again. One exception is not
  a purchase: a lost `contactAdd` is [tried once more](namesilo-accounts.md#the-contact-of-an-order).
- **Pace.** `/api` takes one request at a time, a second apart. `/apibatch` takes 2 to 4; we use two. Nobody published
  how many failures suspend an account. Our own 60 a minute holds on OTE too.
- **Auto-renew.** Send `auto_renew=0` with every purchase. Automatic top-up of the account is a separate setting that
  Live needs off.
- **Failed transfers.** What to do depends on the status. NameSilo refunds only through its support, so we never ask for
  one automatically.
- **Glue** is IPv4 only. AAAA records in DNS are unrelated. A host with several addresses comes back without its name,
  so our form takes one.
- **OTE** is API only, at `https://ote.namesilo.com`. A name someone registered there is taken for everyone. Use .com
  and .net. It accepts only NS1 to NS8.NAMESILO.COM, is closed during the .com and .net drop windows, and pays from test
  funds. It refuses 12 contact, privacy, DNS and DS commands on `/apibatch`, so `Environment::route` uses `/api`.

## Where NameSilo and Enom differ

| Area | Enom | NameSilo |
| --- | --- | --- |
| Account | Login and token prove it. | A key proves access only: [accounts](namesilo-accounts.md#which-account-a-key-opens). |
| Order number | In the reply, except for transfers. | Never. Found in the order history (`Correlation`). |
| Late renewal | Off until the site allows it; Live needs evidence. | `.com` only, 25 days: [after expiry](staff-settings.md#after-expiry). |
| Restore fee | From the price sync, else 250.00 unless staff change it. The renewal comes on top. | Fixed costs from support, with one year included (`Driver`). |
| Imported domains | The renewal read says whether a name is premium. | Staff confirm the standard price first. |
| Nameservers | 2 to 12, or a reset to Enom's own. | 2 to 13, no reset. |
| Nameservers on transfer | Kept. | [NameSilo sets its own](https://www.namesilo.com/api-reference/pages?uid=domains/transfer-domain) unless we send them. |
| DNS records | One save replaces the list. Also URL, FRAME and MXE; SRV apart. | One write per record. Also CAA. |
| CAA | Not in the API. One record leaves the list unread (`CaaRecords`). | Flags 0 and 128 with issue, issuewild and iodef. |
| Web forwarding | URL and FRAME records. | `domainForward` for the whole domain. We don't send it. |
| Email forwarding | Not built. | Not built. |
| DS algorithms | 3, 5, 7, 8, 10, 12, 13, 14; digest 1 and 2. | The same, and 15, 16 and digest 4. |
| Glue | IPv4 or IPv6, one address. No list. | IPv4. Listed. |
| WHOIS privacy | Paid, so never offered (`SiteRules::privacy`). | Free and on by default where allowed. |
| Auth code | Emailed to the registrant. | Emailed to the administrative contact. |
| Contacts | One request changes the roles. | A new profile, then attach it. `.us` can't be edited. |
| `.us` details | On the order, with a country. | On the profile and the order. |
| Email check | `RAA_GetInfo`, with the suspension date if given. | `email_verification_required`. Only Yes with privacy off needs action. |
| Price of several years | The rate of its bracket times the years. | Our sum: no quote for a whole term. |

Closed at both: `.ai`, `.ca` and `.eu` (`RegistryInputs`). Transfers are also closed for `.uk`, `.de` and endings below
`.us` (`Offers`).

NameSilo [refuses privacy](https://www.namesilo.com/support/v2/articles/domain-manager/whois-privacy) for `.us`, `.in`,
`.tickets` and `.ca`, and its WHMCS module skips `.nl`, `.eu`, `.uk` and `.at`. We close all eight (`privacyClosed`).
Enom closes `.us`.

A reply alone never settles a charge at either. `ReconciliationEvidence::completion()` needs one accepted charge for the
original attempt and the owned domain's full term.

## Checks with no recorded result

These have only synthetic tests or provider documentation behind them. Record a result here when one is run.

NameSilo:

- A Live registration, renewal or transfer, including its charge and full-term expiry.
- Live order history: listing delay, time zone and retention. TEST has built-in defaults for registrations and
  renewals; Live needs its own dated values.
- Live `/apibatch` for the commands OTE refuses there, other than `contactList`.
- The setting that rejects invalid contacts, and fallback codes 301 and 302.
- `renewDomain` on an expired domain with restore turned off in API Manager.
- A transfer's status changes, completion and charge; the meaning of `checkTransferStatus` `expiration`; and
  what `Transfer price changed` asks of us or charges.
- Child nameservers on a Live domain: add one, replace its addresses, read back several and delete it. Run this before
  offering Live edits.
- DS algorithm and digest pairs accepted for each suffix.
- Whether `.us` details on the purchase are honored alongside `contact_id`, and what a foreign entity (`C31`, `C32`)
  must also supply. We send NameSilo only `usnc` and `usap`; Enom also gets a country.
- Premium names: availability, exact-term cost and renewal. They stay unsold.
- How many failed requests suspend an account.

Enom:

- Live order history: visibility delay and bill time zone.
- A Live grace renewal and its order wording.
- A completed TEST or Live inbound transfer and its final status wording.
