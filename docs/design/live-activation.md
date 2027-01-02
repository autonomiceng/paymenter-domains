# Live approval

For changes to the **Registrar requests** switch, its checks or the daily limits. How a site sets a Live account up is
in [settings](../settings.md#live-accounts).

| To change | Start at | Test |
| --- | --- | --- |
| The checks before On | `Registrars/Accounts/LiveActivation` | `tests/live-activation-namesilo-test.php` |
| The switch | `LiveApproval`, `StaffSettingsWrites` | `tests/live-activation-namesilo-test.php` |
| A registrar's own conditions | `ActivationEvidence` in its folder | `tests/live-activation-namesilo-test.php` |
| Who gets the day's calls | `Registrars/Dispatch/CallLimits`, `CallConsumer` | `tests/call-limits-test.php` |

One switch per account decides whether it sends. On TEST it is a saved choice. On Live turning it on is the approval.
There is no second step and no approval per feature.

## Turning on

1. The balance is read once, outside locks.
2. Under the lock, and in one transaction, it checks that the dialog is current, the person's right, and that the site,
   dated answer, balance, worker, payment hooks, limits, prices and invoice days are ready.
3. It binds the account to this site, if no site holds it, and saves the history rules, the approval and On.

A refusal saves nothing and names what to fix. Turning off checks nothing, so an account that can't be read can still be
paused. Before an account is bound it may check its login, read its balance and sync prices, if the list names it.

## What approval means

It names the account, its mode, its login and the site. Enom's login is its API user, NameSilo's the revision of the
saved key. The hash of the dated answer is kept for audit and never compared.

Everything asks `Account::processing_enabled`: saved On and, on Live, an approval that still fits, on a site whose list
names the account with readable limits. Otherwise nothing is sent, whatever was saved.

Renewals, their invoices and all changes follow the switch. Transfers and late renewal also check their own part of the
dated answer at every send, so a missing transfer answer stops transfers only.

## A new NameSilo key

NameSilo never says whose key it is, so a new Live key is tried on the newest verified active domain we hold there.

| Answer | Result |
| --- | --- |
| The account holds it | Saved. Requests stay on. |
| It does not | Refused. The old key stays. |
| No answer | Not saved. |
| We hold no domain there yet | Saved. Requests read off until staff turn them on again. |

Work that began with the old key stops before it sends.

## Call limits

Every call names who it is for, so the day's calls run out in this order. Paid orders, renewals and the results of sent
transfers always have some left.

| Use | Stops at this share of the day |
| --- | --- |
| Search and guests' cart checks | 40%; staff can set 1% to 70% per account |
| Price reads | 50% |
| Scheduled refreshes and imports | 60% |
| Signed-in cart checks, quotes and unpaid invoices | 80% |

A search share above 50% or 60% takes from price reads or refreshes on a busy day. The bell warns staff at four fifths
of search's share. Use counts for the account's identity, so a new key gets no fresh calls.
Versions before December 28, 2026 (commit `6acb2c2e3`) ignore a saved search share and use 40%.
