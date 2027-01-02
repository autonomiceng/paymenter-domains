# Prices, sales and staff settings

For changes to **TLDs & pricing**, an account's sales switch, late renewal or how staff settings are saved. Every
setting and its default is in [settings](../settings.md). Where prices come from is in [offer feeds](offer-feeds.md).

| To change | Start at | Test |
| --- | --- | --- |
| How a setting is saved | `StaffSettingsReview`, `StaffSettingsWrites` | `tests/runtime-staff-editors-test.php` |
| New sales and moving TLDs | `Accounts::salesStop`, `SalesMove` | `tests/new-sales-test.php` |
| The price rule and card fee | `Catalogue/Pricing/PricingRules`, `CardFee` | `tests/pricing-test.php` |
| Late renewal | `Registrars/Dispatch/LateRenewal` | `tests/late-renewal-test.php` |

## One save, once

Every save is a review: the dialog takes a ticket bound to the person, account, TLD, action, time and current state. The
write checks it again under lock and saves one encrypted event (up to 64,000 bytes) with it, or neither. The event's
unique key stops a second use, and is kept longer than any ticket. A step that calls the registrar commits its use
before it leaves the transaction.

Lists show the last 50 events. Unreadable older events never block a safe change. Narrowing what is sold needs no
proof. Widening it needs a confirmation and current evidence. Renewal support can't be turned off while domains use it.

## New sales

One switch per account, on by default. Off stops registrations and transfers in, for customers and staff. Renewals,
issued invoices, paid orders, changes and reads go on. **Registrar requests** stops everything, so its reason is shown
first. `Accounts::salesStop` is the one answer and `AccountBindings::requireOfferAccount` the one gate for the shop,
cart and checkout. A send never relies on a page's cached read.

Turning it off deletes no price. The dialog can also move the TLDs to another ready account of the same type
(`SalesMove`). A TLD that account can't register stops. Transfers it can't take yet start once it can. The write plans
the move again under lock, so current prices win over the numbers shown. Moving needs the right to change registrars.

## After expiry

**Late renewal** is one site switch, off by default, and the account needs **Registrar requests** on. The invoice is for
one year, freezes the fresh cost and price with the regular dollar margin, and is never charged automatically. Turning
the switch off closes open late invoices to payment; a paid one keeps its deadline. A lost reply never allows a second
send.

- **NameSilo**: turn on **Block Restorations** in API Manager first. Only `.com` qualifies, until the end of the 25th
  UTC day after expiry. The name must still be ours with the same expiry and the exact grace status before sending. A
  charge that differs from the authorized one alerts staff and stops late renewals on that account.
- **Enom**: the expired list, exact expiry, TLD rules and prices must agree. Live also needs
  [evidence](../settings.md#enom-late-renewal-evidence).
- At the deadline an unpaid invoice closes. Staff use **Cancel and refund** for a paid renewal that never went out or
  got the confirmed [blocked restoration](api-contract.md#renewal) reply.

`GracePeriod` is a cancellation and refund window, never a late renewal window. Redemption is never renewed. NameSilo
doesn't report it, so each expired domain is checked once a day in the registry's data. We have no restore command:
after staff restore a domain at the registrar and a sync shows the later date, **Confirm restore** on the domain page
saves it. An open renewal refuses that. One refunded in full doesn't.

## TLD prices

**Edit prices** on a TLD offers Default pricing or its own rule and shows cost, current and new price for each term.
Saving publishes at once. A registration or transfer below cost is not sold. A renewal below cost is still billed. Both
alert staff. Missing or old costs refuse the save. Issued invoices keep their prices.

**Default pricing** in Domains → Settings holds the one rule and card fee for the business. Saving writes both, then
publishes account by account. The result names an account that failed, and saving again retries it. A disabled account
catches up when it is on. Enom prices change only when staff save. Other accounts also republish after each price sync.
Both dialogs need the publish permission.

## Card fee

It starts at 2.9% + $0.30 per payment and affects only TLDs that use **Markup on cost and card fee**. That rule finds
the smallest price that covers cost, the card fee on that price and the markup, then rounds. It rounds each year before
multiplying. Impossible percentages are refused. "Below cost" always compares with the registrar's cost alone.

## TLDs & pricing

Costs, profit and the CSV need the costs permission. Terms over one year show only saved prices, never an invented one.
Gray one-year prices are estimates and stay out of the CSV. Profit counts the fixed card fee once per term and is an
estimate: foreign cards, refunds and shared payments differ. A failed publication can leave a price on an earlier rule.
A renewal bills the published price (`PriceCatalogue::renewal`), so a markup alone doesn't tell its margin.

Turning a TLD on again keeps its transfer choice and longest term. Before you turn off or delete the nameserver
template used for new domains, choose another under **Default nameservers**.
