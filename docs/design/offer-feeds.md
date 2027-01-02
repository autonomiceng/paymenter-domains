# Offers and price feeds

For changes to what is for sale, at which cost and for how many years. Pricing rules and the staff pages are in
[prices and sales](staff-settings.md#tld-prices), timings in [settings](../settings.md#price-reads).

| To change | Start at | Test |
| --- | --- | --- |
| What a registrar's price list gives | `OfferFeed` in each registrar's folder | `tests/offer-feed-test.php` |
| The account's turn, retries and saves | `Catalogue/Feed/OfferWork`, `FeedTurn` | `tests/offer-feed-test.php` |
| Writing costs and publishing | `OfferMutation`, `PriceWriter` | `tests/offer-feed-test.php` |
| Registry questions at checkout | `Registration/Checkout/RegistryInputs` | `tests/order-contact-form-test.php` |
| The quote in the cart and at checkout | `AcquisitionOffers` | `tests/storefront-transfer-test.php` |

## Costs

**Enom** gives the suffix list and four reseller brackets
([`PE_GetRetailPricing`](https://cp.enom.com/download/APICommandCatalogEnom.pdf#page=474)). Years 1, 2, 5 and 10 supply
the yearly rate for terms of 1, 2 to 4, 5 to 9 and 10 years. A term costs its rate times its years. Transfers use the
one-year bracket. Retail fields are ignored. A missing currency means USD; another one fails the run.

**NameSilo** gives one account list ([`getPrices`](https://www.namesilo.com/api-reference/pages?uid=account/get-prices))
without the retail flag, for TEST and Live. Registrations and renewals run 1 to 10 years, transfers one. First-year
[promotions](https://www.namesilo.com/discounts-and-promotions) don't last, so we estimate a registration as one
registration year plus renewal years. The API gives no binding quote for a term, and the last cost check uses the same
sum with current prices.

**Restore.** Enom's `resellerpricergp` is saved as the `restore` cost. NameSilo's API has no restore price, so its
driver holds the costs its support gave. Nothing is sold from either: `RestoreCost` turns it into the fee, which always
includes one year of renewal.

**Our prices.** Registration retail is the first year plus yearly renewal retail for each later year, each rounded
before adding. `php artisan domains:price-match --json` lists eligible terms and mismatches with native prices, and
repairs nothing. A mismatched term stays hidden.

## When a price is missing

- After a successful read, a missing ending or term, a zero price or a disabled flag withdraws that price. A failed read
  keeps the last complete list.
- NameSilo's row needs all three prices. One bad price makes every cost of that ending unknown, and the others go on. A
  bad ending name, or no usable row at all, refuses the whole list. Unknown is never stored as zero or as "no price".
- Staff see **Cost missing**. The ending is not sold. A domain that renews there keeps its renewal price and raises an
  `unknown_cost` alert. Issued invoices don't change. The next good row brings the ending back.
- Only a newer reading replaces a saved one. Native price rows stay, but checkout refuses them.

## Registry rules

- `.us` asks for nexus and purpose at checkout, for transfers too. NameSilo gets both on the new contact and the order.
  Enom gets them as extended attributes, with a country for C31 and C32. Renewals send none.
- An Enom registry may ask one required agreement (`<tld>_agree`) with one answer. Checkout freezes that answer and
  sends it unchanged. Any other question keeps the ending closed.
- `.ca` and `.eu` are closed until we can collect their details. `.ai` is closed because it needs two years and we bill
  one.
- [Google's secure
  endings](https://support.enom.com/support/solutions/articles/201000065382-google-registry-domain-policies) and
  [.day](https://www.registry.google/policies/registration/day/) share one HTTPS notice before payment.
  [.new](https://www.registry.google/policies/registration/new/) and
  [.channel](https://www.registry.google/policies/registration/channel/) have rules on use.
- A theme must show `domains::cart-notice` above the items, or pass it `['registry' => false]` and show
  `domains::cart-registry` before the order button. It must submit the `domains::checkout-contact` form.
- NameSilo registrations always name nameservers.

## In the cart and at checkout

A stale daily price is quoted again for the exact name, action, term and account. The same total continues on the same
click. A changed one shows the cart notice and needs a new click. An unreadable, below-cost or too high quote stays
blocked. An unpaid invoice checks an expired quote again without changing its amount or cost limit.

The order's contact changes the customer's account details only when the customer asks for it
(`OrderContact::saveRequested`). A cart that belongs to another signed-in customer is never reused.

## The account's turn

- A price read saves the whole list first. Sold endings and those with their own price are published before the rest,
  within the shared deadline, and later turns go on from the saved list.
- A list over 5,000 endings, or a stored list over 8 MiB, is refused.
- Facts of an ending (terms, registry questions) are read only for what staff sell. Enom's stay good for 30 days.
- Each ending's calls are reserved as a group of `priceReads()` before it starts. Always call `finish()`. Unused and
  failed calls stay counted.
- `FeedRun::prices` checks the account and generation before and after each read, and the writer checks them again under
  its locks. A rebound account or an older overlapping run saves nothing.
