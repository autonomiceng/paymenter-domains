# Domains server extension

Paymenter loads [Domains.php](Domains.php). Its installation hook checks compatibility and calls
`Installation/Installer`. Its boot hook registers and starts `Installation/Runtime/Runtime`. Checkout fields come
from `Storefront/Checkout/CartAdmission`. Creating or unsuspending a native service asks `Operations/Work/RuntimeWork`
to process it. The service action links the customer to domain management.

## Where to make changes

Use the [runtime layout](../docs/design/layout.md) to find the feature that owns a change.
Paymenter services and invoices carry the order and billing records. `Money/` checks funding and
handles returns. Only [StripeGateway](Money/StripeGateway.php) calls AE Stripe.

Reach Enom and NameSilo through `Registrars/Dispatch/`. Shared types live in `Registrars/Contract/`
and each registrar owns its wire protocol in its own `Api/` folder. Keep credentials, contact data
and transfer codes out of logs. Follow the [API contract](../docs/design/api-contract.md) and
[NameSilo facts](../docs/design/namesilo-provider-facts.md) for uncertain outcomes. An acknowledgement alone cannot
prove completion or justify another send.

Registrar writes default to off. See [operator enablement](../README.md#operator-enablement) for
the account and deployment requirements and [verification](../docs/testing.md) for offline checks.
The distributable license is [MIT](LICENSE).

## TLDs for sale

Domains → TLDs & pricing → For sale lists the TLDs the Enom account offers, with one GetTLDList call. Terms and prices are read
only for TLDs staff turn on. To hide TLDs we never want, list them in config `domains.hidden_endings`
(for example `['xxx','zip']`). A hidden TLD stops selling, including one already on sale. It stays on the list as
Renewals only, so names already held keep renewing.

## Contact support

"Contact support" links the ticket form. With tickets off, set config `domains.support_url` to an `http:`, `https:`, `mailto:`
or `tel:` link to use that instead. With neither, Paymenter offers nothing safe to fall back on, so the Registrars page
System checks show it as Missing with this next step, and sentences that point at support drop that part.
Customers see it only after login.
