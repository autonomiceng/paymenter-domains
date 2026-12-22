# NameSilo adapter

`Driver` is a neutral reader over the bounded read-only client. Construct it through `AccountBindings::reader`.
NameSilo does not prove which account a key opens, so accounts use
[local enrollment](../../../docs/design/local-account-binding.md). Purchases, renewals and changes go through the
[admitted transport](../../../docs/design/namesilo-admitted-transport.md). Read the
[NameSilo facts](../../../docs/design/namesilo-provider-facts.md) before changing behavior.

`acceptedAnnualActions` defaults empty. Each enabled action requires independent account USD/
annual rate acceptance. `getPrices` omits `retail_prices` and hypothetical quantity discounts.
The [account feed](../../../docs/design/offer-feeds.md) and the driver use the same term totals.
The order-price boundary checks binding, action, term, currency, units,
observation dates and the destination TLD before using the exact amount. Unknown cost throws; it never
constructs a null withdrawal. PriceCatalogue alone creates revisioned PriceSnapshots.
The quote lifetime is a local freshness horizon, not provider validity. Unsupported/unverified reads are definitely unsent read
refusals, never evidence rejecting a historical purchase.

Each wire read claims the shared budget and shortens the transport timeout to the deadline.
The additive DeadlineTransport interface leaves standalone read calls intact and gives neutral
reads a mandatory bounded transport. PurchaseMapping still cannot reach either path.

Domain expiry keeps date-only precision with no timezone. Missing premium stays null. Account-
scoped domain info observes ownership but does not prove which purchase executed. No domain or
purchase order ID is invented. Ordinary renewal assessment requires exact `Active`, a date-only
expiry at least two UTC calendar days ahead and a current quote for the selected term. Grace,
restoration and near-expiry dates remain unknown. The engine additionally requires this holding's
unique completed registration with actual charge and retained nonpremium admission proof;
provider renewal reads do not claim premium=false.

Reconciliation returns only unresolved candidates: at most a seven-day attempt window padded by one UTC day on either end
for the unknown provider timezone, 20 order headers, 200 candidates and the shared per-wire budget. Strict synthetic description patterns
`<name> - registration|renewal|transfer` and exact years are recognized, not arbitrary prose.
Naive timestamps have no DateEvidence; a date-only value retains date precision. A Processed
line subtotal is a candidate amount, never the whole order total or confirmed actual charge;
credited/unknown-status lines have unknown charge. History may lag, be incomplete, or have unknown
timezone. Zero, one, many or truncated searches all remain unknown with no replay/refund authority.

Source scenarios: existing `tests/api-test.php` and synthetic-success.json cover the wire shapes
and absent purchase IDs; namesilo-read-test.php covers neutral facts/bounds/precision/uncertainty;
namesilo-pricing-test.php covers native binding and pricing persistence. Enom 0.5 frozen reference
is `444f31ce0bfd07216e5200544bffe863119d0e7d`.

Offline tests establish no provider acceptance.

Before a paid registration, transfer or renewal, the account must still be enabled, bound as the request expects and
configured; otherwise the funded request is held before any paid call. Availability and pricing reads do not use this check.

Import domain lists NameSilo accounts. Their import reader reads through the deployment's admitted read runtime with
the shared clock and read limiter, so the shared preview and commit rechecks apply.

`Management` is the runtime's one management class: nameservers, contacts, flags, glue, DNS records and DS records.
DNS records change as a sequence of one-record writes, each confirmed against a fresh complete list. DS changes stay
off until reviewed registry facts allow a suffix. Refresh reads DNS and DS records through `ObservationReader`.
