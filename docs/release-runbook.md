# Release, upgrade and restore

Read this before you build a release, upgrade an installed site or restore one. Settings and their defaults are in
[settings](settings.md). What to do about one stuck order or renewal is in [support decisions](support.md).

Record the commit, archive hash, environment, operator, time and test receipts privately. Keep credentials, contact
data, transfer codes and raw provider replies out of tickets.

## Verify an upload

Follow [Install](../README.md#install). Paymenter can log a hook failure and still report a successful upload.
Check the Paymenter log for install or upgrade errors. From the Paymenter application directory, run

```sh
php artisan tinker --execute='dump(\Paymenter\Extensions\Servers\Domains\Installation\Verification::current());'
```

Expect `true` from this read-only check of the package, recorded migrations and physical schema. On an error
or `false`, leave processing paused and follow [recovery](#schema-steps-after-launch). Never edit migration
history to force a match.

## Upgrade or remove

### Upgrade

1. Rehearse on a restored copy first.
2. Turn off **Registrar requests** for every account, stop new work and drain the workers.
3. Keep a tested backup of the database, the encryption keys and the current ZIP.
4. Record the [settings](settings.md) in effect for each account. An upgrade keeps saved values.
5. If the release carries a schema step, follow [its steps](#schema-steps-after-launch) too.
6. Upload the new ZIP over the installed package. Keep the server records.
7. [Verify the upload](#verify-an-upload). Check retained domains, invoices and outstanding requests.
8. Do the [checks before workers restart](#before-workers-restart), then turn requests back on.

If **Domains → Settings → Registrars** is missing afterwards, run `php artisan app:extension:upgrade server Domains`
from the Paymenter application directory. It adds the missing server.

### Remove

- **Nothing depends on it.** After a backup and drain, remove `extensions/Servers/Domains/` from the deployment, rebuild
  any route cache and restart PHP and the queue workers. Keep the database, its server records and the keys. Upload the
  same ZIP to reinstall against the retained history.
- **An account is connected.** Paymenter refuses to delete a server with a retained registrar account. Turn
  **Registrar requests** off and keep the extension installed. Review open orders, payments and renewals before
  changing who manages the domains. [Pausing](#stop-or-roll-back) can still allow reconciliation reads.

Uninstall and migration `down()` keep all evidence. They do not undo purchases, refunds, invoices or reservations.

## Before workers restart

Keep processing paused and the workers drained until these pass.

1. Run `php artisan domains:native-expiry`. A nonzero result lists managed services that still have a native date and
   changes nothing. Clear them with `--clear`, then run the check again. Installation does not repair these dates.
   Repeat it after any raw or bulk database maintenance.
2. Rebuild the route cache and restart PHP and the queue workers.
3. Check the shared cache, session, queue and worker limits in [runtime](runtime.md#what-the-site-must-provide).
4. Keep the old Enom extension's processing off. Two writers for one domain can buy a year twice.
5. Check the staff pages, the customer's domain pages, cart, checkout and an invoice with the site's own theme.
6. Check that the table `domains_user_deletions` exists. Without it, domain checkout and customer deletion are refused.

If a customer's deletion fails after Domains accepted it, run it again until it finishes. Until then that customer
cannot order or import a domain. Never clear the marker: the first request may still run its DELETE. Finished
deletions keep the marker too, so never reuse a customer number by hand.

## Qualify a release

1. Start from a clean reviewed commit. [Prepare the dependencies](testing.md#setup) and run
   `python3 scripts/test.py --all` with the pinned AE Stripe export. Keep both receipts. A partial or skipped run
   cannot qualify a release.
2. Build into a fresh directory and verify the archive:

   ```sh
   python3 scripts/build.py --output-dir /fresh/output
   python3 scripts/build.py --verify /fresh/output/paymenter-domains-*.zip
   ```

   A matching hash does not prove who built it, so take the archive from a trusted source.
3. Check in the receipts that the stock upload, install, upgrade and reinstall tests ran, and the
   [MariaDB suite](testing.md#mariadb). The upload tests alone use SQLite.
4. Try the release on a test shop with its theme and panel: see [feature checks](#feature-checks).

Offline tests prove only what their receipt names. They say nothing about a Live account, delivered mail or the site's
database under load. Two scheduler instances on the real database must still send each request once.

For a new Paymenter release, run `php tests/paymenter-upgrade-tripwire-test.php <copy of the new release>`. It names
each changed, missing or added file and the Domains code that depends on it. Review that upstream diff, then add the new
version and its hashes to `tests/data/paymenter-upgrade-hashes.json`, keeping the old entry, in the same change
([conventions](paymenter-extension-conventions.md)). Never refresh hashes in bulk to turn CI green.

### Feature checks

Use test accounts, names, contacts and payment methods only. A TEST result never qualifies Live.

| Check | Required result |
| --- | --- |
| Registration | Unpaid or partly paid sends nothing. A paid request sends once, whatever the worker repeats. A low daily limit refuses before the send and keeps its count. |
| Renewal invoices | Right at the issue day, the due day, between due and expiry, and refused on expiry. A repeated request reuses the invoice. |
| Auto-renew | Off cancels the unpaid invoice and calls no registrar. On gives one new invoice. |
| Second renewal | After one renewal completes, the next cycle bills too. |
| Payment | Credit, no saved card, a decline, a partial payment and a timeout. Only settled full funding sends. An unknown payment is never charged again. |
| Changes | A stale form, a foreign owner and a paused account are refused. A change is confirmed by a fresh read. |
| Transfers | Pending, needs action and unknown never complete or send again. No TEST transfer can finish, so check deadlines offline. |
| Notices | The right staff see an alert, customers never do, and each goes out once. Check delivered mail and failed queue jobs separately. |

## Restore a backup

Before reopening the application, restore the matching database, files and encryption
keys from a backup whose restore has been rehearsed. Verify retained identities, money,
schema and the catalogue activation receipt before restarting workers.

Then, still before restarting workers, check the request records if the restored package can:
`php artisan list domains` shows `domains:ledger-check`. An older package does not have it. Skip
this check there; that is no fault of the restore. The command counts records that contradict
each other and changes nothing. Read its output, because findings and errors both exit nonzero:

- "Ledger check finished. Records found: 0.": go on.
- "Ledger check finished." with records found: keep processing paused and check each request
  with the registrar. Each finding names at most 20 requests, so clearing those does not clear the
  rest. Run it with `--all` to name every one. A finding never shows that a request was not sent.
- "Some of these have lost the step that names their request": the command cannot name those
  requests, even with `--all`. The restore is incomplete. Keep processing paused and restore again
  from a complete backup, or find the missing steps in one, before sending anything.
- No "Ledger check finished" line: the command could not run and says nothing about the records.
  Fix the error it shows and run it again before restarting workers.

A clean result covers only the three checks that `domains:ledger-check` prints: evidence that names another request's
attempt, steps that do not point at their latest attempt, and attempts that lost their step or are sealed without their
terms. It cannot see a step whose whole request is gone, as a restore with foreign keys off can leave, and it
compares nothing with the registrar or the gateway.

The first restarted entry point crosses the simple-restore boundary, even while web
maintenance is still active. After any new obligation, credit, native write or provider
request, stop new work, retain current database/files/keys and reconcile an explicit
repair plan. An old dump can erase a real provider purchase or credit. Identify every
post-backup native and provider outcome before any reviewed restore or repair.

## Stop or roll back

| Case | What to do |
| --- | --- |
| Stop new sales | Turn **New sales** off on the account page. Renewals, issued invoices and paid orders go on. |
| Stop sales, new invoices and sends | Turn **Registrar requests** off on the account page. Issued invoices and payments already reserved stay owed. Sent work can still reconcile. Unsent work goes out when it is on again. |
| Site leaves Test mode | New TEST sends stop. Reads may go on: stop the workers or block the network if every call must stop. That does not show what happened to a sent request. |
| A charge or registrar request may have started | Keep the current database, files, keys, payment records and provider IDs. Do not retry, downgrade or restore an old dump. Reconcile the original attempt first. |

Changing the registrar for new orders changes future offers only. It moves no domain and settles no unknown request.

## Schema steps after launch

A retained database changes only through a release that ships its own schema step. The installer refuses a database
whose history does not match, and leaves it as it was. Never point a package at a database from another baseline.

The baseline uses the frozen definitions in `Domains/Installation/Baseline/`
and seeds no rows. Keep those definitions, `Registry::BASELINE_SCHEMAS` and the
baseline migration unchanged.
Keep `Registry::SCHEMAS` current and ship each later change with a new migration after
the baseline.

A feature's schema class returns its baseline class's definitions until the feature
changes a table. To change one, replace that call with the feature's own full
definitions and ship the migration in the same change.

- Its name has a later date and contains `domains`. It extends `Installation\SchemaChange`.
- `apply()` makes the change. `schemas()` lists classes defining each table the step
  creates or changes, as the step leaves them; like the baseline, they never change.
  A step that also converts rows extends `verify()` with a check of those rows.
- A released step never changes; a later change is a new step. No step drops a table yet.

The installer runs pending steps from the native install, upload and upgrade, and when
a Domains server is created, under its lock. It requires the recorded Domains migrations
to be an exact prefix of the package's list and the tables to match the shape that
prefix leaves. It runs each pending step in order and records it only after the step's
check, then checks the full current shape before it records verification. While a step is
pending, every new order is refused with a maintenance message before its invoice, the log
names the staff fix, and processing refuses. Deleting the verification record is not a pause.

For a release that carries a schema step:

1. Pause: turn **Registrar requests** off on every Domains account. That stops sales too.
2. Drain workers until no claim, send, registrar read or queued Domains job is running.
   Sealed and uncertain attempts stay as they are; the step must keep them.
3. Back up the database with the matching package archive and encryption keys, and
   confirm the backup restores.
4. Rehearse on a private clone restored from that backup: upload the package and confirm
   the step is recorded after the baseline, the full check records verification, and
   every invoice, payment, credit, operation and evidence row is unchanged. On MariaDB
   also run the [MariaDB suite](testing.md#mariadb).
5. Upload the package. Confirm the same three results.
6. Reopen: turn **Registrar requests** back on per account once the feature checks
   above pass, and confirm one checkout.

If the upgrade stops, it has recorded nothing:

- "Domains migration history does not match this package": the database belongs to
  another package. Keep processing paused; upload the package that recorded it, or
  restore the backup taken with that package.
- "Domains tables differ from the shape their recorded migrations leave": schema changes
  commit as they run, so a step that stopped part way can leave its change unrecorded.
  Restore the backup from step 3 and upload again. Never repair tables or migration rows by hand.
- Any other step error: the step is not recorded, but its changes may remain. Restore the
  backup from step 3, fix the cause and upload again.

## Settings and safe defaults

Every setting, its default and where staff change it: [settings](settings.md).
