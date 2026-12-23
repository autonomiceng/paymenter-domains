# Enom TEST owner management

Before extension boot, set `domains.enom_identity.environment=test`,
`domains.enom_catalogue.enabled=true` and `domains.enom_writes.management=true`
with strict boolean flags. Restart web and queue workers. Registration and renewal
remain independent. The Registrars page requires the positively verified TEST account,
processing and an audited, encrypted fingerprint/protocol-bound management review.
Revoking that review stops new changes; retained attempts can still reconcile while
the deployment opt-in remains on.

Only nameservers, registrar lock, DNS, SRV, DS and glue are composed. DNS/SRV/DS also
require the existing `domains_dns_tools` server setting, default false. Complete,
current initial inventory authorizes whole-list editors; dispatch independently
checks ownership, provider ID and preimage. Unknown or partial readback cannot
claim success or expose destructive forms. With management accepted for
the account, Enom TEST also accepts adding, updating and deleting a glue record.
Other actions remain unavailable.

Every physical request counts against the per-login Enom TEST send limit
(`domains.enom_test_sends_per_day` and `domains.enom_test_sends_per_minute`). The count
is taken right before transport and never refunded. The write is marked sent only after
that. Any error before the mark stays held and definitely unsent: our limit, a deadline or a database error. The owner can submit a fresh request when capacity remains. A consumed/lost-response write remains uncertain, with read-only
reconciliation, no resend and no automatic credit.

The installed ZIP scenario uses offline synthetic XML through existing reviewed
protocol objects. It exercises strict gates and independent review, fingerprint and
protocol drift, page silence, current ownership/ID, initial inventory, NS/lock and
DNS/SRV/DS readback, duplicate intent/worker, cap refusal, partial inventory, revoked
acceptance, lost replies, a separate PHP restart, unchanged native money and
redaction. These fixtures establish composition; actual TEST management, disposable
zone/public DNS behavior and production database concurrency require a provider run.


`management-deadline-test.php` shares one native holding across six named entry and claim-wait cases.
It also covers late preparation, the retained paid acknowledgement and expiry of a read deadline.
`management-read-contention-test.php` interleaves two readers with spare budget. A live claim
blocks its competitor. After expiry, its successor confirms the change once and owns the saved readback.
`management-send-recovery-test.php` covers retained envelopes with unknown earlier usage, audited
recovery, pacing and restart. `management-durable-sequence-test.php` proves separate DNS step seals,
preimage and record identity across a partial batch and retry.
