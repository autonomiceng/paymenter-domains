# Offer feeds

`Registrars/Enom/OfferFeed` and `Registrars/NameSilo/OfferFeed` implement `Catalogue/PricedFeed`; `priceReads()`
supplies the bounded physical read count without registrar branching.
The shared account worker invokes them through the checked catalogue routing.

Enom reads the suffix list and four reseller price brackets. The
[Enom API command catalog](https://cp.enom.com/download/APICommandCatalogEnom.pdf#page=474)
describes `PE_GetRetailPricing`, including registration and renewal rates. Years 1, 2, 5 and 10
supply annual rates for terms 1, 2–4, 5–9 and 10 respectively. Each enabled action uses its own
rate times the selected years. Transfer uses the annual bracket only. Retail fields are ignored.
The same bracket's `resellerpricergp` is saved as the TLD's `restore` cost. No offer sells from it; [RestoreCost](../../Domains/Catalogue/Pricing/RestoreCost.php) turns it into the restore fee.
NameSilo's API gives no restore price, so its driver holds the costs NameSilo support gave. A shown restore fee always
includes one year of renewal: NameSilo's costs include it, and Enom's fee adds the TLD's renewal price.
Explicit non-USD currency, a failed bucket or a failed list read invalidates the run.
Absent currency follows the Enom USD convention.

After a successful account read, an omitted ending, missing term, zero amount or disabled flag
withdraws the affected prices. A failed read leaves the last complete list intact. Only positive
enabled prices supply renewal and transfer terms. The writer
combines those terms with the separately observed registration limits, registry requirements,
nameservers and renewal mode. Only Enom metadata reads refresh their 30-day age.

NameSilo TEST and Live use one account [getPrices](https://www.namesilo.com/api-reference/pages?uid=account/get-prices)
read without the retail flag. Its age applies to both prices and facts. A [quarantined row](catalogue.md)
withdraws every term. [Registration](https://www.namesilo.com/api-reference/pages?uid=domains/register-domain)
and [renewal](https://www.namesilo.com/api-reference/pages?uid=domains/renew-domain) accept 1–10 years.
[Transfer](https://www.namesilo.com/api-reference/pages?uid=domains/transfer-domain) has no years parameter
and the catalogue offers one year. NameSilo describes [first-year promotions](https://www.namesilo.com/discounts-and-promotions)
and [subsequent years at renewal rates](https://www.namesilo.com/blog/en/discount-program/why-com-prices-went-up-in-2026-and-how-to-pay-less).
We estimate a registration at the registration rate plus the renewal rate for each later year,
and a renewal at its annual rate times years. The API gives no binding prepaid term quote.
Checkout and the final cost check use the same calculation with current account prices.

[NameSilo contact requirements](https://www.namesilo.com/api-reference/pages?uid=contact/contact-add)
keep .ca and .eu closed. For .us, checkout freezes the nexus and purpose per registration or transfer.
NameSilo gets both on the new profile and purchase. A mismatched profile blocks purchase.
[NameSilo transfers](https://www.namesilo.com/api-reference/pages?uid=domains/transfer-domain)
require the same choices as registrations. Enom [registration attributes](https://cp.enom.com/download/APICommandCatalogEnom.pdf#page=268)
include the country for [C31 and C32](https://www.cdn.neustar/resources/ebooks/policies/usTLD_Nexus_Codes.pdf#page=2).
When Enom leaves the country options empty, checkout uses Paymenter's countries except the US.
[TP_CreateOrder](https://cp.enom.com/download/APICommandCatalogEnom.pdf#page=754) uses new contacts
(`UseContacts=0`) and the same extended attributes for .us. Neither renewal sends these attributes.

Checkout groups [Google's secure TLDs](https://support.enom.com/support/solutions/articles/201000065382-google-registry-domain-policies)
and [.day](https://www.registry.google/policies/registration/day/) in one HTTPS notice before payment.
[.new](https://www.registry.google/policies/registration/new/) and [.channel](https://www.registry.google/policies/registration/channel/)
also have use restrictions. The theme must show `domains::cart-notice` above the items,
or pass it `['registry' => false]` and show `domains::cart-registry` before the order button,
and submit the `domains::checkout-contact` form. Place order sends the current contact and each
domain's registry choices directly to checkout. Field guidance does not save anything. Checkout validates
the whole contact again and updates account details only with separate consent on a successful order.
An empty schema sends no extra fields. Enom can also specify a single required `<tld>_agree`
field with one affirmative option and no dependencies. Registration and transfer replay the exact
option frozen at checkout. Other schemas stay closed. Renewals send no acknowledgement.

NameSilo registrations always
send [nameservers](https://www.namesilo.com/api-reference/pages?uid=domains/register-domain).
NameSilo documents [manual renewal](https://www.namesilo.com/support/v2/articles/domain-manager/renewing-domains)
and lists no automatic-only exception in that guidance.

[NameSilo](https://www.namesilo.com/blog/en/domain-names/what-happens-to-io-domains-the-chagos-agreement-and-your-options)
and [Enom](https://support.enom.com/support/solutions/articles/201000107528--ai-domain-policies)
require at least two years for .ai registration and renewal. The scheduler
bills one year at a time. Both catalogues therefore exclude .ai, including its subdomains,
and billing skips those holdings.

The site rule `price_age_hours` (**Domains → Settings**, **Maximum age of synced prices (hours)**, default 48,
range 24–168) covers every account. No environment override exists. `Catalogue/CatalogueFreshness` reads it; feeds and normalized bulk-price checks apply
the same policy to the original observation time. Enom metadata retains its independent lifetime.
The account feed remains daily, leaving room for one missed run at the default age. A failed feed retries after
2, 10, 60 and then 360 minutes (`Catalogue/Feed/FeedTurn::backoff`); a feed of more than 5,000 endings, or whose stored list
with withdrawals passes 8 MiB, is refused (`FeedTurn`). Staff can request an earlier retry with Sync.
The next price read starts no sooner than one minute after the previous attempt and still requires
registrar capacity. A request during a price read or while its saved list drains starts no second read.
Staff can record selling intent while metadata is unknown or expired; the offer stays closed.
Selected, enabled staff sales request facts after a staff edit and when the bounded account
rotation finds unknown/expired metadata. Discovery alone never queues the whole catalogue.
Turning sales off stops those automatic facts reads; original send caps and read-group budgets stay.
Native price rows survive unavailable offers; the evaluator and admission still refuse purchases.

Registration and one-year transfer checkout automatically re-quote stale daily prices for the
exact name, action, term and selected account. Customer reads use public catalogue authority;
price observation ages decide which acquisition/annual renewal costs need a fresh quote. `AcquisitionOffers` applies the current staff pricing rule and rechecks the
ordinary sale guards with temporary order evidence; neither daily nor native list prices change.
An unchanged total continues on the same click. A changed total uses the cart review
notice and next-click confirmation. Unreadable, below-cost and over-ceiling quotes stay blocked.
Pending invoices recheck expired order quotes without changing frozen amounts or cost ceilings.

The account worker (`Catalogue/Feed/OfferWork`) owns queue start/generation, policy selection, daily allowance/headroom and context construction.
`AccountReadBudget::reserve` atomically reserves a complete local group with one shared account
lease; `FeedReadBudget` uses its slots without counting again and releases the lease in `finish()`.
Choose the provider's background restriction via `restricted()`; pass any additional limiter
for per-wire policy. Keep the transport daily/spend reservations and account/key checks intact.
After a price read the worker saves the whole list before publishing any price. It publishes
sold endings and those with their own pricing first, within the shared sweep deadline, saving its progress
every ten seconds. Later turns resume the saved list without a second registrar read.
A selling default changes publication only where it changes the actions, registration term
or cost limit of a selected offer. An unreadable or missing prior revision still needs publication.
Each account turn reads due sale facts in order until the sweep deadline or the account allowance runs out.
Reserve each ending's complete group before starting it. An ending that could not start stays due.
Use a context budget of `priceReads()` and deadline no later than the group lease (calls * 25 + 5
seconds, minimum 30). Always call `finish()` in `finally`; failed/unused attempts stay charged.

`FeedRun::prices` buffers all commands and calls the queue's binding/generation guard before and
after reads. An older overlapping run or rebound account must throw and expose no observations.
This is not persistence authority: the writer repeats that guard with revision/binding checks under
the writer's locks, then applies only newer observations. The account worker records withdrawals for missing terms
before it queues the complete feed. Partial updates leave unrelated terms alone.
