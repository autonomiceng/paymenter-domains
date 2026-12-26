# NameSilo DS records

Both registrars follow the same DS process. We send the change, the registrar accepts or refuses it, and we read
the list back. No setting says which TLDs take DS records. `Profiles::of($registrar)?->dsTypes` lists the algorithms
and digest types each registrar takes. The form offers only those. A record already at the registrar can always be removed.

NameSilo has two input modes, DS and [public key](https://www.namesilo.com/support/v2/articles/domain-manager/ds-records),
and doesn't say which TLDs use which. A listed row without a digest means public keys. `Ds::keyRecords` finds it before
any write, and the customer reads `DsState::KEY_RECORDS`. We have not seen such a row on OTE yet.

## Wire

`dnsSecListRecords` sends `domain`. `dnsSecAddRecord` and `dnsSecDeleteRecord` send `domain`, `digest`, `keyTag`,
`digestType` and `alg`. A record has no ID: the four values name it. `DsMapping` stays outside `RegistrarRequest`, and its
diagnostics leave out the domain and the values.

`Ds::inventory` says complete, partial or unknown. Only a JSON list or NameSilo's exact "no DS records" reply is
complete. Duplicate keys, extra fields, malformed rows or another envelope are not. Digests have 40, 64 or 96 hex characters
for types 1, 2 and 4. Bounds: 50 rows, 1 MiB, JSON depth 24.

## One change

A DS change is a [sequence](management-sequence.md) of one step:

- `plan` reads the list. It refuses to add a record that is there, to remove one that isn't, and to remove the last one
  without `confirm_last_delete`, which carries the answer of the form's confirm step.
- `prepare` checks the current nameservers in the ownership reply before an add. The registrar’s own DNS does not sign the zone, so an add stops there. For either action, it reads the list again and stops if it changed.
- `observe` proves the exact change with every other record kept (`Ds::confirm`). An acknowledgement alone proves nothing.
  A refusal ends the request once the complete list is still the one it started from.

On OTE, algorithm 15 with digest type 4 was added, read back and removed as the last record on a `.com`. OTE accepts
only NAMESILO.COM nameservers, so the domain was on NS1 and NS2.NAMESILO.COM. A set with even one of the registrar's own nameservers
counts as unsigned (`RegistrarProfile::unsigned`).
