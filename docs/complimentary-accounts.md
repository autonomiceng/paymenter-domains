# Free domains for a customer

For staff who let a customer order domains without paying, and for changes to how that is billed. Tests:
`tests/complimentary-*-test.php`. Code: `Domains/Money/Complimentary/`.

## Turning it on

Staff with `admin.domains.fund` see **Complimentary domains** under Email verified on the customer's page. It saves by
itself, apart from the form, and needs a reason. A change made meanwhile by someone else is refused. Each change is in
the customer's Audit Log while that is on. Only the latest is kept otherwise.

It covers new registrations, transfers and renewals. Hosting in the same order is charged as usual. Turning it off
brings prices back for new terms. Issued terms stay free. **Complimentary renewal** on a domain covers one renewal only.

## What it never skips

Each term keeps its own permission and registrar cost limit. When the cost is higher the request stops before spending.
Staff with the cost, management and funding permissions can approve that exact quote with a reason. That doesn't skip
any check of ownership, premium price, earlier sends or the registrar's acceptance.

## The invoice

A free term has one native **Paid** invoice of $0, without a payment or Paid event. At first it has a zero line and
claims no cost. When the registrar confirms the charge, that line shows it, and a **Complimentary** line takes it off
again. The total stays zero. The invoice shows cents and the request keeps the exact charge. These lines can't be
edited.

A payment made on it anyway is returned once as account credit, after gateway refunds and disputes. Repeated events
create no second term.

The toggle uses only Filament's public field setup on the customer editor (`Toggle::configureUsing`, `belowContent`).
