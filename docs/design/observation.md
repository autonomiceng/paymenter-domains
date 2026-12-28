# Account observation

Provider vocabulary stays in each adapter.
Observation runs on the runtime schedule, with no schedule, sender or routes of its own, and turns no
processing on.

`ObservationWork` scans immutable accounts directly. Durable turns rotate even when
an account has a backlog or fails. Each account turn discovers at most 25 holdings and
claims the oldest due names one at a time. After dispatch, billing and reminders,
both queues share 30 seconds across accounts to start new groups. Each group keeps its own
request timeout and saves its result. The last queue to start yields first place next turn. Each claim
expires after 300 seconds. The two queues stop at 40 reads per account minute. That
leaves eight background reads at Enom, or eight for search and twelve for checkout at
NameSilo. When both queues are due, a holding turn gets up to 25 reads and sale facts
get 15. Either can use all 40 when the other queue is empty. When a sent request
needs a check, routine work stops at 23 to leave a full 25-read check in the 48.
A failed read or timeout ends that holding turn. After each backoff the retry
follows healthy names in order of due time. New worker instances retain
cursors, due dates, attempts and leases. Holdings use their original account regardless
of current seller. Spending pauses do not prevent otherwise authorized account reads.

`DomainObservation` gathers real adapter facts outside transactions and rejects changed
holding/native/account/settings/evidence stamps before saving encrypted projections.
Both lock windows defer while a running operation has a live lease or a queued management
claim exists; background projection saves cannot invalidate in-flight management grants.
It never invokes financial reconciliation/completion, changes operations, confirms expiry,
activates services, advances billing anchors, refunds, releases reservations or sends writes.
Unknown facts remain null. Transfer terminal status is diagnostic only, even with charge facts.
Missing Enom TransferOrderID has no guessed domain-only recovery.

Completion of register/transfer atomically records pending follow-up. An acquisition-key work phase preserves
exhausted pending history. Three owned, consistent snapshot observations mark it observed, with five-minute
follow-up spacing; ordinary active refresh is daily. This is observation progress, never fulfillment
acceptance. Healthy exact transfer Pending has a distinct seven-day/28-read window with six-hour cadence,
conditional on every required pending-domain/history read succeeding. Original operation poll/resume evidence
remains untouched. Other unresolved facts stop after five reads. Domain and history reads stop at the first
failed wire result, including partial logical reads; record families are read one by one (below). Read failures hold immediately. Local admission refusals or
discarded stale results defer for 60seconds without spending failure tries or resume budget. Internal explicit
resumes append a safe reason and allow at most 20 per job, preserving the original pending window.

Independent durable positions scan actual accounts and due rows for holding,
paid returns, complimentary closures and transfer timeouts. Each row's position
commits before owned work; selection does not authorize credit, expiry or a read.

Separate management correction operations freeze the original key, generation and named
section alongside desired input; actual current funding/holding/input checks remain in
management authority. Appended readback entries retain the same link. Projections report
unresolved or readback-confirmed-awaiting-review, never automatically closed. The original
attempt's `corrections` evidence stays as recorded. Confirmed management reads project
section facts in durable domain readback sequence (including equal-clock/reverse-execution
requests) and merge known glue hosts; unknown/missing sections are never invented.

`AccountReadBudget` is an optional per-wire RequestContext port used by both read clients
and named management reads. Admission is locked on the account. NameSilo publishes its pace: 60
wires a minute across origins, `/api` with one active request and one-second start spacing,
`/apibatch` with two active requests.
Enom publishes no rate. Shoppers and staff there get the account's Calls per minute (600 by default)
and one place for each 75 of them, at least two; search gets four fifths of both, so cart and checkout
keep the rest. Background reads have one place and a count of their own, 48 a minute,
kept as notes beside the leases. They run one at a time because the outage wait counts failed ones in
a row. They pause for two seconds when a search finds every place taken. One storefront search is one
place: its lease lasts until shortly after the search deadline while up to six full Checks run at
once, each charged to the minute as it starts. Each wire
uses its remaining deadline and at most 25seconds; 30-second leases retain crashed slots.
Failure releases concurrency but consumes quota. No waiting, network retries or quota refunds.

A correction without a frozen link stays unresolved, and original attempts are never changed. Reads without a
sequence number sort by time, then ID.

## Initial record inventory

The optional `OwnerPorts` on `DomainObservation` injects the accepted named discovery port; absent composition
does not produce a record inventory. Account-fair work and 25-wire/250-second contexts budget all
domain and record reads together; the runtime schedule (`Installation/Runtime/Runtime`) runs that work. Enom uses the GetDomainInfo identity, GetHosts, GetDomainSRVHosts, GetDnsSec and
CheckNSStatus parsers. NameSilo (`Registrars/NameSilo/ObservationReader::discover`) reads
nameservers, flags, contacts and its complete registered nameserver list (`listRegisteredNameServers`); it reads
DNS records (`dnsListRecords`) and DS records (`dnsSecListRecords`) on any nameservers, since NameSilo keeps both
while others answer (measured on OTE). A contact field returned blank is an answer at both registrars: the read is
finished, and `SavedContacts::missing` names the field to the customer and staff. A field or role left out is not. At both registrars one family's answer says nothing about another: an
answer we can't use leaves only that family unread, holds the domain with the first such failure, and the other
families are still read and kept (`ReadFailure::family`). A lost connection, a refused account or a used up budget
ends the read. CAA records at Enom keep DNS unread until they are gone, so another family's failure, which is retried,
explains the hold first. Enom cannot list glue hosts; at most 13 known hosts are refreshed in rotating order, with confirmed local history retained as
partial across unrelated or child-host read failures. A failed record/child read sets an identity-bound
encrypted `observation.record_hold` with reason/time. Later daily ownership/expiry/drift reads continue but
skip record discovery. `HoldingObservationWork` and `HoldingReadRetry` decide when a held read runs again: bounded
automatic retries after provider errors, a wake once repaired account settings verify, and the audited staff resume,
which restores the retry budget. A complete successful record read clears the hold. Only exact absence removes a
child host. Enom never claims complete glue discovery.

Encrypted `observation.records` contains domain/name/provider/account/server/generation,
provider domain ID, observation time, readback sequence watermark and per-family state.
Only explicit complete record lists (including positively proven empty) unlock DNS/SRV.
Unknown/malformed/failed families replace prior completeness; stale identity is discarded.
Later sequenced management readbacks overlay the observation; older or ambiguous
reads cannot replace it. Live dispatch still independently verifies the whole-list preimage.
No billing anchor, confirmed expiry/revision, operation or financial authority changes.

A page reads what still matters, whatever the length of the history. A free change that ended
is kept for History alone, so page checks read only open requests, those that concern money and
the last auth code email. Above 100 of these the forms stay closed and staff read what to do.
Staff review stamps skip the same rows on the page and at the save. The saved record lists need
only the ten changes per action that were confirmed last, because changes to one setting run in
turn and each reads the whole setting back. Ten cover a staff correction of the contacts, one change
per role. The time of confirmation counts, not the id: a change put off can end after a later one.
Child hosts keep their newest read apart. When the last confirmed change of an action is newer than
the inventory and can't be read, the DNS, SRV and DS lists stay closed until the next complete read. History shows the 100 last changed requests and correction projection caps
100. These GET checks use no row locks, including credential settings; POST/consume retain the
ordered locking protocol and read the whole history. Above 50 known child hosts, refresh skips record
discovery/publication and holds only the record stage for explicit resume. Healthy domain
observations keep their schedule even after the 20-resume budget is exhausted. It never
advances a record watermark past omitted child-host evidence. Record quota deferral saves
successful domain facts and leaves inventory unchanged.

A wholly failed primary observation leaves the saved inventory and successful fact timestamps intact.
Separate identity-bound `record_failure` evidence blocks DNS/SRV whole-list forms and owner POSTs;
it survives staff resume and clears only when new record inventory is saved. The current record hold
stops discovery until resume, including when the primary failure follows an existing partial-record hold.
Healthy primary reads with failed record families retain the complete/unknown publication rules above.
