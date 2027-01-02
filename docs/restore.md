# Restore a backup

For whoever puts a shop back from a backup. Read it to the end before you start. Upgrades are in the
[release runbook](release-runbook.md).

A backup knows nothing about what was bought, charged or refunded after it was made. An old dump can erase a real
purchase or credit. Keep everything [stopped](release-runbook.md#upgrade) until the last step: web requests from
anyone but you, the scheduler and every queue worker. If anything stays unclear, stop there and keep it stopped.

## Steps

1. **Keep what you have.** Save the current database, files and keys. From them, the registrars and the gateway, list
   every order, payment, credit, refund, registration, renewal and transfer since the backup.
2. **Restore** the matching database, files and encryption keys, from a backup whose restore was rehearsed.
3. **Check the schema.** [Verify the upload](release-runbook.md#verify-an-upload). Confirm that domains, accounts,
   invoices and payments are there, and that this prints `active`:

   ```sh
   php artisan tinker --execute='dump(\Paymenter\Extensions\Servers\Domains\Catalogue\CatalogueActivation::initializationState()["state"]);'
   ```

4. **[Compare the row counts](#compare-the-row-counts)** with the same backup.
5. **[Check the request records](#check-the-request-records).** A clean result is no permission to go on.
6. **[Turn registrar requests off](#turn-registrar-requests-off)** for every account, before you record or repair
   anything.
7. **Reconcile.** Match the original orders, payments, refunds, transfers, expiry dates and waiting jobs with the
   registrars and the gateway, up to now. Settle each sealed or uncertain request from its original order or charge, by
   reading only. Don't send it again, and don't discard or rebuild its history first. Restore missing money and
   purchases through a reviewed repair plan.
8. **Reopen** with steps 7 to 13 of the [upgrade](release-runbook.md#upgrade), only when every item matches. Just before
   its step 12 starts a worker, the scheduler or the site, read the saved switches again: every account must still have
   `0`. In its step 13, review each account's requests and turn on only an account where everything is settled.

The first thing you start again ends the simple restore, even while the site still shows its maintenance page. After any
new order, credit, payment or registrar request, don't restore again. Stop new work, keep the current database, files
and keys, and plan a repair.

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
again. Equal counts don't prove that the rows are the same.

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
  them. The row counts show which table is short.
- **"Requests: ..."**: check each one with the registrar before anything is sent for it. Without `--all` it names at
  most 20 for each finding. A finding never shows that a request was not sent.
- **No "Ledger check finished" line**: it could not run and says nothing about the records. Fix the error and run it
  again.

After any finding, keep processing paused. Recover the missing rows from the backup that matches this restore, or
restore again from a complete one, and run the check again. Then check every request it still names before sending
anything for it.

## Turn registrar requests off

The restored database brings back each account's **Registrar requests** switch as it was in the backup. If it was on, a
waiting request can be sent as soon as a worker runs, and recording a payment can send a renewal again. Keep the site's
network access to the registrars [blocked](release-runbook.md#stop-every-call) until every switch is off.

An account that is paused for another reason shows **Off** while its saved switch is still on, and sends again when that
reason ends. So read the saved switches, not the page. This changes nothing:

```sh
php artisan tinker --execute="dump(DB::table('domains_accounts')->pluck('processing_enabled', 'server_id')->all());"
```

It prints each account's server number with `1` for on or `0` for off.

1. Write down which accounts have `1`. Those with `0` were off on purpose, so leave them off when you reopen.
2. Under **Domains > Settings > Registrars**, open **Registrar requests** for each account with `1`, even if it shows
   **Off**, and choose **Turn off**.
3. Run the command again. Go on only when every account has `0`.

If an account keeps `1`, or its page offers only **Turn on**, don't press that. Record nothing, and keep the site, the
scheduler, the workers and the registrar access closed until you know why.
