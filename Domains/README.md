# Domains server extension

Paymenter loads [Domains.php](Domains.php). Its install hook calls `Installation/Installer`, its boot hook
`Installation/Runtime/Runtime`. Creating or unsuspending a native service asks `Operations/Work/RuntimeWork` to process
it, and the service's action opens the domain page.

Find the folder for a change in the [layout](../docs/design/layout.md), and the page to read first in
[AGENTS.md](../AGENTS.md#guides-by-change). Only [StripeGateway](Money/StripeGateway.php) calls AE Stripe, and only
`Registrars/Dispatch/` reaches Enom and NameSilo. Keep credentials, contacts and auth codes out of logs.

Registrar requests are off by default: see [Turn on](../README.md#turn-on). The license is [MIT](LICENSE).
