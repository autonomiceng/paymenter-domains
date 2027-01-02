# What is kept and for how long

For questions about deleting data, and for changes to the event sweep. Code: `Domains/Holding/Retention/EventRetention`.
Test: `tests/retention-guards-test.php`.

| Record | Kept |
| --- | --- |
| Invoices, payments, tax and registrar requests | At least seven years. Nothing deletes them automatically. |
| Finished ordinary events and reminder receipts | Active for 13 months, then encrypted and cold. Details go three calendar years after the event. |
| Keys that stop a second notice or approval | Always, without the details |
| Unfinished sends, staff claims, staff changes of a customer's Auto-renew, [approved renewals](checked-changes.md#checked-renew-now) | Active, as evidence |
| Events we can't read, date or recognize | Kept as they are |

A notice with a key starts its three years when it is closed (`Audit::closeNotice`). After the details go, a key that
names no customer keeps a digest to compare with.

The sweep looks at up to 100 events a turn and changes each in its own transaction. It can't touch money tables.

## Deleting a customer

Deleting a customer with no domain history removes their events and contact details in the same transaction. Used keys
stay, without a name, number, actor, time, details or digest.

Paymenter deletes a customer's invoices with them. So Domains refuses the deletion while invoices, domains, services or
registrar requests exist. Anonymizing such a customer is not solved yet.

The installer refuses incomplete history, and a rollback never drops history or keys.
