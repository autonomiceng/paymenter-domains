# NameSilo accounts, sends and contacts

For changes to how a NameSilo account connects, sends a request or creates a contact. What NameSilo does is in
[provider facts](namesilo-provider-facts.md), its commands in the [API contract](api-contract.md).

| To change | Start at | Test |
| --- | --- | --- |
| Connecting or changing a key | `Registrars/Accounts/LocalAccountEnrollment` | `tests/live-activation-namesilo-test.php` |
| What may be sent | `Registrars/NameSilo/AdmittedTransport`, `WriteRuntime` | `tests/namesilo-runtime-purchase-test.php` |
| A contact for an order | `ProfileContactOperations`, `ProfileAttempt` | `tests/namesilo-test-runtime-profile-scope-test.php` |

## Which account a key opens

NameSilo never says. Connecting reads the balance once to prove the key works, and we store a random local identity.

- Changing the key keeps the account, its domains, limits and **Registrar requests**. Change the key of an account
  instead of adding it again: two keys can open the same account and nothing would show it.
- The same key can't create a second account in one environment.
- A Live account needs the confirmed HTTPS site. A copied site can't change the original's key.
- `AccountBindings::credentialRevision` names the current key. Work that began with an older one fails
  `requireCredentialRevision` before it saves or sends.
- `domains_local_account_enrollment` decides whether an account works. Without it every call is refused: connect a new
  account, which may use the same key.

## Every send

`AdmittedTransport` sends all requests of the TEST and Live runtimes. `WriteRuntime` builds every port that sends. The
client in `Registrars/NameSilo/Api` only reads.

1. `reservation->run(feature, operationId, work)` wraps one request.
2. `reserve(command, parameters, cost)` runs outside locks and before the seal. A purchase needs a positive USD cost.
   A scope allows one write with exactly that command and parameters.
3. The engine seals and uses its grant up. A reservation proves no funding and gives no permission to seal.

The key and, for a write, the account's permission are checked again on every send. An error while the grant is still
unused (`unconsumed(operationId)`) proves that nothing was sent. An error after that stays uncertain: no refund, no
second send. Renewals have their own [retry](renewals.md#retries-and-replacements).

- Fixed HTTPS origins and a fixed list of commands. Redirects, proxies, card profiles, coupons and a purchase that
  turns auto-renew on are refused.
- Calls and cost count per UTC day. A request stopped before the wire gives its share back. Time limits end at UTC
  midnight. That bounds our wait, not NameSilo's work.
- Timeouts, redirects, oversized and malformed replies stay unresolved. Errors show no key, URL, contact or reply.

## The contact of an order

A paid order's first step, `contact_profile`, creates a contact with its own seal and its own single send.

- The returned ID is saved before the readback, even after the lease ended. Another worker may read only that ID. All
  fields must match and the contact must not be the default.
- That proof is good for 120 seconds. The purchase needs a fresh one and a live, funded order.
- NameSilo can give the same ID for several domains. The first request keeps the unique fingerprint. Later ones must
  match its account and owner each time.
- An edit creates a new contact and attaches it. A shared one is never changed.
- A lost reply is tried once more a day later (`ContactStepRetries`). The worker first looks for a contact with exactly
  the order's details and uses it, so no duplicate is left. A second lost reply waits for staff **Cancel and refund**.
- A step proved unsent after its seal is held. One refused before the seal gets a new claim when its lease ends.
