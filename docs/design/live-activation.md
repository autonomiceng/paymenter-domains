# Live approval: one switch

One switch per account, **Registrar requests**, decides whether the account sends. On a TEST
account it is a saved choice. On a Live account turning it on is the approval: there is no
separate activation step, and no per-feature approval.

`Registrars/Accounts/LiveActivation` owns readiness (site setup, dated USD history, balance
freshness, worker and payment hooks, daily limits, prices) and the saved approval.
`Contracts/LiveActivationEvidence` supplies each registrar's policy without transport.
Readiness takes a required price-check closure: the shared engine reads, infers and writes
no prices itself. `EnomLiveActivation` is the entry point for both registrars.

## Turning on

The switch writer reads the balance once, outside the locks. Then, under the lock and in one
transaction, it checks the dialog is still current, the person's right, and readiness; binds
the account to this site if no site holds it; saves the registration history rule from the
dated answer; saves the approval; and saves On. A refusal saves none of these and names what
to fix. Turning off checks nothing, so an account that can't be read can still be paused.

An account no site has bound yet may check its login, read its balance and sync prices once
the site's list names its Live account ID, under that entry's call limits.

## The approval

The approval names four things: the account, its mode, its login and the site. The hash of
the dated answer is saved with it for audit and is never compared. The login is empty for
Enom, whose account ID is its API user, and the saved key's revision for NameSilo.

## One reading

Every reader asks the same question through `Account::processing_enabled`: saved On and, on a
Live account, an approval that still names the account, read inside the site's Live runtime.
A Live account outside that runtime never sends, whatever was saved. A saved On that reads
off can be turned on again or off.

Registration has no answer of its own at send time: the switch stops registrations. Renewals,
transfers and management each need the approval and their own switch. Transfers and late
renewal are also checked against their own dated answer every time, so a missing transfer
answer stops transfers only. A new runtime revision stops executors built under the old one
and needs no new approval.

## A new NameSilo key

NameSilo never says whose key it is, so a new Live key is checked with one read of the newest
verified active domain the account holds:

- Held: the key is saved and the approval follows it, so requests stay on.
- Not held: refused, and the old key stays.
- No answer: not saved.
- Nothing held yet: saved. The approval keeps naming the old key, so requests read off until
  staff turn them on again.

Work that began with the old key still stops before it sends.

## Site configuration

The NameSilo adapter reads `domains.namesilo_account.environment` and
`domains.namesilo_live`: explicit HTTPS `site`, boolean catalogue/features,
`runtime_revision`, and `accounts[stable_local_identity]`. Each account requires
its exact `fingerprint`, `currency: USD`, `balance_funding: true`, positive daily
call/spend limits and `evidence`. This matches the [admitted transport](namesilo-admitted-transport.md)'s
account configuration; the switch need not be on to read readiness.
The runtime revision identifies the deployed admitted composition and must change
when its semantics change. RuntimePorts independently checks actual composition.

Evidence carries `fingerprint`, `site`, `confirmed_on` (YYYY-MM-DD, not future),
redacted `reference`, `sha256`, `currency: USD`, `complete_history: true` and
`history[registration|renewal|transfer]` with timezone, integer lag and retention.
The same dated packet records `portal_controls` with all three strictly true:
`reject_invalid_contacts`, `restore_disabled`, `auto_replenishment_disabled`.
Retain the underlying redacted portal/provider evidence. These controls are checked
when requests turn on; they introduce no routine button or identity check.
Transfer history is required when transfers turn on; neither registrar requires a pilot receipt.

NameSilo checks the current [local enrollment](local-account-binding.md) and credential revision without
reading a default contact or asserting provider account identity. Saved choices stay readable
with missing evidence, so every switch can still be turned off.
A synthetic approval in a test proves local policy only.
