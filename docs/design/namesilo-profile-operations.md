# Durable NameSilo profile operations

Dormant, explicitly injected service; no writer factory, runtime registration or activation.

`ProfileContactOperations` runs the funded parent acquisition's `contact_profile` step (sequence 0,
before the purchase step) through `OperationWriter`, and `ProfileAttempt` reads it. There is no child
operation or local contact catalogue. The immutable holding owner, account, generation, payload digest
and parent claim in the first attempt's claim bind every attempt of the step. The writer changes the
ledger under the operation lock; provider work runs outside transactions.

A separate management reservation admits exactly `contactAdd`, without monetary spend. The
profile seal and its one-use grant commit before transport. Purchase reservations remain
separate. Contact creation never borrows the parent's purchase seal or grant.

A returned ID is retained as the attempt's reply before readback, even after the seal's lease ended. A reconstructed worker can read only that ID, prove
all normalized fields and non-default status, then verify the ID on the original operation.
Reconstruction requires the unchanged, still-live funded parent claim; this service neither
reclaims a held acquisition nor installs a recovery runner.
Purchase proof expires after 120 seconds. Each exact readback appends a dated observation.

NameSilo can return the same contact ID for several domains. The first operation to verify it
keeps the unique server and profile fingerprint. The encrypted account index key is independent
of APP_KEY. A later operation leaves its fingerprint null and must match the first operation's
account and immutable holding owner at verification and on every use. Each operation still needs
its own creation reply and exact readback. An edit uses `contactAdd` and `contactDomainAssociate`
for the selected domain and roles. It never updates a shared profile in place.

Unknown execution (a sealed attempt with no reply, or the worker's unknown reply) holds because no returned ID exists.
A paid registration whose contactAdd got the worker's unknown reply retries once, a day later
(`ContactStepRetries`, Ilya Dec 17). `OperationWriter::retryProfile` saves the one retry row,
retires the unanswered attempt with its evidence and claims the next. That worker first reads
`contactList` and adopts a non-default contact with exactly the order's details, so a lost reply
never leaves a duplicate; only when none matches does it send `contactAdd` again. A second unknown
reply holds for staff Cancel and refund. Staff Release never retries an unanswered step.
A sealed attempt proven locally unsent retains that proof and seal; it holds because no
replacement-attempt policy authorizes another contact mutation, and it cannot replay. Pre-seal reservation refusal leaves an unsealed claim; once its lease ends a fresh claim with the
same binding replaces it. An expired sealed worker without returned identity stays possibly sent. Known created
identities survive failed readback or changed parent authority; they never authorize purchase
without current funded parent authority and fresh exact readback.

NS4d owns renewal, management and auto-renew operation assembly. Writer factory/A11 synthetic
installed route assembly and NS5 activation remain later work; connected acceptance is NS18.
