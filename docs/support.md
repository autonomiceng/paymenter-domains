# Support decisions

For staff with one stuck order, renewal or transfer: what it means and what to do. Stopping or restoring the whole
extension is in the [release runbook](release-runbook.md#stop-or-roll-back).

First note the request and domain numbers, registrar account, state and reason, invoice, whether it was sent, the
confirmed expiry and the last successful read. Read the evidence only through the staff pages.

Never use these as proof:

- A native **Active** service means paid. It does not prove that a name is registered or owned.
- A timeout, a garbled reply or a missing order number does not prove that a request failed.
- A customer's screenshot proves no ownership and no payment.

| What you see | What to do |
| --- | --- |
| A TLD is not for sale | Check the registrar for new orders, its terms, the price age and any below-cost alert. Ask the customer to search again. Never fall back to another account. |
| An old cart after the registrar changed | The customer adds the name again. Check that the refused checkout left no order. |
| An unpaid order | Keep its invoice, account and name. A later change of registrar does not reprice it. The owner enters a missing auth code on the domain page. |
| Paid, held for setup or an auth code | Use the reason and the owner's correction form. Money goes back only with proof that nothing was sent, through **Cancel and refund**. |
| Sent, and the answer is unclear | Keep the reservation and read the original request with **Check status**. Never send again, use another account, refund or mark it as not sent. |
| A renewal below cost | It is still billed at its price. Look at the margin alert. There is no surcharge. |
| A free renewal above its cost limit, or cost unknown | Leave it held and read the current cost. Approve the exact new quote with a reason, or leave it. Never assume zero. |
| Auto Pay is pending or unclear | Look at AE Stripe's original payment and the native transactions. A reservation is not a payment. Never charge again. |
| Auto-renew is off, or a late Renew now | The owner's switch is separate from a staff stop and a cancellation. From the expiry date an order needs [late renewal](design/staff-settings.md#after-expiry) or support. |
| A paid renewal that is late | Keep the invoice, the expected expiry and the original account. Check what the registrar says now. Never buy an extra year to clear it. |
| A cancelled or suspended native service | Keep the domain's history and reservation. Cancellation does not prove that nothing was bought. |
| The customer, order or service is gone | Stop work on the domain and look at the saved discrepancy. Don't recreate or reassign it from what a registrar reports. |
| DNS or other records could not be read | The last complete list is kept. Read the reason, fix it, use **Sync now**, then wait for a complete read before editing. |
| The account's login or key does not match | Pause it and restore the original login. Another account does not take over its domains. |
| Nobody knows if a reminder went out | Check the mail queue and log, then **Mark reminder checked**. It sends nothing again. |
| Queued work is held as `write_disabled` | It was held while sends were off. Turn **Registrar requests** on, then review and release each one. |
| The schema check fails | Stop processing and follow [schema steps](release-runbook.md#schema-steps-after-launch). |

After a change of registrar both accounts must keep reading, reconciling and renewing the domains they hold. Look at the
balance forecast, renewals held near expiry and failed queue jobs for each account. If the proof is still missing near
an expiry date, escalate with the numbers and the date.
