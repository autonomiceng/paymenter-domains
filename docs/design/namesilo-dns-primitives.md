# NameSilo DNS primitives

`NameSilo\Dns` and `NameSilo\DnsMapping` are pure adapters. The runtime's `NameSilo\Management`
uses them for DNS record changes, and each write goes through its sequence step's grant.
`DnsMapping` is deliberately outside `RegistrarRequest`; existing clients and
transports refuse it.

`Dns::inventory(body, domain)` returns `state` (`complete`, `partial`, `unknown`)
and `records`. Bind the supplied body to the requested account/domain before use.
An explicit `resource_record: []` proves an empty inventory. So does the reply NameSilo sends when
no record is left: code 300, detail "No DNS records associated with this domain" and nothing else.
Every other missing or unusable list is unknown. Malformed siblings, duplicate IDs, unrecognized fields
or metadata, and the 50-row bound prevent completeness. Valid rows survive partial
lists. Duplicate JSON object keys invalidate the response instead of overwriting
facts silently. Only complete inventory can be a sequence preimage.

Rows use shared `name`, `type`, `address`, `mx_pref`, plus `record_id` and `ttl`.
Owners are relative (`@` for apex); CNAME/MX targets have a root dot. TXT bytes and
CAA wire text are retained up to 2048 bytes without control bytes: a value with a C0
byte (tab, newline) or DEL is refused, so its row prevents completeness. CAA requires a flag/tag/value triplet, with an unsigned
8-bit flag, alphanumeric tag and nonempty value (which can contain colons); malformed
CAA prevents completeness while valid siblings survive. SRV retains its wire value (`weight:port:target`), with
`priority`, `weight`, `port` and `target` beside it. NameSilo keeps the priority in `distance`
(measured on OTE on 2026-12-22). The editor writes flags 0 and 128 with tags issue, issuewild and iodef. Other CAA records stay read-only. What a record may hold is in `Management/Records/DnsRecord`. Unknown types cannot produce a
complete inventory. These server-side facts are not public DTOs or log content.

`DnsMapping::listRecords/add/update/delete` build documented per-record commands.
Builders accept A/AAAA/CNAME/MX/TXT/SRV/CAA, require explicit TTL, and send `rrdistance`
only for MX and SRV. NameSilo stores priority 10 when it is left out, also on an update. Shared unrooted owners are always relative, including names ending
in the zone name. A root dot explicitly marks in-zone absolute builder input.
Provider inventory owners are absolute with or without a root dot and have the
zone suffix removed exactly once. Apex maps to empty
`rrhost`. Updates require an observed ID, preserve type and omit undocumented
`rrtype`. A type change needs separate sequence deltas: the new record is added before the old one is
deleted, so a refused step leaves the old one working. The delete goes first only for a CNAME on the same
name, the same record again or a full list. IDs are opaque alphanumeric
strings, TTL is an unsigned 31-bit value, and MX preference is unsigned 16-bit.
These are local bounds, not proven provider acceptance limits.

`Dns::acknowledgement` parses original mutation responses into `RegistrarResult`.
Success is an acknowledgement, never current-state confirmation. Add/update must
return an ID, and update must return a different ID. Nonstandard, malformed or
lost replies remain unknown; no result authorizes replay. `Management::settle` decides whether an unknown reply was
a [refusal](api-contract.md#refused-records), from the exact reply and the list read after it. Delete has no new ID.
Independent inventory retains replacement IDs and TTL and preserves duplicate
content under distinct IDs. The [sequence](management-sequence.md) establishes unique readback,
rechecks ownership/configuration/preimage, and pauses ambiguous steps without
rollback or replay. An empty inventory proves final-record deletion;
an unread one cannot.

Evidence: synthetic `namesilo-dns-{inventory,mapping,readback}-test.php` fixtures,
based on saved dnsList/Add/Update/DeleteRecord schemas. They establish no
provider acceptance.
