# Background work

For site admins setting up workers, and for changes to scheduled work. It says what the site must provide, what the
minute job does and what its messages mean. Settings are in [settings](settings.md), install steps in the
[README](../README.md#install).

| To change | Start at | Test |
| --- | --- | --- |
| What a turn does and in which order | `Operations/Work/RuntimeWork` | `tests/runtime-worker-test.php` |
| Which account or row comes next | `Operations/FairDueScan` | `tests/runtime-worker-test.php` |
| Calls a minute at a registrar | `Registrars/Accounts/AccountReadBudget` | `tests/registrar-down-test.php` |
| What starts at boot | `Installation/Runtime/Runtime` | `tests/runtime-install-test.php` |
| Paid work sent once | `Jobs/RunOperation`, [management](design/management.md) | `tests/runtime-operations-test.php` |

## What the site must provide

- A running scheduler (`schedule:run` each minute) and queue workers, on one shared deployment.
- An asynchronous database or Redis queue with `retry_after` of at least 900 seconds.
- A worker timeout above 840 seconds and below `retry_after`. The minute job stops at 840, a request job at 300.
- Shared atomic cache and sessions: Redis, database or memcached.
- HTTPS with a CA bundle, and TLS key logging off.
- NameSilo and Enom accounts as in [settings](settings.md#live-accounts).

A scheduled job whose worker was killed runs once more after `retry_after` and leaves no failed job. Look at other
failed jobs before you retry them.

## Who decides what

- Installing connects no account and sends nothing. **Registrar requests** allows sends, and stops them. Reads and
  reconciliation go on while it is off, as long as the login works.
- `RuntimePorts::register` attaches one set of engines to one account fingerprint. An incomplete set cannot send. Port
  factories must be pure: acceptance is checked while rows are locked.
- Disabling a native server pauses its account. Keep the old Enom extension's processing off while Domains is installed.
- Every job carries only a request number and reads its authority again.
- Uninstall and rollback keep money records, reservations, templates and accounts. Nothing repairs retained data by
  itself. If history or tables are incomplete, restore the original database.

## A turn

The scheduler starts one unique job each minute. Every producer visits at most eight accounts and 25 rows each, and
saves its position before it goes on, so an interrupted turn continues where it stopped.

- Requests are paced at 60 seconds per account, reminders at 300.
- Domain reads and price reads share 30 seconds at the end to start new groups. The one that ran last goes second next
  time. They share 40 calls an account, or 23 while a sent request needs a check.
- Background reads stop at 48 a minute. Enom counts them apart. NameSilo shares 60 with shoppers, so 12 are left.
- Starting work ends 780 seconds in, with time reserved for calls already started. Money rows get up to 60 more.
- Unpaid orders close after the unpaid hold (60 minutes by default) unless money is moving or staff review is open.
- Transfers without an auth code wait until their own deadline.
- After twenty fast checks, an uncertain request is read at most every six hours and never sent again.
- A paid invoice whose callback never came is found by the scan.

A site that turns the `domains-runtime` schedule off may call `RuntimeWork::tickOperations()` once a minute instead.
Never run both: they share positions. It moves paid requests, refunds and unpaid orders. It reads no domains, prices or
balances and sends no reminders or new invoices.

## Sends and limits

- An order reserves its call before the seal. If our own limit refuses it, it tries up to five times within five
  minutes and is then held for a refund.
- An account waits 25 to 86400 seconds after a paid write, or a free change without a clear answer.
- An expired scheduler lock never allows a second send. Restore the original login; never bind old history to another.

## Messages

**`Domains hook unavailable.`** The process that logged it lacks listeners. Paid orders wait there and a healthy worker
can take them. The entry names the missing events, the process and the command or route, never arguments or query
strings. `app.release` or `RELEASE_ID` adds a release name.
**`Domains paid operation deferred: required Service listeners missing.`** The same for one request, logged once per
process. Nothing about its money or state changed. Restart PHP and the workers.

Expected skips are logged once a day per producer and reason, and only on a shared cache. Unexpected failures are
always logged. The account page shows the last completed turn, its checks and today's calls. It reads saved facts only.
Unresolved notices show on the domain page. Mail handed to the queue is not proof of delivery.

## Domain reads

Reads of domains and DNS are in [observation](design/observation.md). A failed DNS read keeps the editor closed until a
complete read. Staff see why on the
domain page, with [what to do](support.md#when-a-read-stopped).
