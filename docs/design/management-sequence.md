# NameSilo DNS and DS record changes

For changes to how NameSilo's DNS and DS records are written. NameSilo takes one record per call, so one save becomes
a sequence of up to 50 steps. Enom writes its whole list and uses no sequence. The page and the switch rules are in
[DNS](dns.md).

| To change | Start at | Test |
| --- | --- | --- |
| The steps of one save | `ManagementSequence`, `Registrars/NameSilo/DnsSequence` | `tests/namesilo-dns-sequence-plan-test.php` |
| Reading a DNS list | `Registrars/NameSilo/Dns` | `tests/namesilo-management-sequence-test.php` |
| Writing a DNS record | `Registrars/NameSilo/DnsMapping` | `tests/namesilo-management-sequence-test.php` |
| DS records | `Registrars/NameSilo/Ds`, `DsMapping` | `tests/namesilo-dns-editor-test.php` |

## One save

1. `plan` reads the complete list outside locks. The save freezes that list, the wish and the steps in the request's
   encrypted policy, if the domain has not changed meanwhile. The same request key gives back the same sequence.
2. Each step is its own request with its own single send. The last one carries the customer's request number.
3. A step runs only after the one before it is proved by a fresh complete list, which is its starting point.
4. The list after a step must show exactly that change, with every other record kept.

One worker run does one step. Rules:

- A refused step ends the whole save (`ManagementSequence::refuse`). Confirmed steps stay, the rest closes unsent and a
  new save is accepted at once. What counts as a refusal is in [refused records](api-contract.md#refused-records).
- An unknown or possibly sent step is only read. Nothing rolls back or repeats it.
- A failed unsent step, or a changed configuration while the next step is queued, lets the remaining work close.
- `ManagementSequence::deciding` finds the step that says how the save stands, for the form, the domain page and
  History. History shows one row per save.

## Reading DNS

`Dns::inventory` gives `complete`, `partial` or `unknown`. Only a complete list can start a sequence.

- `resource_record: []` is an empty list. So is code 300 with only "No DNS records associated with this domain".
- Duplicate IDs or JSON keys, unknown fields or types, a malformed row or more than 50 rows make the list incomplete.
- A TXT or CAA value with a tab, newline or other control byte, or over 2048 bytes, does too.
- A missing record in an incomplete list never proves that it is gone.

## Writing DNS

- Names are relative, and the domain itself is empty. CNAME and MX targets end in a dot.
- Every write sends a TTL. MX and SRV send `rrdistance`: NameSilo uses 10 when it is left out, also on an update. An
  SRV value is `weight:port:target`, and its priority is the distance.
- CAA is editable with flag 0 or 128 and tag issue, issuewild or iodef. Other CAA records stay read-only.
- An update needs the record's ID, keeps its type and must return a new ID.
- A type change adds the new record before it deletes the old one, so a refusal leaves the old one working. The delete
  goes first only for a CNAME on the same name, for the same record again, or for a full list.

## DS records

A DS change is a sequence of one step. `Profiles::of($registrar)?->dsTypes` lists the algorithms and digest types a
registrar takes. The form offers only those, and a saved record can always be removed.

- A record has no ID. Its four values name it.
- Adding one that is there, or removing one that isn't, is refused. Removing the last one needs `confirm_last_delete`.
- The registrar's own DNS doesn't sign, so an add stops while even one nameserver is the registrar's
  (`RegistrarProfile::unsigned`).
- Some endings take public keys instead, and NameSilo doesn't say which. A listed row without a digest means that:
  `Ds::keyRecords` stops before any write and the customer reads `DsState::KEY_RECORDS`. We have not seen one on OTE.
- Only a JSON list or the exact "no DS records" reply is complete. Digests have 40, 64 or 96 hex characters for types
  1, 2 and 4.
