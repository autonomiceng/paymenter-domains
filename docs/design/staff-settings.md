# Staff settings reads and one-use reviews

TLD list cells share one server-only facts snapshot per TLD during the table render.
Fresh staff grants are resolved once for that render; neither grants nor snapshots are
Livewire properties or write authority. Price validation reuses the same pure evidence
validator as fresh catalogue reads. Writes still reload and lock current evidence.

The first audit event of a reviewed action has a unique identity derived from its random
128-bit ticket key. The account/server mutex serializes claims. A local failure rolls back
the event and write together. I/O request phases commit consumption before leaving the
transaction; only the same verified review instance can perform its in-flight recheck.
Tickets bind actor, account, TLD, action, expiry and current state. Reinstallation retains
the events; retention outlasts every ticket. No legacy schema conversion runs.

Each review appends one encrypted event (at most 64,000 bytes) to `domains_events`.
Its subject and kind index separates the staff, catalogue and reminder history windows
from native settings, which upstream loads in full. Replay lookups use the unique
notice key and do not depend on the recent window or retained payload.
Stamps and non-audit settings locks exclude legacy audit setting keys in SQL.
Recent history displays at most 50 records per staff or catalogue window. TLD
filtering applies within the account window; older events remain retained according
to the retention policy. Corrupt current history is unreadable; corrupt older
events cannot block a safe change or force a full-history scan.

Narrowing terms or pausing existing sale flags requires no catalogue acceptance proof.
Widening bounds and restoring withdrawn sales still require explicit confirmation and
current acceptance/import evidence. Disabling renewal support remains forbidden while
retained holders depend on it.

## New sales

**New sales** is one switch per account, on by default (`domains_accounts.sales_enabled`).
Off stops registrations and transfers in for customers and staff. Renewals, invoices already
issued, paid orders, DNS, nameservers, contacts and reads go on. **Registrar requests** stops
everything, so its reason comes first. `Accounts::salesStop` is the one answer, and
`AccountBindings::requireOfferAccount` the one gate that asks it for the shop, cart and checkout.

Turning it off deletes no price or terms: a TLD that still points at the account says why it is
not for sale. Turning it on counts the TLDs set to sell here, not what customers can buy.

The turn-off dialog also offers the move to another account of the same type that is connected,
sends requests and takes new sales. `SalesMove` plans it: a TLD moves with what it sells now when
the other account is ready to register it, and stops otherwise. Transfers that account can't take
yet move with it and start there once it can; the dialog and History count them. "At a new price"
compares only what customers could buy here. The write makes the plan again under its locks, in
one transaction with the switch, so the current prices win over the dialog's counts. Both accounts
get one History entry. Moving needs the right to change registrars; the switch alone needs the
Registrar requests right.

## After expiry

**Late renewal** is one site switch, off by default. Each account also needs **Registrar requests** on.
While the switch is off, an open late invoice can't be paid; a paid one keeps its deadline.
A one-year invoice freezes the fresh registrar cost, the price with the regular dollar margin,
and the deadline. Late invoices have no automatic card charge. A lost reply never authorizes a second send.

At NameSilo, turn on **Block Restorations** in API Manager first. Only standard `.com` domains
qualify. The [expiration schedule](https://www.namesilo.com/support/v2/articles/policies/expiration-process)
varies by ending. The last eligible day is 25 days after expiry, through the end of that UTC day.
The account must still own the name with the same expiry and exact grace status before sending.
At the deadline an unpaid invoice closes. Staff use **Cancel and refund** for a paid renewal
that never went out or received the confirmed blocked restoration reply. A charge different from
the authorized price alerts staff and stops further late renewals on that account.

At Enom, the expired list, exact expiry, TLD lifecycle and matching prices must agree.
Live also requires normal activation and dated account evidence. See the release runbook.

Rows left by older versions under `domains_lifecycle.<tld>` are ignored. Their
audit history still shows on the TLD page as "Grace and redemption changed".
Cancellation/refund GracePeriod is never a post-expiry renewal window. The reader
uses fresh GetTLDDetails Renewal DeleteDay only with supported reactivation flags;
its expiry offset and fee semantics require confirmation before Live enablement.
`RGP` and `Extended RGP` remain distinct redemption states for support. Neither
ordinary nor late renewal admits them. NameSilo reports no redemption, so the scheduled
sweep reads the registry's status once a day for each expired domain, unless a late
invoice still waits for payment. These reads follow every bill and correction, share 20
seconds and stop at the first failed one.
There is no restore writer. After staff restore a domain at the registrar and sync shows
the later date, **Confirm restore** beside the expiry on the domain page moves the
confirmed expiry. An open renewal refuses it. A renewal refunded in full does not.

## TLD prices

**Edit prices** is the blue button at the top of the TLD page. Its **More** menu holds **Change registrar**,
**Open in TLDs & pricing**, where terms are bulk edited, and **Restore sales** when a sale is turned off. **Edit prices**
offers Default pricing or prices for that TLD only, shows the formula in words

and previews register, renew and transfer for each sold term (cost, current price,
price after saving, below-cost rows flagged). Saving publishes at once through the
same publish path and price revisions: below-cost registration and transfer terms
are held, below-cost renewals are still billed, both alert staff, and issued invoices
keep their prices. Missing or stale costs refuse the save and change nothing.

**Default pricing** is in Domains > Settings. It holds the one default rule and card fee for the whole business. Saving writes
both in one transaction, then publishes account by account, each on its own: the result
names any account that failed and saving again republishes it. TLDs already on the rule
stay as they are. A disabled account reads the same rule, so publish skips it, the dialog
says so, and its prices catch up once it is back on. The review, stamp and history use
`StaffSettingsReview::ALL_ACCOUNTS`, and every account's history records the save. Enom catalogue accounts, TEST and live, publish only when staff save; other
accounts also republish in the background after each price sync. Choosing the account
default in **Edit prices** runs the `remove_override` review; the `publish` review
stays server-side with no button. Because saving publishes, both dialogs also need the
publish permission.

## Card fee and saved prices

**Card fee** is part of Default pricing, one for the whole business. It starts at 2.9% + $0.30
per payment. Saving needs the default rule, card-fee and publish permissions and keeps an
audit row on every account.
Only TLDs using **Markup on cost and card fee** get new prices after a fee
change; other rules and published prices stay unchanged. Failed publications are named.

The fee mode finds the smallest cent price covering `(cost + card fee on that price)`
plus the markup, then rounds up as selected. It rounds each year's price before
multiplying by the years. Impossible percentages and overflow refuse the change.
Below-cost sales rules still compare with registrar cost alone.

**TLDs & pricing** shows costs, the years choice, the pricing panel and the CSV only with
the costs permission; without it staff get the page without them. Past 1-year Register
it shows saved exact-term prices, never a recalculated or invented multi-year price,
with registrar costs and estimated profit after the account's current card fee. Gray
1-year Register prices are estimates and stay out of the CSV. The fixed fee counts once
per chosen term. Each TLD shows Default or Custom pricing in the Pricing column. The Show
filter and CSV use the same matrix. All accounts is view only. `/price-list` redirects here. Loss after fees is a separate flag from
below registrar cost. The explanation names the current rule;
a missed publication can leave a saved price on an earlier rule. Issued invoices never
change. These are estimates: international cards, refunds and shared payments differ.

## Registrar costs and renewal margin

Regular renewal uses published annual net retail from `PriceCatalogue::renewal`
through `HolderPricing` and `NativeDomainGuard::quote`. Publication can use
percentage markup, amount markup or fixed retail, including configured rounding.
Issued invoices retain their own prices. A configured markup alone therefore does
not describe the actual published renewal margin.
