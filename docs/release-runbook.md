# Release, upgrade and stop

Read this before you build a release, upgrade an installed site or stop one. To go back to a backup, follow
[Restore a backup](restore.md). Settings and their defaults are in
[settings](settings.md). What to do about one stuck order or renewal is in [support decisions](support.md).

Record the commit, archive hash, environment, operator, time and test receipts privately. Keep credentials, contact
data, transfer codes and raw provider replies out of tickets.

## Verify an upload

This checks a package that is already uploaded. It uploads nothing and starts nothing, and needs no restart of the queue
workers. Paymenter can log a hook failure and still report a successful upload.
Check the Paymenter log for install or upgrade errors. From the Paymenter application directory, run

```sh
php artisan tinker --execute='dump(\Paymenter\Extensions\Servers\Domains\Installation\Verification::current());'
```

Expect `true` from this read-only check of the package, recorded migrations and physical schema. On an error
or `false`, leave processing paused and follow [recovery](#schema-steps-after-launch). Never edit migration
history to force a match.

## Upgrade or remove

### Upgrade

Do these steps once, in this order. "Stopped" means everything that can write: web requests from anyone but you, the
scheduler, every queue worker and every job still running. Turning **Registrar requests** off is not enough. Reads that
settle sent requests, payments and refunds go on.

1. **Rehearse.** Do all of this on a private copy, restored from a backup and cut off from the registrars and the
   payment gateway. Confirm that each new schema step is recorded after the earlier ones, that [the
   check](#verify-an-upload) prints `true`, and that every invoice, payment, credit, request and evidence row is
   unchanged. On MariaDB also run the [MariaDB suite](testing.md#mariadb).
2. **Pause.** Write down the [settings](settings.md) of each account and its
   [saved switch](restore.md#write-down-the-switches). An upgrade keeps saved values. Then turn **Registrar
   requests** off for every account, which stops sales too. Wait until no claim, send, registrar read or Domains job is
   running. Sealed and uncertain requests stay as they are.
3. **Stop** the scheduler and the queue workers. Put the site in maintenance mode and let only yourself in
   (`php artisan down --secret=<random value>`).
4. **Back up** the database, the encryption keys and the installed ZIP together, and save the [row
   counts](restore.md#compare-the-row-counts) and the list of switches with them. Confirm that this backup restores.
5. **Upload once.** Upload the new ZIP over the installed package and keep the server records. Restart PHP alone, so the
   checks below run the new code. The workers and the scheduler stay stopped. On any error go to
   [If the upgrade stops](#if-the-upgrade-stops), not to a second upload.
6. **Check the schema.** [Verify the upload](#verify-an-upload). If **Domains → Settings → Registrars** is missing, run
   `php artisan app:extension:upgrade server Domains` from the Paymenter directory. It adds the missing server.
7. **Clear native dates.** Run `php artisan domains:native-expiry`. A nonzero result lists managed services that still
   have a native date and changes nothing. Clear them with `--clear`, then check again. Installing does not do this.
   Repeat it after any raw or bulk database maintenance.
8. **Check the deletion table.** `domains_user_deletions` must exist. Without it, domain checkout and customer deletion
   are refused.
9. **Check the shared setup**: cache, sessions, queue and worker limits in
   [runtime](runtime.md#what-the-site-must-provide).
10. **Check for a second writer.** The old Enom extension's processing stays off. Two writers for one domain can buy a
    year twice. Giving domains back to it needs its own reviewed migration.
11. **Look at the site** with its own theme: retained domains, invoices and open requests, the staff pages, a customer's
    domain pages, cart, checkout and an invoice. Customers must see no registrar cost, account or raw reply.
12. **Start again.** Rebuild the route cache, restart PHP, start the queue workers and the scheduler, then end
    maintenance mode. From here on the backup is no longer a [simple way back](restore.md).
13. **Open one account at a time.** [Qualify it](#before-an-account-opens), turn **Registrar requests** on and confirm
    one checkout before you open the next. Review and release requests held as `write_disabled`. Then
    [check that no account stayed off](restore.md#check-that-no-account-stayed-off).

If a customer's deletion fails after Domains accepted it, run it again until it finishes. Until then that customer
cannot order or import a domain. Never clear the marker: the first request may still run its DELETE. Finished
deletions keep the marker too, so never reuse a customer number by hand.

### If the upgrade stops

Keep everything stopped. Each schema step is recorded on its own, after its own check. So a release with several steps
can stop with the first ones recorded, and the step that failed can leave changes without a record. First list what is
recorded, and compare it in order with the migrations in the old and the new package:

```sql
SELECT id, migration FROM migrations WHERE migration LIKE '%domains%' ORDER BY id;
```

- "Domains migration history does not match this package": the database belongs to another package. Upload the package
  that recorded exactly this list, or restore the backup taken with that package.
- "Domains tables differ from the shape their recorded migrations leave": a step stopped part way. Restore the backup
  from step 4 and upload again.
- Any other step error: the step is not recorded, but its changes may remain. Restore the backup from step 4, fix the
  cause and upload again.

To restore, do steps 1 to 7 of [Restore a backup](restore.md#steps). If nothing was open since the backup, you can then
try again from step 5 above, with everything still stopped. Otherwise go on with that page. Never
repair tables or migration rows by hand. A first install that stopped part way goes on only with the same package.

### Remove

- **Nothing depends on it.** After a backup and drain, remove `extensions/Servers/Domains/` from the deployment, rebuild
  any route cache and restart PHP and the queue workers. Keep the database, its server records and the keys. Upload the
  same ZIP to reinstall against the retained history.
- **An account is connected.** Paymenter refuses to delete a server with a retained registrar account. Turn
  **Registrar requests** off and keep the extension installed. Review open orders, payments and renewals before
  changing who manages the domains. [Pausing](#stop-or-roll-back) can still allow reconciliation reads.

Uninstall and migration `down()` keep all evidence. They do not undo purchases, refunds, invoices or reservations.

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
database under load. On the real database, run two scheduler instances: each request must go out once, and every account
must get its turn.

For a new Paymenter release, run `php tests/paymenter-upgrade-tripwire-test.php <copy of the new release>`. It names
each changed, missing or added file and the Domains code that depends on it. Review that upstream diff, then add the new
version and its hashes to `tests/data/paymenter-upgrade-hashes.json`, keeping the old entry, in the same change
([conventions](paymenter-extension-conventions.md)). Never refresh hashes in bulk to turn CI green.

### Before an account opens

Check each registrar account on its own. Another account, a TEST result or a copied setting proves nothing for it.

- It is the right account, in the right mode (Test or Live), bound to this site.
- Its prices and terms are current, each TLD you sell renews for one year there, and its USD balance is enough.
- Each TLD is published at the right price and names the right registrar for new orders.
- A theme, panel or other host page that shows domains is tried separately, with no account, with Enom only, with
  NameSilo only and with both.

### Feature checks

Use test accounts, names, contacts and payment methods only. A TEST result never qualifies Live. Count the calls that
reached the registrar on the account page. Clicks in the browser show too few.

| Check | Required result |
| --- | --- |
| Registration | Unpaid or partly paid sends nothing. A paid request sends once, whatever the worker repeats. |
| Daily limit | A low limit refuses before the send and keeps its count. Reads go on when calls return. A held write goes out only through **Release hold**. |
| Renewal invoices | Right at the issue day, the due day and after it. Scheduled ones stop once the notice no longer fits. After the [last day to order](settings.md#last-day-to-order) and before expiry, a new ordinary renewal is refused when the cycle has no invoice yet. A repeated request reuses the invoice. |
| Auto-renew | Off cancels the unpaid invoice and calls no registrar. On gives one new invoice. |
| Second renewal | After one renewal completes, the next cycle bills too. |
| Payment | Credit, a manual payment, a decline, a partial payment and a timeout. Only settled full funding sends. An unknown payment is never charged again. |
| Payment methods | No saved card, another customer's card, a disabled gateway, and a payment that settles later. None sends before the money is there. |
| Changes | A stale form, a missing list, an unsupported action, a foreign owner and a paused account are refused. A change is confirmed by a fresh read. |
| Transfers | Pending, needs action and unknown never complete or send again. No TEST transfer can finish, so check deadlines offline. |
| Staff alerts | Staff with the permission get one alert with a working link. Customers and other staff get none. |
| Notices | Each goes out once. Try a missing template, a channel that is off, a template that fails and a handoff with an unknown result. Check delivered mail and failed queue jobs separately. |

## Stop or roll back

| Case | What to do |
| --- | --- |
| Stop new sales | Turn **New sales** off on the account page. Renewals, issued invoices and paid orders go on. |
| Stop sales, new invoices and sends | Turn **Registrar requests** off on the account page. Issued invoices and payments already reserved stay owed. Sent work can still reconcile. Unsent work goes out when it is on again. |
| Site leaves Test mode | New TEST sends stop. Reads may go on: see [Stop every call](#stop-every-call). |
| A charge or registrar request may have started | Keep the current database, files, keys, payment records and provider IDs. Do not retry, downgrade or restore an old dump. Reconcile the original attempt first. |

Changing the registrar for new orders changes future offers only. It moves no domain and settles no unknown request.

### Stop every call

Stopping the queue workers is not enough. Search and checkout read the registrar inside the web request, and a change to
a domain runs right after its response. So stop all of them: the web requests, the scheduler and the queue workers. Or
block the site's network access to the registrar.

Keep each account's saved login and site, and every request's send records. Before you reopen, read the result of each
sent request at the registrar, without sending anything. A blocked network says nothing about requests sent before it.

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

Install such a release with the one [upgrade sequence](#upgrade).

## Settings and safe defaults

Every setting, its default and where staff change it: [settings](settings.md).
