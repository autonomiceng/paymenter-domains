# Durable NameSilo profile operations

Dormant, explicitly injected service; no writer factory, runtime registration or activation.

`ProfileContactOperations` owns the encrypted `contact_step` on the funded parent acquisition.
There is no child operation or local contact catalogue. The immutable holding owner, account,
generation, step key, payload digest and parent claim bind the contact attempt. The writer compares
and changes the step under the operation lock; provider work runs outside transactions.

A separate management reservation admits exactly `contactAdd`, without monetary spend. The
profile seal and one-use dispatch marker commit before transport. Purchase reservations remain
separate. Contact creation never borrows the parent's purchase seal or grant.

A returned ID is retained before readback. A reconstructed worker can read only that ID, prove
all normalized fields and non-default status, then verify the ID on the original operation.
Reconstruction requires the unchanged, still-live funded parent claim; this service neither
reclaims a held acquisition nor installs a recovery runner.
Proof expires after 120 seconds and is refreshed by readback alone. A nullable unique server/profile fingerprint on the operation prevents another command from
claiming that provider ID. The encrypted random account index key is independent of APP_KEY.

Unknown execution holds because no returned ID exists and account inventory cannot safely
identify which contact was created. A sealed attempt proven locally unsent retains that proof
and seal; it holds because no replacement-attempt policy authorizes another contact mutation.
Neither outcome can replay. Pre-seal reservation refusal leaves a ready step eligible for fresh
admission. Expired sealed workers without returned identity become uncertain. Known created
identities survive failed readback or changed parent authority; they never authorize purchase
without current funded parent authority and fresh exact readback.

NS4d owns renewal, management and auto-renew operation assembly. Writer factory/A11 synthetic
installed route assembly and NS5 activation remain later work; connected acceptance is NS18.
