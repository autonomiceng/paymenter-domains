# NameSilo admitted transport

`Registrars/NameSilo/AdmittedTransport` sends every NameSilo request of the installed TEST and Live runtimes:
acquisition, renewal, management and reads. `TestRuntime` and `LiveRuntime` compose it. The standalone API
client in `Registrars/NameSilo/Api` stays read-only.

Live authority is explicit in `domains.namesilo_live`:

- `site`: exact current HTTPS `app.url`, also matching the account's saved `live_site`.
- `catalogue`, `registration`, `transfer`, `renewal`, `management`: booleans, absent means off.
- `accounts[stable_identity]`: current `fingerprint`, `currency: USD`, `balance_funding: true`,
  positive integer `daily_call_cap` and exact decimal string `daily_spend_limit_usd`.

[Live activation](live-activation.md) lists the evidence that goes with them. TEST settings are in
[NameSilo TEST runtime](../namesilo-test-runtime.md). These are deployment controls, not provider evidence.
The shared engines keep ownership, funding, balance, profile, expiry and auto-renew readback checks.

The credential closure runs on every send, receives `bool $write` and returns `['api_key' => ...]`. It
revalidates the encrypted credentials, exact binding, site and, for writes, processing. A rotated key
invalidates a cached reader. A bound reader's refusal never falls back to another transport.

## Reservations

1. Keep one transport instance for the bound worker invocation. Inject `exchange()` only into the
   engine-bound protocols; pass the `DeadlineTransport` port to bound read clients.
2. Wrap one operation with `reservation->run(feature, operationId, work)`. After fresh admission, call
   `reserve(command, exactParameters, authorizedCost)` outside locks and before the durable seal.
   Purchases need a positive USD cost. Management writes are free.
3. The engine still consumes its own grant and seals before calling the protocol. A reservation never
   establishes funding or permission to seal.
4. Each scope allows one write with that exact command and parameters. Reads use their own call
   reservations. Profile creation and auto-renew removal each need a separately admitted management
   scope; neither can reuse a purchase's.

An exception while the exact grant is still unconsumed (`unconsumed(operationId)`) proves the request was
never sent. The engine keeps the seal and records that proof; it grants no automatic retry. Renewal has its
own bounded replacement policy, which creates another sealed attempt on the same paid debt. An exception
after consumption stays uncertain and cannot authorize a refund or another send.

## Wire rules

Fixed HTTPS origins and an exact command list. Writes use the route `Environment::route` picks for background
work; reads accept `/api` or `/apibatch`. Redirects, proxies, alternate credential fields, card or payment
profiles, coupons and implicit purchase auto-renew are refused. Purchase terms are 1 to 10 years; a transfer
carries no years.

The daily ledger reserves calls and exact USD cost, refuses use across UTC midnight and returns the
reservation of a request stopped before transport. Timeouts are capped at the time left in the UTC day.
That bounds our wait, not NameSilo's processing: a timed-out write stays consumed and unresolved.
Timeouts, redirects, oversized bodies and malformed replies stay unresolved. Diagnostics expose no key,
URL, contact, response or chained error.

Offline tests replace every cURL function and use real encrypted account rows and SQL counters.
They do not establish provider acceptance.
