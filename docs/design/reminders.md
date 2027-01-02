# Customer notices and staff alerts

For changes to expiry reminders, transfer and credit notices, or the alerts staff see. The schedule and its defaults are
in [settings](../settings.md#staff-settings).

| To change | Start at | Test |
| --- | --- | --- |
| When a notice goes out | `Renewal/Reminders/Reminders`, `RenewalReminders` | `tests/reminders-test.php` |
| Notices ICANN requires | `RenewalReminders` | `tests/reminder-required-test.php` |
| A shipped text | `ReminderTemplates` | `tests/reminder-templates-test.php` |
| Transfer notices | `TransferNotifications` | `tests/reminder-transfer-test.php` |
| A staff alert | `ObligationAlerts` | `tests/runtime-notices-test.php` |

## What must go out

ICANN's Expired Registration Recovery Policy (2.1.1 and 2.1.2) requires a notice about a month and a week before expiry
and one within five days after. While we hold the name and know its expiry, those three go out in every billing state,
as long as reminders are on and the schedule keeps those days. Only the last must say how to renew. Without invoice or
auto-renew facts the plain text goes out. Before expiry nothing goes out while a paid renewal waits, runs or is
unconfirmed. A held renewal still gets the plain text.

Notices about a missing auth code and recorded account credit go out even when reminders are off. A missing code is
asked for before the thirty-day deadline and once more in the last week. Credits older than two days alert staff
instead.

## Once, and only the truth

- One key covers the domain, generation, expiry and window, or the exact transfer or refund. Its claim commits before
  the mail is queued. An open claim is never sent again by itself: staff check the queue and log.
- Queued is not delivered.
- A credit notice never says that the registry refused, and never promises the money back in cash.
- A failed template is tried again before the claim. A missing one, or a channel that is down, alerts staff. A channel
  or template the customer or staff turned off ends that window for good.
- An unknown expiry or price is never guessed or shown as zero. It alerts staff. An issued invoice keeps its price, even
  while the price list can't be read.
- A missed day is caught up within two days, with the closest window.
- Texts are neutral about the registrar. A free domain is never promised an automatic renewal that nobody funded.

With an open invoice a reminder says one thing: when Auto Pay charges or tries again, or what is left to pay and by
when. That is the due date, or the last moment that still renews once the date has passed or a payment failed. An early
invoice that closes sooner uses `early_close`. After expiry no notice promises a restore or an automatic renewal.

Each account has its own position and five-minute pace. A turn covers at most 200 domains and eight accounts.

## Editing a shipped text

An upgrade replaces a text only when it is one an earlier release installed. Add the hash of the old one to
`ReminderTemplates::EARLIER`, or every site keeps the old text. What staff wrote always stays.

## Contact email check

A suspension date from the registrar sends the customer one notice, and one more three days before it. A first read
inside those days sends only the last. A confirmed suspension has its own notice. No date is ever worked out. Without a
readable date the domain page asks for action and no mail goes out. After 24 hours without a fresh read the next notice
waits. Only the registrar can send the link.
