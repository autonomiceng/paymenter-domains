# Domains retention

Policy approved 2026-11-11. Money, tax and registrar-operation evidence is retained for at least seven years and never deleted automatically. The sweep has no financial-table deletion path.

The runtime examines at most 100 rows per family, resumes by primary key and wraps. Each cold transition or payload expiry commits in a row transaction.

Completed audit events and reminder receipts remain active for 13 calendar months, then become cold encrypted history. Cold payloads expire three calendar years after the event. Events keep their opaque replay keys; non-owner review keys keep a comparison digest. Reminder receipts still use the separate retention tables and their replay keys.

Unresolved sends, financial evidence, registrar operations and staff replay claims remain active.

Events have a UTC occurrence time and encrypted details. Only known ordinary events with a proven instant and readable details become cold. Unknown events, malformed dates, unreadable events and missing ownership remain retained. Reminder classification issues remain listed in `domains_retention_marks` (`reason IS NOT NULL`), ordered by `(family, source_id)` for bounded inspection.

Customer deletion removes the owner's active and cold event history, contact profile, retained contact properties and cold reminder history within the native deletion transaction. Any owner-scoped replay key survives without subject, actor, time, details or comparison digest.

Paymenter cascades native invoices when deleting a user. This extension therefore refuses native deletion when invoices, holdings, routed services or registrar/profile-operation evidence exist. It cannot complete the requested invoice-bearing customer deletion with only retained name/email without a separate native financial-retention boundary. No invoice, payment, snapshot or uncertain operation is cascaded by this change. This is a remaining policy gap, not completed customer anonymization.

The additive migration verifies all retained tables and refuses partial or unrecorded history. Rollback refuses to drop history or replay protection.
