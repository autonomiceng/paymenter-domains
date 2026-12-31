# What people can do

One line per thing a person can do here, or a rule they rely on. It says what, never how it looks or its exact words.
A rework of a page keeps every line, or records the owner's yes under [Approved changes](#approved-changes).

Each id stands in a test: the message of the assertion that tries the feature starts with `dns.add: `. A line that no
test tries ends in `(no test yet)`. `scripts/feature_list.py` refuses a lost, reworded or unknown line or check.

## Search, cart and transfer

- shop.search: Search for a name and learn whether it can be registered.
- shop.other-tlds: See the same name under other TLDs, with a typed one first.
- shop.another-name: When a name is taken and nothing else is free, go straight back to the field and type another.
- shop.years: See the total price for each number of years on sale.
- shop.other-years: Choose the years of each other name found, and put it in the cart.
- shop.renewal-price: See the yearly renewal price when it differs from the first year.
- shop.order: Put an available name in the cart for the years chosen.
- shop.keep-searching: Put several names in the cart without leaving the search.
- shop.remove: Take a name out of the cart from the search.
- shop.changed-price: Nothing goes in the cart at a price other than the one shown.
- shop.owned: Go to a domain already in the account from its search result.
- shop.retry: Check one name again when its check did not finish.
- shop.replace: Swap a domain in the cart for another name, in its place.
- shop.replace-years: The number of years the old name had is offered first, when the new name has it.
- shop.replace-other-years: Choose another number of years for the new name.
- shop.price-list: See the prices of every TLD on sale.
- shop.guest: Search, transfer and read prices without an account.
- cart.open: Open a cart without waiting for a registrar, however many domains it holds.
- cart.years: Change the number of years of a domain in the cart.
- cart.price-change: See the old and the new price when a price in the cart changed.
- cart.contact: The owner's details start from the account's.
- cart.contact-saved: Changed details are saved to the account only when the customer asks.
- cart.registry-questions: Answer the extra questions a registry asks, such as those for .us.
- transfer.check: Check a domain registered elsewhere and see what its transfer costs and adds.
- transfer.order: Put a domain to transfer in the cart.
- transfer.from-taken: Go from a registered name in the search to transferring it, with the price.
- transfer.steps: Read what to do at the current registrar before the transfer.
- transfer.refused: Learn from which day a domain can be transferred.
- transfer.unregistered: Go from a transfer to registering a name that nobody has.
- transfer.code: Enter the auth code before or after paying.
- transfer.no-code: A paid transfer whose auth code never came closes at its deadline, and the payment goes back.
- transfer.nameservers: A transferred domain keeps the nameservers it has.
- transfer.completes: A transfer finishes by itself once the old registrar lets the domain go.

## Orders and emails

- order.once: A paid domain is registered once, for the years paid.
- order.pay: Open the invoice of an unpaid order from the list or the domain.
- order.cancel: Cancel an order that is not paid.
- order.fix-contact: Correct refused owner details, and the order goes on.
- order.nameservers: Choose the nameservers of a new domain before it is registered.
- order.first-nameservers: A new domain with hosting starts on our default nameservers once they are set, any other on the registrar's own.
- order.money-back: The payment for a name the registrar refuses goes back to the customer.
- email.expiring: A reminder before a domain expires, even with Auto-renew off.
- email.once: Each reminder is sent once.
- email.auth-code: A reminder that a paid transfer needs its auth code, with the last day to enter it.
- email.credit: An email when a payment goes back as account credit.
- email.dispute: An email when a bank dispute takes account credit back.
- email.left: An email when a domain has moved away, with what was paid back.

## The customer's domains

- list.rows: See each domain with its state and the reason under it.
- list.price: See what each domain costs to renew.
- list.search: Search the domains in the account.
- list.private: Nobody sees a domain in another account.
- domain.renew: Renew now, and go straight to the invoice.
- domain.renew-price: Renew now bills only the price and expiry date it showed.
- domain.auto-renew: Turn Auto-renew off, which cancels a renewal invoice with no payment on it, and on again.
- domain.planned-renewal: See when the next renewal bill should arrive, when it is due and when Auto Pay would charge the card, or why no bill is coming.
- domain.checked-statuses: Check the results of approved changes together, including a change that still awaits confirmation.
- domain.checked-nameservers: Review all the records that stop serving before approving a nameserver change.
- domain.checked-auto-renew: Approve the Auto-renew switch with its invoice and payment effects and recover the result once saved.
- domain.checked-renew-window: Before turning Auto-renew on, see whether the next scan can issue a bill and how much account credit would pay.
- domain.checked-renew: Approve a renewal invoice without spending account credit or starting a card charge.
- domain.checked-renew-price: A changed renewal price needs a new approval before the invoice is issued.
- domain.checked-renew-reuse: See the invoice already issued for this renewal and find it again after a lost reply.
- domain.auto-renew-paying: A renewal invoice whose payment is processing stays when Auto-renew is turned off.
- domain.renewal: A paid renewal renews the domain, paid by hand or by Auto Pay.
- domain.renewal-off: A renewal paid with Auto-renew off still renews the domain, and it stays off.
- domain.keep: Undo a cancellation in time, and Auto-renew is as it was.
- domain.card: See which card pays for the renewal.
- domain.late-renewal: Renew after the expiry date where the registrar allows it.
- domain.restore: Ask support to restore a domain once it can no longer be renewed.
- domain.lock: Turn the transfer lock on and off.
- domain.auth-code: Have the auth code emailed to the domain's owner.
- domain.privacy: Turn WHOIS privacy on and off without a charge.
- domain.contacts: See the owner's details.
- domain.contacts-change: Change the owner's details.
- domain.hosting: Add hosting to a domain.
- domain.history: See what happened to the domain, with its invoices.
- domain.history-names: A customer never sees a staff name.
- domain.history-registrar: See a change that was made at the registrar itself.
- domain.refused: Learn that the registrar refused a change, and what to do.
- domain.help: Open an explanation beside a setting.
- domain.left: A domain that moved to another registrar stays readable, without controls.
- dns.nameservers: Change the nameservers.
- dns.nameservers-compare: Compare the old and the new nameservers before the change is sent.
- dns.default-nameservers: Choose our default nameservers without typing them.
- dns.hosting-added: Switch to our nameservers when hosting is added later. (no test yet)
- dns.places: See every place that keeps DNS records, the one in use first.
- dns.control-panel: Open the control panel from the domain, signed in when the hosting supports it.
- dns.prepare: Open the registrar’s current records and prepare them before switching nameservers.
- dns.registrar: Switch to the DNS records saved at the registrar.
- dns.add: Add a DNS record, and the others stay.
- dns.srv: Add an SRV record, and the others stay.
- dns.change: Change one DNS record, and the others stay.
- dns.delete: Delete one DNS record, and the others stay.
- dns.refused: A record that cannot work is refused with the reason, and what was typed stays.
- dns.stale: A save never overwrites records that changed meanwhile.
- dns.forwarding: Forward the domain to a web address, and stop it again.
- dns.forwarding-refused: A web address that cannot be used stays in the form with the reason.
- dns.dnssec: Add and delete DS records for DNSSEC.
- dns.dnssec-switch: A domain with a DS record keeps its nameservers until the record is deleted.
- dns.glue: Add, change and delete glue records.

## Staff: domains and requests

- staff.attention: Find the domains that need staff.
- staff.attention-count: See in the menu how many domains need staff.
- staff.needs: Read from another extension what holds up paid work at a registrar, and when it is over.
- staff.flagged-domains: Read from another extension which domains need staff, each once, and what each needs.
- staff.rights: Staff see domains only with the right for it.
- staff.costs: Staff see registrar costs only with the right for it.
- staff.auth-code: Staff never see an auth code.
- staff.held: Learn which request holds up a domain.
- staff.history: See the history the customer sees, with who made each change.
- staff.sync: Read a domain from the registrar again with Sync now.
- staff.sync-resume: Start the reads of a domain again after they stopped.
- staff.dns-prepare: Open the registrar’s current records and prepare them for a customer before switching nameservers.
- staff.dns: Change a customer's DNS records.
- staff.checked-dns: Submit an approved DNS edit for a customer once and look up the result by reference.
- staff.srv: Change a customer's SRV records.
- staff.nameservers: Change a customer's nameservers.
- staff.lock: Change a customer's transfer lock.
- staff.privacy: Turn a customer's WHOIS privacy on and off.
- staff.auth-code-email: Have the auth code emailed to the domain's owner.
- staff.contacts: Change a customer's contact details.
- staff.auto-renew: Turn Auto-renew off for a customer.
- staff.checked-auto-renew: Change a customer's Auto-renew preference with both people recorded.
- staff.resume: Turn renewals on again after staff stopped them.
- staff.free-renewal: Renew a domain once without an invoice, at the registrar cost staff saw.
- staff.free-cost: Approve a higher registrar cost for a request we pay, and it goes on.
- staff.free-cost-registration: A registration we pay is sent once after its higher cost is approved.
- staff.free-cost-transfer: A transfer we pay is sent once after its higher cost is approved.
- staff.restored: Confirm that a domain was restored, and it is active again.
- staff.view-as: Open the customer's own view of a domain. (no test yet)
- staff.left: Confirm that a domain moved away, which closes its open renewal.
- staff.left-check: Check again whether a domain has moved away.
- staff.checked-renew: Request a renewal invoice for a customer with both people and the exact invoice recorded.
- staff.reminder-checked: Mark a reminder as checked when nobody knows if it went out.
- request.list: Count the requests that wait for staff.
- request.reason: See why a request waits.
- request.check: Read the status of a request at the registrar, which completes one that went through.
- request.check-restart: Start the status checks again after the automatic ones ran out.
- request.hold: Put a request on hold.
- request.release: Release a hold, and the request goes on.
- request.refund: Cancel an order that was never sent and give the money back once.
- request.refund-retry: Retry a refund that did not finish, and the money goes back once.
- request.renew-again: Allow a new renewal invoice after the payment for the last one went back.
- request.close: Close a failed request, which moves no money.
- request.cancel-unpaid: Cancel an unpaid order for a customer, which makes the name available again.
- request.payment-review: Review a payment that came after its order was closed.
- request.answer: Record the registrar's answer when its reply was lost.
- request.order-history: Look for a renewal with a lost reply in the registrar's order history.
- request.failed: Mark a change as failed when the registrar says it was not made.
- request.charge: Approve a renewal charge that was higher than expected, and the renewal completes.
- request.never-twice: A renewal that may have been sent is never sent again.
- request.new-account: A large order from a new customer waits for staff.
- request.dispute-open: A customer's order is not sent while they have a card dispute that staff did not release.
- request.dispute: Release the hold a card dispute put on a customer. Their other disputes keep theirs.
- request.funds: An order waits for money at the registrar, then goes out by itself.

## Staff: sales, registrars and settings

- sale.setup: Check new prices before they are published.
- sale.stop: Stop selling a TLD while its domains still renew.
- sale.start: Start selling a TLD again as it was.
- sale.transfers: Sell transfers of a TLD without selling registrations.
- sale.registrar: Choose the registrar for new orders of a TLD.
- sale.compare: Compare every registrar's price, cost and profit for a TLD.
- sale.cheaper: Find the TLDs that cost less at another registrar.
- sale.move: See what changes before new orders of a TLD move to another registrar.
- sale.moved-invoice: An invoice from before a TLD moved stays payable at its price, at the registrar it was ordered at.
- sale.choose: Set several TLDs to be sold or not at once.
- sale.defaults: Choose if TLDs that staff did not set are sold, for how many years and with transfers.
- sale.pricing: Set one pricing rule for all TLDs, and another for one TLD.
- sale.below-cost: A price below cost is not sold, and staff see why.
- sale.sync: Read the registrar's costs again with Sync prices.
- sale.csv: Download the prices as CSV.
- sale.history: See who changed the prices of a TLD.
- registrar.add: Add a registrar account.
- registrar.key: Change the key of an account, and Registrar requests stays on.
- registrar.test: Test the connection to an account.
- registrar.new-sales: Stop new sales at one account while its domains still renew.
- registrar.new-sales-move: Move the TLDs of that account to another one in the same step.
- registrar.history: See who changed the settings of an account and why.
- registrar.balance: See what to do when the balance cannot be read.
- registrar.balance-check: Read the balance again.
- registrar.add-funds: Open the registrar's page for adding money.
- registrar.funds: A warning when the balance is too low for a coming renewal.
- registrar.requests-off: Turn Registrar requests off, and no order, renewal or change is sent meanwhile.
- registrar.call-limit: Set how many calls we make to Enom in a day and in a minute, and how much of the day domain search may use at each registrar.
- registrar.calls: See how many calls we made to a registrar today, and what for at NameSilo. (no test yet)
- setting.suggested-tlds: Choose the TLDs checked beside a search, and their order.
- setting.price-age: Set after how many hours a price that was not read again is no longer sold.
- setting.unpaid-orders: Set how long an unpaid order keeps its name.
- setting.privacy: Choose if new domains at a registrar get WHOIS privacy.
- setting.renewal-invoices: Set how many days before the expiry date the renewal invoice is sent and due.
- setting.early-renewal: Allow or refuse renewing before the scheduled invoice.
- setting.late-renewal: Allow or refuse late renewal.
- setting.restore-cost: Set an account's restore cost, which gives the customer's fee where the registrar has no price for the TLD.
- setting.restore-quote: The registrar's own restore price for a TLD sets the fee before the account's cost does.
- setting.nameservers: Set the default nameservers for new domains with hosting.
- setting.templates: Keep templates of nameservers.
- setting.registrar-nameservers: See each registrar's own nameservers beside the templates.
- setting.reminders: Choose the days on which reminders are sent.
- setting.reminders-switch: Turn the reminders off and on.
- setting.email-text: An edited email text survives an update.
- setting.card-fee: Set the card fee used in prices.
- setting.free-accounts: Let a customer order domains without paying.
- setting.free-renewals: Renewals of such a customer cost nothing.
- setting.new-accounts: Set the amount above which a new customer's order waits.
- setting.resolver: Choose the DNS resolver.
- setting.resolver-test: Test the DNS resolver.
- import.list: Find domains still to import even when another registrar account is unavailable.
- import.create: Create the customer’s order and annual service with the imported domain.
- import.preview: Check a domain before importing it, without changing anything.
- import.hosting: Hosting for the same name does not stop an import.
- import.done: Import a domain without an invoice or a charge.
- import.no-renewal: Import a domain that is not to be renewed.
- import.price: Confirm the renewal price of an imported domain, and it gets its renewal invoice.

## Approved changes

A line above that is gone, reworded or now without a test needs its own new entry here, on the same branch:

    - 2026-12-24 dns.add: what changed. Owner: "their words" Why: the reason

- 2026-12-28 registrar.call-limit: Staff can now also set how much of the day's calls domain search may use. Setting the daily and the per-minute limit stays. Owner: "why is search limit not configuable? it gives me no way to fix search if I wanted to" Why: search paused at a fixed share of the daily limit, and staff could not raise it.
