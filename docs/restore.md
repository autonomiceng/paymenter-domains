# Restore a backup

For whoever puts a shop back from a backup. Read it to the end before you start. Everything you need is on this page.
Don't follow the install or upgrade steps instead, and don't upload the package again: they start queue workers.

A backup knows nothing about what was bought, charged or refunded after it was made. An old dump can erase a real
purchase or credit. If anything stays unclear, stop there and keep everything stopped.

## Steps

1. **Stop everything that can write** or call a registrar, and keep it stopped until [Reopen](#reopen):
   - the scheduler, every queue worker and anything that restarts them, and every job still running
   - the site: `php artisan down --secret=<random value>` lets only you in
   - the site's network access to the registrars. A page or a change can call a registrar without any worker.
2. **Keep what you have.** Save the current database, files and keys.
   [Write down each account's switch](#write-down-the-switches). From what you saved, the registrars and the gateway,
   list every order, payment, credit, refund, registration, renewal and transfer since the backup.
3. **Restore** the matching database, files and encryption keys, from a backup whose restore was rehearsed. The files
   can come back without maintenance mode, so keep visitors out at the web server until you have run
   `php artisan down --secret=<random value>` on them. If the site keeps a configuration or route cache, rebuild it.
   Restart PHP alone. Check that no scheduler or worker came back.
4. **[Check the tables](#check-the-tables).**
5. **[Compare the row counts](#compare-the-row-counts)** with the same backup.
6. **[Check the request records](#check-the-request-records).** A clean result is no permission to go on.
7. **[Turn registrar requests off](#turn-registrar-requests-off)** for every account, before you record or repair
   anything.
8. **Reconcile.** Match the original orders, payments, refunds, transfers, expiry dates and waiting jobs with the
   registrars and the gateway, up to now. Look at the registrar's own website, not through the shop. Settle each sealed
   or uncertain request from its original order or charge, by reading only. Don't send it again, and don't discard or
   rebuild its history first. Restore missing money and purchases through a reviewed repair plan.
9. **[Reopen](#reopen)** only when every item matches.
10. **[Check that no account stayed off by mistake](#check-that-no-account-stayed-off).** You are done only after this.

The first thing you start again ends the simple restore, even while the site still shows its maintenance page. After any
new order, credit, payment or registrar request, don't restore again. Stop new work, keep the current database, files
and keys, and plan a repair.

## Write down the switches

**Registrar requests** decides for each account if it sends, and if its renewals are invoiced. Read the saved switches
from the database. The page can show **Off** for an account that is only paused, while its saved switch is on. This
changes nothing:

```sh
php artisan tinker --execute="dump(DB::table('domains_accounts')->pluck('processing_enabled', 'server_id')->all());"
```

It prints each account's server number with `1` for on or `0` for off. Write down which accounts were on in normal use,
and why each other one was off:

- Use the list made **before** the accounts were turned off. An upgrade turns all of them off before its backup, so that
  backup shows `0` everywhere. Its list is kept with the backup.
- If nobody turned them off first, the current database has the answer. If it no longer opens, use what the restored
  database shows before you change it.
- If you still can't tell, ask the shop's owner about each account. A `0` alone doesn't prove that it was meant to be
  off.

## Check the tables

Run both on the restored site. Neither uploads, restarts or sends anything:

```sh
php artisan tinker --execute='dump(\Paymenter\Extensions\Servers\Domains\Installation\Verification::current());'
php artisan tinker --execute='dump(\Paymenter\Extensions\Servers\Domains\Catalogue\CatalogueActivation::initializationState()["state"]);'
```

They must print `true` and `active`. Then confirm that domains, accounts, invoices and payments are there. On an error
or any other answer, the files and the database may not belong together. Keep everything stopped and restore both from
the same backup again. Don't upload the package or edit tables or migration rows to get past it.

## Compare the row counts

An empty table and a request that lost all its records look clean to every other check. Run this on the restored
database:

```sh
mariadb DATABASE -e "
SELECT 'domains_domains' AS name, COUNT(*) AS total FROM domains_domains
UNION ALL SELECT 'domains_operations', COUNT(*) FROM domains_operations
UNION ALL SELECT 'domains_operation_steps', COUNT(*) FROM domains_operation_steps
UNION ALL SELECT 'domains_operation_attempts', COUNT(*) FROM domains_operation_attempts
UNION ALL SELECT 'domains_operation_evidence', COUNT(*) FROM domains_operation_evidence;"
```

Use your database's name and login, and add the table prefix if the site has one. Compare with the counts saved with the
backup while everything was stopped. If none were saved, import the same backup file into an empty private database,
without `--force`, and count there. Any difference means the restore is incomplete: keep everything stopped and restore
again, from step 3. Equal counts don't prove that the rows are the same.

## Check the request records

`php artisan list domains` shows if the package has this command. An older one does not: skip this check, but none of
the other steps.

```sh
php artisan domains:ledger-check --all
```

It counts records that contradict each other and changes nothing. Findings and errors both exit nonzero, so read the
output:

- **"Records found: 0"**: [compare the row counts](#compare-the-row-counts) if you haven't, then continue reconciling
  with everything stopped. The check can't notice an empty table or a request that lost all its records, or see a
  purchase or charge made after the backup. It never asks a registrar or gateway. An older version also misses rows
  whose request or domain is gone.
- **"Request numbers to look up in the backup: ..."**: these requests, or their domains, are gone. Staff can't open them
  in the admin panel. Look the numbers up in the backup that matches this restore.
- **"Some of these have lost the step that names their request"**: rows are missing and the check has no number for
  them. The row counts may show which table is short, unless the backup lacks the same rows.
- **"Requests: ..."**: check each one with the registrar before anything is sent for it. Without `--all` it names at
  most 20 for each finding. A finding never shows that a request was not sent.
- **No "Ledger check finished" line**: it could not run and says nothing about the records. Fix the error and run it
  again.

After any finding, keep processing paused. Recover the missing rows from the backup that matches this restore, or
restore again from a complete one, from step 3, and run the check again. Then check every request it still names before
sending anything for it.

## Turn registrar requests off

The restored database brings back each switch as it was in the backup. If one was on, a waiting request can be sent as
soon as a worker runs, and recording a payment can send a renewal again.

1. Run the command from [Write down the switches](#write-down-the-switches) and compare it with your list. Complete the
   list now if the old database didn't open.
2. Under **Domains > Settings > Registrars**, open **Registrar requests** for each account with `1`, even if it shows
   **Off**, and choose **Turn off**.
3. Run the command again. Go on only when every account has `0`.

If an account keeps `1`, or its page offers only **Turn on**, don't press that. Record nothing, and keep everything
stopped until you know why.

## Reopen

Do these in order. Everything stays stopped until step 5.

1. Run `php artisan domains:native-expiry`. If it finds services, run it with `--clear`, then once more without.
2. Check the site's settings, without starting anything: cache and sessions are shared, the queue's `retry_after` is at
   least 900 seconds, and the worker timeout is above 840 seconds and below `retry_after`. If the old Enom extension is
   installed, its processing stays off: two writers can buy a year twice.
3. Look at the site yourself: domains, invoices, open requests, a customer's domain pages, cart and checkout. Don't
   place an order.
4. Read the [saved switches](#write-down-the-switches) again. **Every account must still have `0`.**
5. Allow network access to the registrars again. Start the queue workers and the scheduler, then end maintenance mode
   with `php artisan up`. The gateway may now deliver payments it held back.
6. Let the scheduler run for a few minutes and look at the log and failed jobs. A Live account can be turned on only
   after that.
7. Open one account at a time, only those that were on before and where everything is settled. First
   [check the account](release-runbook.md#before-an-account-opens). Then read each request on it that was not sent, also
   the held ones: it can go out once the account is on. Check at the registrar that it is still needed and was never
   done. Then turn **Registrar requests** on, and watch its requests before you open the next.

## Check that no account stayed off

While an account is off, its renewals are neither invoiced nor sent, and nothing else may tell you. After the
[last day to order](settings.md#last-day-to-order), which comes before the expiry date, a domain can't be renewed the
normal way and can be lost. Run this on the same day you reopen. It only reads:

```sh
mariadb DATABASE -e "
SELECT a.server_id, a.registrar_key, a.processing_enabled AS saved_on, COUNT(d.id) AS domains,
  SUM(CASE WHEN d.provider_expires_at < UTC_DATE() THEN 1 ELSE 0 END) AS past_expiry,
  SUM(CASE WHEN d.id IS NOT NULL AND d.provider_expires_at IS NULL THEN 1 ELSE 0 END) AS no_date,
  MIN(CASE WHEN d.provider_expires_at >= UTC_DATE() THEN d.provider_expires_at END) AS next_expiry,
  MIN(CASE WHEN d.provider_expires_at >= UTC_DATE()
    THEN d.provider_expires_at - INTERVAL IF(a.registrar_key = 'namesilo', 3, 1) DAY END) AS last_order_day,
  MIN(CASE WHEN d.provider_expires_at >= UTC_DATE()
    THEN d.provider_expires_at - INTERVAL IF(a.registrar_key = 'namesilo', 10, 8) DAY END) AS decide_by
FROM domains_accounts a LEFT JOIN domains_domains d ON d.server_id = a.server_id AND d.status = 'active'
GROUP BY a.server_id, a.registrar_key, a.processing_enabled;"
```

`last_order_day` is the last day that still takes an order in every time zone. `decide_by` is seven days before it. **If
`decide_by` is today or has passed, decide today**, and check every domain on that account that expires in the next two
weeks, not only the first.

Hold the result against the list you wrote down. Every account must be one of these:

- **On again:** `saved_on` is `1`, and **Registrar requests** on the account's page shows **On** too.
- **Off on purpose:** write down why, who decided it, who turns it on and `decide_by`. That person looks again on that
  day at the latest.

An account that was on and is still off for an open question is not finished. Give it an owner too, and the same
`decide_by`. Look up domains with `past_expiry` or `no_date` at the registrar today. These dates come from the backup
until the registrar was read again, so a domain renewed since can show its old date.
