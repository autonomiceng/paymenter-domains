# Support decisions

For staff with one stuck order, renewal or transfer: what it means and what to do. Stopping or restoring the whole
extension is in the [release runbook](release-runbook.md#stop-or-roll-back).

Before you decide, note these facts. Read them only through the staff pages.

- The request number and its generation, the domain, and the account with its environment at that time.
- The state and reason, and whether the command was claimed, sealed or sent.
- The invoice and its payments. For Auto Pay also AE Stripe's own payment and whether its webhook was handled.
- The confirmed expiry, the expiry saved before the request and the one it expected, and the last successful read.

Never use these as proof:

- A native **Active** service means paid. It does not prove that a name is registered or owned.
- A timeout, a garbled reply or a missing order number does not prove that a request failed.
- A customer's screenshot proves no ownership and no payment.
- An invoice's due date says nothing about the registrar's expiry date. They are separate facts.
- A mail in the queue was not delivered by that.

| What you see | What to do |
| --- | --- |
| A TLD is not for sale | Check the registrar for new orders, its terms, the price age and any below-cost alert. Ask the customer to search again. Never fall back to another account. |
| An old cart after the registrar changed | The customer adds the name again. Switching the registrar back does not revive the cart. Check that the refused checkout left no order. |
| An unpaid order | Keep its invoice, account and name. A later change of registrar does not reprice it. The owner enters a missing auth code on the domain page. |
| Paid, held for setup or an auth code | Use the reason and the owner's correction form. Money goes back only through **Cancel and refund**: with proof that nothing was sent, and while the payment still covers it. |
| Sent, and the answer is unclear | Keep the reservation and read the original request with **Check status**. Never send again, use another account, refund or mark it as not sent. |
| A renewal below cost | It is still billed at its price. Look at the margin alert. There is no surcharge. |
| A free renewal above its cost limit, or cost unknown | Leave it held and read the current cost. Approve the exact new quote with a reason, or leave it. Never assume zero. |
| Auto Pay is pending or unclear | Look at AE Stripe's original payment and the native transactions. A reservation is not a payment. Never charge again. |
| Auto-renew is off, or a late Renew now | The owner's switch is separate from a staff stop and a cancellation. After the [last day to order](settings.md#last-day-to-order), which is before expiry, it needs [late renewal](design/staff-settings.md#after-expiry) or support. |
| A paid renewal that is late | Keep the invoice, the expected expiry and the original account. Check what the registrar says now. Turning Auto-renew off or changing the registrar does not cancel it. Never buy an extra year to clear it. |
| A cancelled or suspended native service | Keep the domain's history and reservation. Cancellation does not prove that nothing was bought. |
| The customer, order or service is gone | Stop work on the domain and look at the saved discrepancy. Don't recreate or reassign it from what a registrar reports. |
| DNS or other records could not be read | The last complete list is kept. Follow [the reason on the page](#when-a-read-stopped), then wait for a complete read before editing. |
| The account's login or key does not match | Pause it and restore the original login. Another account does not take over its domains. |
| Nobody knows if a reminder went out | Check the mail provider's own log, then **Mark reminder checked**. That records your check and closes the alert. It never releases or sends the notice. |
| Queued work is held as `write_disabled` | It was held while sends were off. Turn **Registrar requests** on, then review and release each one. |
| The schema check fails | Stop processing and follow [schema steps](release-runbook.md#schema-steps-after-launch). |

## When a read stopped

The domain page says why its data is old and what to do:

- It shows **Sync now** on an active domain, to staff with `admin.domains.manage`.
- It shows **Resume sync** when the scheduled reads themselves stopped. That has its own permission, records a reason
  and works up to twenty times for one job.
- Without the permission it names what to ask other staff for.
- When the domain may have left the account it says "Check whether it was transferred away." Do that first. Another
  read changes nothing.

## After a change of registrar

After a change of registrar both accounts must keep reading, reconciling and renewing the domains they hold. Look at the
balance forecast, renewals held near expiry and failed queue jobs for each account. If the proof is still missing a
week before a domain's [last day to order](settings.md#last-day-to-order), escalate with the numbers and that day.
