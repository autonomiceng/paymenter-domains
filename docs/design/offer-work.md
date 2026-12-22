# Account offer work

`OfferScheduler` rotates accounts once for holding reads and catalogue work. `FeedTurn` runs one
claimed offer turn; `FeedQueue` owns locked edits of the checkpoint on the account. The holding
queue remains for holding rotation. There is no offer enrollment, separate rotation or publication wake.

- `sync(binding, origin)` coalesces manual and daily feed requests without resetting backoff.
- Facts hints target discovered endings, including unpublished unpriced suffixes. Warm facts are
  reused; unknown facts never authorize selling. Concurrent changed hints survive a turn's save.
- Local republication scans stale revisions each turn, independently of feed or facts deadlines.
  Status reports safe progress and failures; it never schedules work.

Each turn scans at most 25 offers for local publication, publishes at most 25 buffered endings,
and reads at most one provider group. Facts may be read while a buffer drains; when both reads
are due they alternate. One account's failure does not interrupt another.
The feed/request bounds are 5,000 suffixes and an 8 MiB encoded ordered feed buffer.
Only `Writer::apply` publishes costs, facts and discoveries. Observations retain their own timestamps.
When a price read moves only the ages of a published ending's costs and facts, and `Projection` finds its plans, fees
and prices right, `apply` saves the ages and stops there: no revision, audit or cache clear. Such endings don't count
towards the 25. A turn stops draining 60 seconds before its lease or the runtime tick ends, so it can save its checkpoint.
Feeds repeat daily; lazy facts repeat at expiry. Deferrals retry after 120 seconds without an attempt;
failures back off 120/600/3,600/21,600 seconds. Unsupported readers have no retry deadline.

Whole validated feeds and their success are saved together before publication. A restart replays
unacknowledged commands with their original timestamps; equal observations do not change
revisions or audit. Sync during provider reads coalesces; Sync after saved success is retained.
A fresh claim token replaces an expired claim after 300 seconds. Binding, credential revision,
catalogue generation and lease are rechecked after reads and under Writer locks, including saves.
Only changed credentials or generation discard an obsolete buffer; stale work releases only its own claim.

`OfferPorts` composes existing admitted transports and checks credentials before each physical read.
Interactive and background catalogue requests share our 30% daily call allowance and 25-read
account minute budget; the entire read group reserves headroom. Each wire admission enforces
the daily share atomically, including all origins' usage. Other background consumers retain their
half-day share and checkout retains its interactive allowance. No provider I/O holds database locks.
Offline SQLite proofs use real Writer transactions and synthetic replies; MariaDB verifies two
connections cannot start overlapping feeds. Neither proof confers provider acceptance.
