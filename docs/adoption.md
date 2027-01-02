# Domain imports

For staff who bring in domains, and the site admin who turns imports on. Import a domain the customer already holds in
your registrar account. Paymenter reuses the matching service and any pending import. If the customer needs a service,
confirmation creates an order and an annual service with the domain. The domain appears on the customer’s list. Import
sends no email, creates no invoice and makes no change at the registrar. If the renewal window is open, normal billing
may send the renewal invoice immediately.

For NameSilo, check the domain's renewal price in the registrar account. If it is the standard
price, confirm it during import or later on the domain page. Until then, no renewal invoice
goes out. The first renewal is for one year. Enom checks the price automatically.

## Turn on imports

Importing is off by default. There is no panel setting: the server administrator turns it
on in the site configuration. Leave it off until you tried it on a private copy of the shop: the import itself, every
page and theme that shows the domain, and two imports at once. Turning it on sells nothing, sends nothing and chooses no
registrar for new orders.

1. Connect the registrar account, sync its prices and check that Domains sells the TLD for a year. The import refuses a
   domain it can't prove: see [how imports are checked](design/adoption-preview.md).
2. Let open customer, order and service edits finish.
3. In the Paymenter site, create `config/domains.php` only if it does not exist.
   Set `'adoption' => ['enabled' => true]` in its returned array, preserving all
   existing entries, including any other adoption settings. The setting is
   `domains.adoption.enabled`.
4. Reload the configuration (`php artisan config:cache` when the site caches it) and
   restart the web and queue workers.
5. Give the staff roles that should import all five permissions: View domains
   (`admin.domains.view`), Preview domain import (`admin.domains.adopt.preview`),
   Import domains (`admin.domains.adopt`), Manage domain operations
   (`admin.domains.manage`), and the service update permission
   (`admin.services.update`).

Staff with View domains and Preview domain import can open **Domains → Import domains**,
refresh the accounts and review a name even while imports are off. Confirmation requires
enabled imports and all five permissions above.
Creating an order and service also requires `admin.orders.create` and `admin.services.create`.
Staff with `admin.users.view` can search by name or email. Other staff enter a customer ID.

A test registrar account can complete an import only in a shop with test payments
(`domains.test_payments` returns or is strictly true) and no live registrar accounts.
The domain exists only in the registrar’s test system. Use a separate test shop with test
customers. The order, service and any subsequent renewal invoices stay in that shop.
Switching to real payments or adding a live registrar blocks further renewal billing for
these imports. Before a test shop takes real payments, cancel its unpaid test invoices
and end its test services, or start with a clean database.

## Import one domain

1. End any service for this name in another registrar extension. Domains cannot distinguish
   it from hosting. Hosting for the same name can stay.
2. Open **Domains → Import domains**, or **Import domains** on one registrar account.
   The account page shows how many domains are in the shop and how many were available
   at the last check. **Import domains** always reads the list again, even when the count is zero.
   The list sorts names by expiry. **Refresh** reads the accounts again. If one fails,
   retry that account or continue with another. Existing services remain available to review.
3. Select **Import** beside the name. Choose the customer or check the customer and
   service number already shown. Record how you verified ownership in one line of up to
   500 characters. Omit contact details and passwords. For a new service, you can enter
   the **Original order date** from your old system. Use today or an earlier day.
   The new order and service start on that date in the shop’s calendar. Leave it blank
   to record the current time. Order counts follow this date. Renewal dates follow the
   registrar expiry.
4. Choose **Do not renew** to stop renewal invoices and renewal requests. Expiry notices that ICANN requires still go
   out while reminders are on and the [schedule](settings.md#staff-settings) keeps their days. An existing stop stays in
   force. Select **Review import** to check the order date, expiry, price, invoice dates and any warnings. The annual
   charge includes tax. Complimentary renewals require current funding approval and the same registrar price checks.
5. Select **Import domain** within two minutes to assign the domain. This checks the registrar again. Changed
   details require a fresh review. **Back** keeps your edits. **Cancel** on the form returns to the list.
   If you lose the reply, look up the name in Domains before trying again.

Renewals use the price in effect when the invoice is made. An automatic invoice can go out right after the import, even
after the regular due date, while there is [enough time to pay](settings.md#renewal-invoices). Choose **Do not renew**
if none should go out. Close to expiry no automatic invoice goes out. The owner can then still request a renewal, up to
the [last day to order](settings.md#last-day-to-order), if Early renewal is on. Check with the customer about renewal.
If Late renewal is enabled, an eligible domain can still be billed after expiry.
