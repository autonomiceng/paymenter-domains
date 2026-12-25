# Installed NameSilo TEST runtime

Set `domains.namesilo_account.environment` to `test`, connect a key through the account's reviewed action,
and turn Registrar requests on. The local enrollment must match the current encrypted credentials. Shared queue/cache/session
requirements still apply. This installs the shared acquisition, reconciliation, renewal and baseline management
ports without a provider call. **Registrar requests** starts off; turning it off keeps reads and reconciliation running.

For an OTE key enrolled for balance reads only, set `domains.namesilo_sandbox_enrollment.enabled` to false before boot and run
`domains:test-enroll <server> --staff=<email> --upgrade` with the same `{"api_key":"..."}` on stdin. The first upgrade
leaves **Registrar requests** off; a repeat on a matched account changes nothing.

TEST uses only `https://ote.namesilo.com`, named API commands, current credential revisions, and the same
pre-seal reservation controls as the admitted NameSilo transport. TEST call/spend counters are separate
from Live. `domains.namesilo_test.daily_call_cap` and `daily_spend_limit_usd` default to 1000 and `1000.00`;
these are local OTE limits, not provider limits. Turning **Registrar requests** off on the account stops Test
writes. Balance and price reads go on, within the call limit, until the site leaves Test mode.

A single account `getPrices` read supplies [prices and supported terms](design/offer-feeds.md)
in TEST and Live. Select a seller before taking registrations.
The catalogue keeps registry-specific endings closed until their required details can be collected.
Credential checks, renewal support, staff intent, publication and locked checkout still apply.

NameSilo's `registerDomain` reply has no order number, so a registration completes only when one matching order
appears in NameSilo's order history. TEST accounts read that history with built-in values measured on OTE: order
dates in UTC, a 120 second listing delay and 30 days of history. Until the delay passes, the request waits for its
next check instead of asking staff to contact NameSilo. Each history read counts toward the limit of 5 reads, even
when the history cannot confirm the order. After the fifth, checks stop and staff are asked to check with NameSilo and
record its answer. A saved history setting replaces these values, and the staff settings review marks the built-in
values as built in. A failed call keeps only its fixed failure kind, such as `http 500`, for staff.

TEST evidence cannot authorize Live.
