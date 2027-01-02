# NameSilo API contract

For changes to a NameSilo command, its fields or how we read a reply. What NameSilo confirmed and how it differs from
Enom is in [provider facts](namesilo-provider-facts.md). Who may send is in [NameSilo accounts](namesilo-accounts.md).
Official source: the [API reference](https://www.namesilo.com/api-reference).

| To change | Start at | Test |
| --- | --- | --- |
| A command's fields | `Registrars/NameSilo/Api/PurchaseMapping`, `DnsMapping`, `DsMapping` | `tests/namesilo-runtime-purchase-test.php` |
| Reading a reply | `Registrars/NameSilo/Api/ResponseParser` | `tests/namesilo-runtime-read-test.php` |
| What a refusal means | `RefusalKind`, `RegistrationRefusals` | `tests/management-refusal-test.php` |
| Finding a charge | `Registrars/NameSilo/Correlation` | `tests/transfer-namesilo-completion-test.php` |

Never do these:

- Send a purchase again after a timeout or an unclear reply. There is no idempotency key and no maximum price.
- Take a reply as proof of a charge or a finished purchase. That needs the domain, its expiry and one matching charge.
- Decide from the provider's words, except the exact refusals named below.
- Log a URL, key, reply, contact or auth code.

## Wire

- Every command is an HTTPS GET, writes too, with `version=1`, `type=json` and `key` in the query.
- A person waiting uses `/api`, automated work `/apibatch`
  ([policy](https://www.namesilo.com/support/v2/articles/account-options/api-automated-batch)). The caller says which.
  OTE refuses 12 commands on `/apibatch`, so `Environment::route` sends those to `/api` there.
- Live is `https://www.namesilo.com` and OTE `https://ote.namesilo.com`, from an enum and never from a caller.
- No redirects, proxy or retries. Connecting may take 8 seconds, a request 25, and a reply 1 MiB. A larger one is
  unknown.
- A reply is `request: {operation, ip}` and `reply: {code, detail, ...}`. The documented examples mix strings and
  numbers and contain errors, so test data is synthetic.
- Money stays text, never a float. Amounts are plain digits or grouped thousands, with at most two decimals. Prices in a
  search may have more and never fund an order.

## Reply codes

A code that fits no row below leaves the result unknown. Unknown is never sent again.

| Code | Meaning | We treat it as |
| --- | --- | --- |
| 101 to 108 | The request itself is wrong | Refused; an order waits for **Check status** |
| 109 to 113, 116 to 120 | Key, account, card or funds refused | Refused, nothing bought |
| 114, 263, 264, 265, 266, 267 | Name, term or transfer not possible | Refused, for the commands below |
| 115, 201, 261, 268, 400 | Registry silent, internal error or work still going | Unknown |
| 200 | Domain inactive or not in the account | Refused, only for `getDomainInfo` and DNS or DS writes |
| 210 | General error | Unknown, except a [blocked restoration](#renewal) and [refused records](#refused-records) |
| 250 to 253, 255, 256 | Auto-renew, lock or privacy is already so | Read it back |
| 254 | Nameserver change refused | Refused |
| 262 | Already active here | Unknown: it may be an earlier purchase |
| 280 | DNS change failed | Unknown, except [refused records](#refused-records) |
| 300 | Accepted | Success of the call, not of the work |
| 301, 302 | Done with NameSilo's nameservers or contacts | Bought, with a difference |

- **301 and 302** on a purchase block another send and an automatic refund. The difference needs its own correction.
- Which refusals count: registration 263 and 267, transfer 263 and 265 to 267, renewal 263 and 264, search 267. The
  common codes 101 to 114 and 116 to 120 count everywhere.
- A refused registration proves itself with 114, 263 or 267 in a reply of only `code` and `detail`. Domains then returns
  the payment by [itself](../receipt-returns.md). A refusal that carries an amount or order is a contradiction: unknown.
- A refused key, account or funds (Enom's "Bad User name or Password" too) puts the request on hold. Staff fix the cause
  and release one more try. Without enough funds it follows the ordinary funds wait.

## Refused records

Measured on OTE, each followed by a complete list that had not changed:

| Sent | Reply |
| --- | --- |
| Add a CNAME beside an A record | 280, "Cannot add or modify a record if an A, AAAA, MX, TXT, SRV, CAA with the same host already exists." |
| Add the same record again | 280, "Resource record id … already exists" |
| Add an A record whose value is no address | 210, "Invalid IPv4 address" |
| Change an A record to such a value | 280, "… must be a valid ipv4" |
| Add a record with a TTL of 5 | 280, "ttl: You must be between 3600 and 2592000" |
| Delete a record ID that is not there | 280, "record_id missing or invalid" |

NameSilo documents 210 only as "general error", so the code alone proves nothing. The unchanged list is needed too.

A DNS or DS write counts as refused when both are true:

- The reply is exact: our command, only `code` and `detail`, each field once, and 210, 280, 200 or a common validation
  code (101–114, 116–120) as a whole number (`Dns::refused`, `Ds::refused`).
- The complete list read right after it still equals the list the step started from.

A code that says work may go on (115, 201, 268, 400), any other code, and a lost or garbled reply prove no refusal. The
list decides alone then, as it does after any write: the exact change we asked for confirms the step, whatever the reply
said, and anything else stays unconfirmed. DS refusals were not measured; they follow the same rule.

## Search and prices

| Command | Sends | Gives |
| --- | --- | --- |
| [checkRegisterAvailability](https://www.namesilo.com/api-reference/pages?uid=domains/check-register-availability) | `domains`, up to 200 | `available`, `unavailable` and `invalid` lists |
| [checkTransferAvailability](https://www.namesilo.com/api-reference/pages?uid=domains/check-transfer-availability) | `domains`, up to 200 | The same, with a reason |
| [getPrices](https://www.namesilo.com/api-reference/pages?uid=account/get-prices) | nothing (we leave `retail_prices` out) | Registration, transfer and renewal per ending |
| [getAccountBalance](https://www.namesilo.com/api-reference/pages?uid=account/get-account-balance) | nothing | `balance` |
| [listDomains](https://www.namesilo.com/api-reference/pages?uid=domains/list-domains) | `page`, `pageSize`, `skipExpired` | Domains and `pager`. Only for [imports](adoption-preview.md) |

- Every requested name must come back exactly once. In a search of several names, a missing or bad row leaves only that
  name unknown. An unrequested or repeated name makes all of it unknown.
- A missing premium flag is unknown, never "ordinary". The `renew` price in a search is ignored.
- For one name OTE returns a single row under `available.domain`. Only that form is accepted beside a list.
- `listDomains` gives null for an empty account and an object for one domain.
- Price rows with a missing price: see [offers](offer-feeds.md#when-a-price-is-missing).

## Buying

| Command | Sends | Notes |
| --- | --- | --- |
| [registerDomain](https://www.namesilo.com/api-reference/pages?uid=domains/register-domain) | `domain`, `years`, `private`, `auto_renew=0`, `ns1` and on, contact | At least two valid nameservers, or 301. No order number comes back. |
| [renewDomain](https://www.namesilo.com/api-reference/pages?uid=domains/renew-domain) | `domain`, `years`, `auto_renew=0` | See [renewal](#renewal). |
| [transferDomain](https://www.namesilo.com/api-reference/pages?uid=domains/transfer-domain) | `domain`, `auth`, `private`, `auto_renew=0`, `ns`, contact | `auth` is `base64:` plus the encoded code. No years. |
| [checkTransferStatus](https://www.namesilo.com/api-reference/pages?uid=transfers/check-transfer-status) | `domain` | The latest status only: [words](transfers.md#namesilo). |
| [getDomainInfo](https://www.namesilo.com/api-reference/pages?uid=domains/get-domain-info) | `domain` | Dates without a time, `Yes`/`No` flags, nameservers and contact IDs |
| [listOrders](https://www.namesilo.com/api-reference/pages?uid=account/list-orders) | `date_from`, `date_to` | `order_number`, `order_date`, `method`, `total` |
| [orderDetails](https://www.namesilo.com/api-reference/pages?uid=account/order-details) | `order_number` | Lines with `description`, `years_qty`, `price`, `subtotal`, `status` |

- Leaving `auto_renew` out turns it on, so we always send 0. `private` is off when left out. Both are read back: a
  transfer completes only when they are right, and a registration gets a correction.
- No card profile or coupon is ever sent.
- `listOrders` with today as `date_to` leaves out today's orders on OTE, so we ask through the next day. Its time zone,
  delay and completeness on Live are unknown.
- An order line names the domain and action in words. We match the exact name and years, and the action in any case.
- `transferUpdateChangeEPPCode`, `transferUpdateResendAdminEmail` and `transferUpdateResubmitToRegistry` are not built.
- [retrieveAuthCode](https://www.namesilo.com/api-reference/pages?uid=transfers/retrieve-auth-code) emails the
  administrative contact and returns no code.

### Renewal

A normal renewal needs an active domain, 1 to 10 years and at most ten years ahead. The site may also allow [one year in
grace](staff-settings.md#after-expiry). `renewDomain` can restore a domain in redemption, which costs more, so turn on
**Block Restorations** in API Manager. The API can't read that setting.

NameSilo confirmed that a blocked restoration costs nothing. Only a matching `renewDomain` reply with code 210, just
`code` and `detail`, and exactly this detail proves it. Staff can then cancel and refund.

> Domain is in restoration period and account has been configured not to process restorations via the API.

NameSilo recommended `auto_renew=0` here but doesn't document it, so completion also reads that it is off.

## Contacts and .us

| Command | Notes |
| --- | --- |
| [contactAdd](https://www.namesilo.com/api-reference/pages?uid=contact/contact-add) | Needs name, address, city, state, postcode, country, email and phone. A US or CA phone is ten digits without a country code. Gives `contact_id`. |
| [contactList](https://www.namesilo.com/api-reference/pages?uid=contact/contact-list) | `contact_id` or `offset`, 1000 at a time. One ID gives an object, the list gives a list. |
| [contactDomainAssociate](https://www.namesilo.com/api-reference/pages?uid=contact/contact-domain-associate) | At least one role. Queued, and may fail later, so it is read back. |
| [contactUpdate](https://www.namesilo.com/api-reference/pages?uid=contact/contact-update) | Changes every domain on that contact. We never send it. |

- US and Canadian phones go out as ten digits and come back as `NNN-NNN-NNNN`. Only that form with the same digits
  matches. Every other field must be equal. `nickname` and `fax` are ignored.
- A wrong contact can silently become the account's default (302). We check first, and Live needs NameSilo's setting
  that rejects invalid contacts.
- [.us](https://www.namesilo.com/popups/us_abbreviations.php): `usnc` is C11 citizen, C12 resident, C21 US organization,
  C31 foreign business in the US or C32 foreign entity with a US office. `usap` is P1 commercial, P2 nonprofit, P3
  personal, P4 education or P5 government. The customer chooses; we never guess. Both go on the contact and the order,
  and privacy is refused.

## Nameservers, flags, DNS and DS

Each of these is accepted first and read back after. How DNS and DS changes run is in
[record sequences](management-sequence.md).

| Command | Notes |
| --- | --- |
| [changeNameServers](https://www.namesilo.com/api-reference/pages?uid=nameserver/change-nameserver) | `ns1`, `ns2` and up to `ns13`. We send one domain. |
| [listRegisteredNameServers](https://www.namesilo.com/api-reference/pages?uid=nameserver/list-registered-nameservers) | Repeats the `ip` key. `Glue::preserveAddresses` keeps each. |
| [addRegisteredNameServer](https://www.namesilo.com/api-reference/pages?uid=nameserver/add-registered-nameserver) | `new_host` is relative. IPv4 only. |
| [modifyRegisteredNameServer](https://www.namesilo.com/api-reference/pages?uid=nameserver/modify-registered-nameserver) | We send the whole address set. IPv4 only. |
| [deleteRegisteredNameServer](https://www.namesilo.com/api-reference/pages?uid=nameserver/delete-registered-nameserver) | The registry refuses a host in use. |
| [domainLock](https://www.namesilo.com/api-reference/pages?uid=domains/domain-lock), [domainUnlock](https://www.namesilo.com/api-reference/pages?uid=domains/domain-unlock) | 252 and 253 mean already so. |
| [addPrivacy](https://www.namesilo.com/api-reference/pages?uid=privacy/add-privacy), [removePrivacy](https://www.namesilo.com/api-reference/pages?uid=privacy/remove-privacy) | 255 and 256 mean already so. |
| [removeAutoRenewal](https://www.namesilo.com/api-reference/pages?uid=domains/remove-auto-renewal) | We never turn it on. |
| [dnsListRecords](https://www.namesilo.com/api-reference/pages?uid=dns/dns-list-records) | `record_id`, `type`, `host`, `value`, `ttl`, `distance` |
| [dnsAddRecord](https://www.namesilo.com/api-reference/pages?uid=dns/dns-add-record), [dnsUpdateRecord](https://www.namesilo.com/api-reference/pages?uid=dns/dns-update-record) | Both give a **new** `record_id`. TTL from 3600 to 2592000. |
| [dnsDeleteRecord](https://www.namesilo.com/api-reference/pages?uid=dns/dns-delete-record) | Deleting a forwarding record ends the forwarding. |
| [dnsSecListRecords](https://www.namesilo.com/api-reference/pages?uid=dns/dns-seclist-records) | Rows carry `keyTag` and `digestType` on OTE. |
| [dnsSecAddRecord](https://www.namesilo.com/api-reference/pages?uid=dns/dns-secadd-records), [dnsSecDeleteRecord](https://www.namesilo.com/api-reference/pages?uid=dns/dns-secdelete-record) | Four values, no ID. |
