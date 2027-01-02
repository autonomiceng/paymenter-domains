# Reading domains at the registrar

For changes to scheduled reads, the saved DNS lists or a registrar's calls a minute. The job that runs them is in
[background work](../runtime.md).

| To change | Start at | Test |
| --- | --- | --- |
| When a domain is read again | `Holding/Observation/HoldingObservationWork`, `HoldingReadRetry` | `tests/observation-test.php` |
| What a read saves | `DomainObservation`, `ObservationProjection` | `tests/observation-test.php` |
| The saved DNS, SRV, DS and glue lists | `ObservationRecords`, each registrar's `ObservationReader` | `tests/observation-records-test.php` |
| Calls a minute | `Registrars/Accounts/AccountReadBudget` | `tests/registrar-down-test.php` |

## What a read may change

It saves what the registrar said, encrypted, and nothing else. It never completes a request, confirms an expiry, starts
a service, moves a billing date, refunds, releases a name or sends a write. What was not read stays null.

- Reads run outside transactions. If the domain, account, settings or evidence changed meanwhile, the result is dropped.
- Both lock windows wait while a request has a live lease or a change is queued, so a read can't spoil its grant.
- A domain is read at the account it is held in, whatever the registrar for new orders is. Paused sends don't stop it.
- A later confirmed change overlays the saved list. An older or unclear read never replaces a newer one.
- Corrections after an order link to it and show as open or confirmed, never as closed by themselves.

## When

- An active domain is read daily. After a registration or transfer, three reads five minutes apart must agree first.
- A pending transfer that reads cleanly gets seven days or 28 reads, every six hours.
- A failed read stops that domain's turn. It is tried again after a growing wait, behind healthy names. Other unsettled
  facts stop after five reads.
- Our own limits or a dropped result put a read off for 60 seconds and use up no try.
- **Sync now** asks for one read of an active domain. Scheduled reads that stopped need **Resume sync**, up to twenty
  times for one job, with a recorded reason. [What staff see](../support.md#when-a-read-stopped).

## Calls a minute

`AccountReadBudget` counts every call under the account's lock. A failed call stays counted. Nothing waits or retries
inside it.

- **NameSilo** publishes its pace: 60 a minute over both routes, `/api` one at a time and a second apart, `/apibatch`
  two at a time. Search and background stop at 48, which leaves 12 for cart and checkout.
- **Enom** publishes none. Shoppers and staff get the account's **Calls per minute** (600) and one place for each 75, at
  least two. Search gets four fifths of both. Background reads have their own place and their own 48.
- Scheduled domain and price reads stop at 40, or at 23 while a sent request needs a check of 25. When both are due a
  domain turn gets 25 and prices 15.
- A search holds one place while up to six checks run. Background reads pause two seconds when search finds no place.
- After calls without any answer the account waits: tests go out after 1, 2, 4 and 8 minutes, then every 10.

## The saved DNS lists

Only a complete list, or a proved empty one, unlocks editing. The write still compares the registrar's list again.

- Each family stands alone. A DNS, SRV, DS or glue answer we can't use leaves only that one unread, and the others are
  kept. A lost connection, a refused login or an empty budget ends the read.
- A failed family sets `observation.record_hold` with the reason. Later daily reads go on without records until a retry,
  repaired settings, **Sync now** or **Resume sync** clears it. A failed main read sets `record_failure` as well, which
  closes the DNS forms until a new list is saved.
- NameSilo lists DNS and DS records on any nameservers, and all glue hosts.
- Enom can't list glue. We refresh up to 13 known hosts in turn and never call that list complete. Above 50 known hosts
  the record stage stops until staff start it. Only an exact "does not exist" removes one.
- CAA records at Enom keep the whole DNS list unread until they are gone.
- A contact field returned blank is an answer, and `SavedContacts::missing` names it. A field left out is not.

## What pages read

Pages read open requests, those about money, the last auth code email and the ten changes per action confirmed last.
Ended free changes are kept for History, which shows the last 100. Above 100 open or money requests the forms stay
closed. When the last confirmed change is newer than the saved list and can't be read, the lists close until the next
complete read. Pages take no locks. A save takes them and reads the whole history.
