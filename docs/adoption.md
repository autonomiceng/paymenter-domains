# Domain imports

Import a domain the customer already holds in your registrar account. Paymenter reuses
the matching service and any pending import. If the customer needs a service, confirmation
creates an order and an annual service with the domain. The domain appears on the customer’s
list. Import sends no email, creates no invoice and makes no change at the registrar.
If the renewal window is open, normal billing may send the renewal invoice immediately.

For NameSilo, check the domain's renewal price in the registrar account. If it is the standard
price, confirm it during import or later on the domain page. Until then, no renewal invoice
goes out. The first renewal is for one year. Enom checks the price automatically.

## Turn on imports

Importing is off by default. There is no panel setting: the server administrator turns it
on in the site configuration.

1. Check that the site passes the import checks in [Runtime](runtime.md) and
   [Adoption preview](design/adoption-preview.md): the live registrar account, the
   renewal price, managed DNS and saved records.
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
refresh the accounts and check a name even while imports are off. Test accounts allow
rehearsal only. Confirmation requires enabled imports and all five permissions above.
Creating an order and service also requires `admin.orders.create` and `admin.services.create`.
Staff with `admin.users.view` can search by name or email. Other staff enter a customer ID.

## Import one domain

1. End any service for this name in another registrar extension. Domains cannot distinguish
   it from hosting. Hosting for the same name can stay.
2. Open **Domains → Import domains**. Each registrar account lists its remaining names by
   expiry. **Refresh** reads the accounts again. If one fails, try that account again or
   continue with another. Existing services can still be checked during an outage.
3. Choose the customer. For an existing service, check its customer and service number.
   Record how you verified ownership in one line of up to 500 characters. Omit contact
   details and passwords.
4. Choose **Do not renew** to stop renewal invoices, reminders and renewal requests.
   An existing stop stays in force. Select **Check domain** and review the expiry, price,
   invoice dates and any warnings. The annual charge includes tax. Complimentary renewals
   require current funding approval and the same registrar price checks.
5. Select **Confirm import** within two minutes. This checks the registrar again. Changed
   details require a fresh review. **Cancel** discards the review and keeps your edits.
   If you lose the reply, look up the name in Domains before trying again.

Renewals use the price in effect when the invoice is made. From the payment due date
onward, no automatic renewal invoice goes out before expiry, but the owner can still request
a renewal if Early renewal is on. Check with the customer about renewal.
If Late renewal is enabled, an eligible domain can still be billed after expiry.
