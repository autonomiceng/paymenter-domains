# Registrar balances

For changes to the balance on the Registrars page or the forecast of coming renewals. Tests:
`tests/registrar-balances-test.php` and `tests/balance-recording-rule-test.php`.

Staff with `admin.domains.view` see it. It never shows credentials or a registrar's reply. **Add funds** opens the
registrar's own site.

## Reads

- Each account is read once a day. **Check balance** allows one read a minute. Both count as calls and never wait.
- Registrations, transfers, renewals, Enom changes and connection checks record the balance they read anyway.
- A failed read hides the amount and keeps the last one. Our own limit keeps the result and tries again in 60 seconds.
  An older read never replaces a newer one.

## The forecast

It adds up the renewals due in the next 30 days, UTC, day 30 included. Amounts are exact decimals. It is advice and
allows no invoice or spending.

- The date is the earlier of the renewal due date and the confirmed expiry. With only one, that one. With neither, the
  renewal counts as unknown, never as zero.
- Overdue and issued renewals that were not sent always count, free ones included, whatever their date.
- Not counted: renewals sent or completed, cancelled, paused or stopped before issue, and domains of another account or
  generation. A stop leaves an already issued renewal in.
- The cost must be fresh, in USD and for that exact term. Otherwise it is unknown. A yearly price is never multiplied.

A balance below the known total is **Low balance**; equal is enough. Staff get one inbox notice, no mail. A failed
notice is tried again. Only a balance that covers a complete forecast ends it.
