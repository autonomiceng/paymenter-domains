# Transfers

For changes to domains moving in: the check, the auth code, the send and what ends a transfer. Staff answers for a
stuck one are in [support decisions](../support.md).

| To change | Start at | Test |
| --- | --- | --- |
| Whether a name can move | `Transfer/Input/TransferPrecheck`, `Registrars/Dispatch/Offers` | `tests/transfer-precheck-test.php` |
| The auth code and its deadline | `Transfer/Input/TransferInputs` | `tests/transfer-inputs-test.php` |
| The nameservers sent | `Transfer/Input/TransferNameservers` | `tests/transfer-dispatch-test.php` |
| The send | `Transfer/Execution/`, each registrar's `Transfer.php` | `tests/transfer-dispatch-test.php` |
| Status words | each registrar's `TransferState.php` | `tests/transfer-status-test.php` |
| Completion and its charge | `ReconciliationEvidence` | `tests/transfer-completion-test.php` |
| A rejected transfer that was sent | `Transfer/Execution/TransferRejections`, `RefundProof` | `tests/transfer-safety-namesilo-test.php` |

## Before the order

- A TLD offers transfers when **TLDs & pricing** says so, the registrar supports it for one year and its registry asks
  nothing we can't collect. Only .us may ask questions. `Offers` keeps the closed endings.
- The name must be explicitly transferable and explicitly not premium. At NameSilo a missing premium flag closes it.
- Both lock periods come from `transfer_lock_days`. Checkout reads the rule again under lock.
- RDAP answers are advice. Only a 404 from the domain's own endpoint proves that a name is not registered. A failed
  lookup stays unknown. We follow no referrals.

## The auth code

- The owner sends it by POST. It is kept encrypted, 1 to 512 bytes on one line, and never returned, logged or shown.
- It can change until payment, and then for 30 days from the payment time, to the second. That time comes from the
  first native paid record that covers the whole invoice, never from a callback. Missing evidence refuses the change.
- After a claim, a seal or a send it can no longer change.
- A paid order whose code never came closes at the deadline only with proof that nothing was ever started or sent. Then
  the money goes back once: a card share to the card, the rest as account credit (`ReceiptReturns::reserve`). A code
  that was ever saved rules this automatic return out. The name stays reserved until the credit is recorded.
- The only other automatic return needs exact proof that the request ended before its seal (`OperationTerminalProof`).
- A contact can be corrected after the deadline only when a valid code was saved before it. The request stays held for
  staff. It queues nothing, moves no deadline and opens no other field (`TransferInputs::contactsEditable`).
- A request held for another reason, a registry 404 included, accepts no new code.

## Nameservers

A transfer to NameSilo must name them, or NameSilo sets its own. `TransferNameservers` saves the registry's RDAP list on
the order before the first claim. Until there is one we ask every 15 minutes, and the customer may name them. At the
code deadline the order waits for staff. The customer's own list wins. An ending without public RDAP always asks. The
list sent is kept in the attempt's `transfer_admission`. Enom keeps the current ones and is sent none.

## The send

- Two fresh reads come before the seal. Funding, setup, settings, acceptance and the account are checked again at the
  seal and at the send. There is one transfer write, never a retry.
- Enom's `TP_CreateOrder` gets all four contacts, the lock on and renewal off. NameSilo's `transferDomain` gets a fresh
  contact, explicit privacy and `auto_renew=0`.
- The seal keeps the price, the lock rules and the expiry either read saw. When nobody could read the expiry it stays
  null, with `rdap_unchecked`.
- A registration makes at most ten registrar requests and a transfer twelve, of 25 seconds each. The last must end 270
  seconds after the start, which leaves 30 to save its answer. Sealing needs 25 of those left.
- A 404 from the registry before the seal holds the order as `transfer_not_registered`, for staff to refund.

## Completion

A status word, a charge or an expiry alone never completes a transfer. All of these must agree:

- The domain is active in our account and, at NameSilo, auto-renew is off and privacy is as we asked.
- Exactly one USD charge fits this domain, action and year, in an accepted history.
- The expiry moved by exactly one calendar year from the date saved before the send. Without a saved date, the charge
  must be exactly what we authorized and the expiry at least a year after the order was processed
  (`ReconciliationEvidence::yearAdded`). History then says that the added year was not checked.

Completion saves the charge, expiry and billing anchor in one step. NameSilo later renews the domain only while that
proof and its actual charge are there. Checks stop after five polls
(`OperationReconciliation::POLL_LIMIT`), raise an alert, and staff may restart them up to twenty times.

### Enom

- Order status 3 with detail 5 is complete. Status 2 or 3 with a listed failure is rejected. Listed pending pairs stay
  pending. Anything else is unresolved.
- A TransferOrderID is never a billing order number. Enom may bill at the send or days later, in a local time it doesn't
  name. So the order may be dated from 12 hours before the send to 14 hours after the read, and must cost exactly what
  we authorized. An expiry on the order must agree with ours. An order without one still counts, one we can't read
  doesn't.
- When no single order fits, staff record the number from Enom's list. Its cost may differ and becomes the actual
  charge. Everything else must still hold in Enom's records.
- If the reply was lost, `TP_GetOrdersByDomain` looks the order up by name. `TransferState::sentOrder` takes it only
  when it is the one order dated from 5 seconds before to 30 seconds after the send. `TP_GetOrder` must confirm it, and
  no other request may hold the number. No match proves nothing: the alert stays, and nothing is sent or refunded.
- An order made by hand with the same login, for the same name and in those seconds, looks the same as ours.

### NameSilo

`checkTransferStatus` has 28 known words, matched exactly: 9 pending, 1 that may be complete, 5 that need action, 10
rejected and 3 unknown on purpose. The list comes from the
[official WHMCS module](https://github.com/namesilo/whmcs/blob/5afe3fa4657e9c6d28235f73035eaff7b4ebc53b/namesilo.php)
and NameSilo has not confirmed it.

- `Wait Authorization Code` needs the owner's code. `Domain is Private` needs privacy off at the current registrar.
  Those and a wrong code or a locked domain wait as `transfer_needs_action` with an alert. They allow no new code or
  refund.
- `Transfer Timed Out`, `Time Out` and `Transfer price changed` stay unknown, because nobody confirmed what they cost.
- `Transfer Completed` only starts the checks above. A status `expiration` must agree with `getDomainInfo`.
- Fallback replies 301 and 302 stay unresolved and are never repeated.

## When a sent transfer fails

A rejection keeps its reservation and an alert, and no status starts a refund by itself. Staff with
`admin.domains.manage` and `admin.invoices.update` record the registrar's confirmation that this exact transfer was
finally rejected, with the charge and any refund. The request closes as `transfer_fee_absorbed`, and the payment goes
back through the same single return.

- A rejected status beside an owned domain or a charge is a contradiction. It stays uncertain with an alert.
- Once Enom reports that TransferOrderID complete, neither the answer nor `RefundProof` accepts a rejection.
- NameSilo's status names only the domain, so an older transfer may explain a completion. A reviewed case may still
  close.
- Recovery commands at NameSilo are not built, and a registrar refund needs its support.
