# Domain management

For changes to an owned domain: nameservers, contacts, lock, privacy, DNS, DS, glue and auth code email. Read this
before you touch `Domains/Management/` or a registrar's `Management.php`.

| To change | Start at | Test |
| --- | --- | --- |
| Who may ask, and what is frozen | `DomainManagement::request` | `tests/management-test.php` |
| Enom's writes and readback | `Registrars/Enom/Management.php` | `tests/management-records-test.php` |
| NameSilo's writes and readback | `Registrars/NameSilo/Management.php` | `tests/management-namesilo-test.php` |
| NameSilo's one-record steps | [Record sequences](management-sequence.md) | `tests/namesilo-management-sequence-test.php` |
| The DNS page, nameserver switches | [Nameservers and the DNS page](dns.md) | `tests/nameserver-page-flow-test.php` |
| Changes approved in another extension | [Checked changes](../checked-changes.md) | `tests/checked-dns-change-test.php` |
| A refusal | `RefusalKind`, `Management::settle` | `tests/management-refusal-test.php` |

## From request to result

1. `DomainManagement::request` checks the current owner, or staff with `admin.domains.manage` under lock. It freezes the
   actor, reason, input, account and generation under an idempotency key. Unsupported or unknown actions are refused.
   The account needs its management feature (`WriteFeatures`) and **Registrar requests** on. Today's registrar for new
   orders doesn't matter.
2. Preparation reads the registrar outside locks. Then everything is checked again and sealed once.
3. `consume` commits the seal, the funding check and the account's slot together, just before the one write.
4. Every write is proved by a fresh read of its section. The facts are kept encrypted as `management_readback` rows.

Staff edits use the owner forms' path (`ManagementForms`), so they meet the same checks. History names the staff member
and the customer sees Staff. The audit reason comes from who acts, never from the caller.

A change never moves the domain's expiry, the native service's expiry or the renewal billing anchor.

## Never send twice

- After the seal a request is only read, whatever happens. No scheduler replays it.
- Twenty fast checks come first. After that one recovery read goes out every six hours at most, or after fifteen
  minutes when staff use **Check status**. The interval is spent before the read, even if it fails.
- An expired worker that had sealed leaves the request uncertain. One that had not leaves it held and unsent.
- Before the seal, a busy slot or our own call limit keeps the request queued and uses no try. A failed preparation is
  tried again after 15 minutes, up to five times. Then it needs a decision.
- Staff can close an uncertain change so that it stops blocking the domain. That never proves it was unsent, and it
  allows no refund or second send.

## What blocks what

- Queued, held and unpaid unsent changes don't block a renewal. A sent change without an answer blocks its own domain
  only, never another one.
- A documented refusal ends the request when the readback doesn't show the change. It stops blocking at once.
- An auth code email without a confirmed reply holds only contacts, lock, privacy and another email. It closes as not
  confirmed ten minutes after it was sent, and nothing is sent again.
- A renewal the registrar accepted holds no change. One with an unknown reply holds them all. An unanswered change does
  not block a paid renewal's own correction that turns registrar auto-renew off.
- A new choice for the same setting closes an older unsent request. Sent work finishes first. DNS and SRV count as one
  setting and are the exception: each save holds a whole list, so a new one waits for the earlier change.

## The account's slot

Changes, orders and renewals share one slot per account. A paid order keeps it for the whole interval. A free change
gives it back when its answer is recorded with ten seconds or more left; otherwise it runs out. A change still queued
after its run comes back once, a second after the slot ends. Each scheduler pass wakes unsent changes first, newest
first.

## Immediate saves

Nameservers, lock, contacts, DNS and auth code email are saved, then run after the response with a 75-second budget.
No worker is needed, but the minute scheduler picks the request up if that process dies. Both pages poll our own
database every two seconds, and every ten after thirty seconds. Polls never call a registrar. Saved doesn't mean that
DNS caches have changed.

## Privacy

Enom sells privacy (`PrivacyMode::Paid`), so we don't offer it there and only toggle a service that already exists.
NameSilo's is free and needs no invoice. Checkout saves the choice on the domain and the order. A transfer that arrives
without the requested protection gets one free correction. Extra protection stays on. Only a confirmed customer change
updates the saved preference.

## Auth code email

Enom mails the registrant, NameSilo the administrative contact. Accepted means accepted for sending, never delivered.
No code is ever returned, shown or logged. Our own ten-minute wait covers owner and staff requests and is checked again
just before the send.

## Enom

- Only these changes go out: nameservers, contacts, lock, privacy on or off, forwarding, auth code email, DNS, SRV, DS
  and glue. Turning auto-renew off at Enom goes out only as the correction of an order (`Management::checkChange`).
- Contacts: Enom accepts a write to a role it reports as `NotCollected` and keeps nothing. A one-role change read back
  that way ends rejected. The owner form sends all four roles.
- Nameservers: an empty list is invalid. A reset to Enom's own DNS is an explicit `use_default`, read back as its
  `.name-services.com` set.
- SRV: one call replaces the whole list only if every saved HostID is reused before a new row goes without one. Enom
  keeps a record whose ID is left out (`Enom/SrvRecords`).
- Glue: only the exact "Error 545 - Name server does not exist" reply proves a host is absent. A refused add or delete
  reads the host, and one already as asked is done. An add that finds another address ends as `glue_host_exists`, any
  other refusal as `management_provider_refused`, and an edit of a missing host ends unsent as `glue_host_gone`.

## NameSilo

- Interactive calls use `/api`, background and reconciliation `/apibatch`.
- A contact change is two requests saved together. `contact_profile` creates a new non-default profile and proves it by
  reading it back. `contacts` attaches it to the domain. Each has its own checks, slot and single send, and one runs per
  entry. Attaching can fail later, so it is confirmed by a read.
- A profile is attached only with saved proof that our own request created it, and a fresh read under the same owner and
  account that it isn't the default. The first request to attach it uses it up, even if it is never sent
  (`ManagementProfiles::resolve`).
- A profile is never updated, shared or chosen by ID from a caller. `contactUpdate` would change every domain on it.
- When the creation reply is lost, the next read looks in the complete `contactList` for the owner's contact with
  exactly these details (`ProfileContactOperations::created`). A match is used. None ends both requests as refused, so
  the owner can save again. A failed or incomplete list proves nothing.
- A correction linked to an order may change nameservers, contacts, privacy or auto-renew back to what the order froze.
  No other change gets this exception. It never completes, replays or settles the order. While one is sent and
  unanswered, it blocks the order's completion.
- Glue is IPv4 only, one address per host in our form (`Registrars/NameSilo/Glue`).

## Adding an adapter action

Extend `Contracts/ManagementProtocol`: capabilities, local validation, `prepare`, `observe` and one `apply` through the
protected single-use `write`. There is no public way to send an arbitrary command. `ManagementPayload::normalize` owns
the input shapes, and its `digest` ignores Enom's SRV host IDs. Preparation may add only Enom's `old_ip`, `host_ids`,
forwarding records and paid privacy terms to the frozen input. Keep the context's origin, deadline and call budget.
Facts stay encrypted and are not data for a page.
