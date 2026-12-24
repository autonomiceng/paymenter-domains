# NameSilo provider facts

Confirmed with provider support, 2026-10.

Read this page before changing Enom or NameSilo behavior. It holds what NameSilo confirmed, where the two
registrars differ, and the live checks with no recorded result. Commands and fields are in the
[API contract](api-contract.md); Enom reads and prices are in the [Enom driver](enom-driver.md).

| Fact | Design consequence | Where enforced / remaining acceptance |
| --- | --- | --- |
| Sandbox is API-only OTE at `https://ote.namesilo.com`, with the same API reference and `/api/{command}` paths. Registry OTE availability differs from live availability; registered names become unavailable to other sandbox users. Use .com/.net for consistent results. OTE nameserver changes accept only NS1–NS8.NAMESILO.COM; this does not limit live, where customers choose their own nameservers. There is no sandbox request limit, but access is blocked during .com/.net drop-catch windows. Transactions without a payment id use test account funds. OTE `/apibatch` refuses 12 contact, privacy, DNS and DS commands with code 107 (probed 2026-12-16). | Isolate test credentials and funds; choose synthetic .com/.net cases and allowed nameservers outside blocked windows. A sandbox purchase changes shared OTE state. Background OTE work sends those 12 commands to `/api`; Live keeps `/apibatch` for all of them. | Fixed origin: [Environment](../../Domains/Registrars/NameSilo/Api/Environment.php). Routing: `Environment::route`. OTE contract writes send only NS1/NS2.NAMESILO.COM ([GuardedTransport](../../tests/contract/GuardedTransport.php)). |
| Customer-initiated `/api` work permits one active request per second. Scheduled/background `/apibatch` work permits 2–4 active requests. No failed-request suspension threshold is published. | Keep origin explicit, space interactive starts by at least one second and use the conservative batch concurrency of two. The transport never retries a failed request, and an uncertain purchase is never sent again. One recovery step may send again: a paid order whose `contactAdd` got no answer reads the account's profiles a day later and creates one only when none matches ([ContactStepRetries](../../Domains/Registration/Execution/ContactStepRetries.php)). | [AccountReadBudget](../../Domains/Registrars/Accounts/AccountReadBudget.php), [transport](../../Domains/Registrars/NameSilo/Api/CurlTransport.php) and [installed limiter gates](observation.md). The local 60-wire/minute ceiling remains even in OTE; the absence of a sandbox limit does not remove it. |
| After a registration, renewal or transfer timeout, inspect domain status and `listOrders`/`orderDetails` before considering any retry. There is no idempotency key or maximum-price parameter. | Preserve the original attempt and uncertain outcome; reconcile read-only. Status or expiry alone cannot prove a charge. A fresh quote cannot cap the final provider charge. | [Correlation](../../Domains/Registrars/NameSilo/Correlation.php), [operation reconciliation](../../Domains/Operations/Reconciliation/OperationReconciliation.php), [renewal completion](../../Domains/Renewal/Execution/RenewalCompletion.php) and [transfer completion gates](transfers.md). No automatic purchase replay. |
| Failed-transfer recovery with `transferUpdateChangeEPPCode` or `transferUpdateResubmitToRegistry` depends on the current status and failure reason. Registrar transfer refunds require manual provider support action. | Recovery needs an explicit evidence-based decision; never resume or request a provider refund automatically. Local definitely-unsent account credit is a separate financial disposition. | [Transfer recovery and sent-rejection rules](transfers.md). Recovery commands are not implemented; sent failures retain financial uncertainty and cannot use the local unsent-credit path. |
| Always send `auto_renew=0`. Account auto-replenishment is a separate setting. Live activation requires evidence that it is off. | Explicit purchase flags plus owned readback protect local renewal authority; disabling domain auto-renew does not disable account replenishment. | [PurchaseMapping](../../Domains/Registrars/NameSilo/Api/PurchaseMapping.php) and [registration readback](../../Domains/Registrars/NameSilo/Registration.php). The admitted [RenewalWriter](../../Domains/Registrars/Dispatch/RenewalWriter.php) sends the off flag per support’s 2026-10-18 recommendation; the public renewal reference does not list it. [RenewalCompletion](../../Domains/Renewal/Execution/RenewalCompletion.php) requires fresh off readback alongside charge/expiry proof. Account replenishment is an operator setting, not an API control here. |
| Registered nameservers (glue) support IPv4 only. | Refuse IPv6 glue; DNS AAAA support cannot enable it. | [Management](../../Domains/Registrars/NameSilo/Management.php) supports IPv4 glue add, update and delete; [Glue](../../Domains/Registrars/NameSilo/Glue.php) refuses IPv6 before a write. A host with several addresses comes back without its name (recorded 2026-12-22), so new input takes one. The [management regression](../../tests/management-namesilo-test.php) rejects IPv6 add/update without a write. |

## Where NameSilo and Enom differ

| Area | Enom | NameSilo |
| --- | --- | --- |
| Account identity | UID and token prove the account ([Accounts](../../Domains/Registrars/Enom/Accounts)). | A key proves access, not which account it opens. Enrollment is [local](local-account-binding.md). |
| Purchase reply | A registration or renewal reply can carry the order number; without one the charge is found in order history. A transfer reply carries a transfer reference, never the order number, so its charge is always found there. | No reply carries an order number. The charge is found in [order history](../../Domains/Registrars/NameSilo/Correlation.php). |
| Late renewal | The site switch starts off. Live also needs [account evidence](../../Domains/Registrars/Enom/Accounts/EnomLateRenewal.php). | The same switch allows one year for a standard `.com` through the 25th UTC day after expiry. [The driver](../../Domains/Registrars/NameSilo/Driver.php) checks for `Expired (grace period)` in `getDomainInfo` at billing and immediately before sending. Turn on **Block Restorations** in API Manager. [The exact refusal](api-contract.md#search-lifecycle-and-evidence) proves no charge. |
| Restore fee | The saved price of the TLD, which the price sync fills from `resellerpricergp` ([OfferFeed](../../Domains/Registrars/Enom/OfferFeed.php)). Without one, the account's amount, 250.00 unless staff change it ([RestoreCost](../../Domains/Catalogue/Pricing/RestoreCost.php)). The renewal comes on top. | No price in the API. Support gave fixed prices on 2026-12-22, each with one year of renewal ([Driver](../../Domains/Registrars/NameSilo/Driver.php)). |
| Imported domains | Renew through Paymenter: the renewal read says whether a name is premium. | No reply says whether a name already in the account is premium, so staff must confirm standard pricing before the first annual renewal ([AdoptionRenewalEligibility](../../Domains/Holding/Adoption/AdoptionRenewalEligibility.php)). |
| Nameservers | 2 to 12, or a reset to Enom's own DNS. | 2 to 13 and no reset. A registration or transfer sends explicit hosts outside the new domain; a renewal sends none. |
| Nameservers on transfer in | Kept from the current registrar. | Without them, [NameSilo sets its own](https://www.namesilo.com/api-reference/pages?uid=domains/transfer-domain), so we send the list the registry gives, read just before the send ([TransferNameservers](../../Domains/Transfer/Input/TransferNameservers.php)). |
| DNS records | One save replaces the whole list. Edits URL, FRAME, MXE and SRV too. | One write per record, in a [sequence](management-sequence.md). Writes A, AAAA, CNAME, MX, TXT and SRV. |
| CAA records | Not in the API's record types. One CAA record leaves the whole DNS list unread ([CaaRecords](../../Domains/Registrars/Enom/CaaRecords.php)). | Edit flags 0 and 128 with tags issue, issuewild and iodef. Other CAA records stay read-only. |
| Web forwarding | URL and FRAME are DNS record types. | No such record type: `domainForward` forwards the whole domain. We don't send it. |
| Email forwarding | In the API, not built. | In the API, not built. |
| DNSSEC DS | Add and delete. Algorithms 3, 5, 7, 8, 10, 12, 13 and 14, digest types 1 and 2. | Add and delete ([DS records](namesilo-ds-primitives.md)). Also algorithms 15 and 16 and digest type 4 (OTE `.com`). Rows carry `keyTag` and `digestType`, not the documented `key_tag` and `digest_type`; without records the reply has no list (OTE, 2026-12-22). |
| Child nameservers | Add, update and delete, with one IPv4 or IPv6 address per host. No provider list. | IPv4 only, 1 to 13 addresses. The provider lists hosts. We send the whole address set on each update and require the same set back; that a Live update replaces the old set is unproven (below). |
| WHOIS privacy | Paid at the provider; the installed runtime accepts no privacy writes. | Free to turn on or off. NameSilo refuses it for `.us`, `.in`, `.tickets` and `.ca` ([WHOIS privacy](https://www.namesilo.com/support/v2/articles/domain-manager/whois-privacy)), and its WHMCS module also skips `.nl`, `.eu`, `.uk` and `.at`; our code blocks only `.us`. No page offers it at either registrar today (`PrivacyVisibility::SHOWN`). |
| Auth code | Emailed to the registrant. | Emailed to the administrative contact. Neither registrar's code is ever shown. |
| Contact edits | One request updates the domain's roles. | Two operations: create a new profile, then attach it. Attaching can fail later, so completion needs readback. `contactUpdate` is never used because it changes every domain on that profile. `.us` contacts cannot be edited. |
| `.us` details | Extended attributes on the order. | `usnc` and `usap` on both the new profile and the purchase. |
| Registrant email check | `RAA_GetInfo` on refresh, including the suspension deadline when supplied. | `getDomainInfo` returns `email_verification_required`. Only Yes with privacy off needs action. Contact edits remain open during contact suspensions. |
| Closed endings | The same at both: `.ai` (two-year minimum), and `.ca` and `.eu`, whose registry details are not mapped ([RegistryInputs](../../Domains/Registration/Checkout/RegistryInputs.php)). Transfers are also closed for `.uk`, `.de` and endings below `.us`, such as `.ca.us` ([Offers](../../Domains/Registrars/Dispatch/Offers.php)). | As at Enom. |
| Multi-year price | The annual rate of the term's bracket (1, 2–4, 5–9 or 10 years) times the years ([offer feeds](offer-feeds.md)). | Our estimate. Registration: the first year at the registration rate, later years at the renewal rate. Renewal: the renewal rate for every year. NameSilo gives no quote for the whole term and takes no maximum price; we check the estimate before sending. |

At both registrars a reply alone never settles a charge or completes a purchase. The rules for that live in
[ReconciliationEvidence](../../Domains/Operations/Reconciliation/ReconciliationEvidence.php) `completion()`: one accepted
charge for the original attempt and the owned domain's full term, with more checks for [transfers](transfers.md).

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
- Whether `.us` details on the purchase are honored alongside `contact_id`, and what a foreign entity (`C31`, `C32`) must
  also supply. We send NameSilo only `usnc` and `usap`; Enom also gets a country.
- Premium names: availability, exact-term cost and renewal. They stay unsold.
- How many failed requests suspend an account.

Enom:

- Live order history: visibility delay and bill time zone.
- A Live grace renewal and its order wording.
- A completed TEST or Live inbound transfer and its final status wording.
