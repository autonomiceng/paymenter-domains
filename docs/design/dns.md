# Nameservers and the DNS page

For changes to nameserver switches, DNSSEC or the DNS records page. How a change is sent and confirmed is in
[management](management.md). NameSilo's one-record writes are in [record sequences](management-sequence.md).

| To change | Start at | Test |
| --- | --- | --- |
| When a switch is refused | `OwnerNameservers::refusal`, `DsState` | `tests/owner-records-test.php`, `tests/namesilo-dns-editor-test.php` |
| The record types, their fields and checks | `Management/Records/DnsRecord` | `tests/management-records-test.php` |
| What the DNS page shows and saves | `OwnerRecords`, `DnsPage` | `tests/owner-record-confirmation-test.php` |

## Switches and DNSSEC

A DS record at the registry names the keys of the DNS host that signs today. Other nameservers would break the domain.
`OwnerNameservers::refusal` is the one rule:

- It refuses a switch while a DS record exists and for one day after our last DS removal.
- While nobody has read the DS records, it refuses only the registrar's own nameservers, which never sign.
- `DsState::nameserversWait` says what to wait for.

The customer form, the staff form and the DNS page ask it when they save. `DomainManagement` asks again under the lock
before the send and ends the request unsent as `nameservers_ds`. A correction after an order brings back the order's
own nameservers and is not a switch.

Before a transfer there is no DS list, so `OwnerSetup` asks the registry's public RDAP answer. A signed domain takes
only its present nameservers, even when the rest of that answer can't be used. When the registry doesn't name every
nameserver, no list is saved: a public DNS answer doesn't prove what the registry holds. No answer refuses nothing.

## One list, one save

`/domains/<id>/dns` shows every record the registrar keeps in one list, SRV included. A customer adds, edits or deletes
one record. `OwnerRecords::replacement` puts it into the full list that `ManagementForms` takes, so the staff dialog and
the page share one save.

- The page carries a digest of the list it showed. A save against another list is refused.
- A save is built from the records last read, never from a list that shows a change under way.
- Enom keeps SRV in its own list, so a saved record cannot change between SRV and another type there. When only the SRV
  list is unread, the page says so and never calls the list empty or whole.
- If a form is open when the list changes elsewhere, the rows around it update. Its fields, row key and digest stay.
- An edit whose row is gone never becomes an addition. The page offers to replace a record only when exactly one has
  the original name and type, and binds that choice to the list shown. Otherwise the draft stays for copying.

While the domain uses other nameservers, the page edits the records kept for later. Its switch goes through the
nameservers form, so the DNSSEC rule holds. It reads both saved lists when it opens and again at confirmation. A partial
read keeps it closed, and a changed list is shown before asking again. Domains hosted with us, and domains whose
nameservers are mixed or unread, have no page.

## Reads

The page opens from the stored read and dates it by the older of the two lists. When a read is due, the browser asks for
the same page once with `?check=1`; without script a link does that. Rows left on screen after a failed or skipped read
never authorize a change. A customer can check again with the draft fields attached, which only reads.

For Enom records saved on other nameservers, both editors reuse a complete DNS and SRV read for five minutes. Each save
still compares the registrar's current list before writing. Its confirmed result replaces that list and doesn't extend
the time of the other. A nameserver change, a failed read or a missing list ends the reuse.

## A change under way

`ManagementProgress` gives `plain`: the words of the domain page without a request number or steps, or null when nobody
knows the result and only a ticket helps. During a nameserver change the page doesn't say whether the records are in
use. Once it may have been sent, the nameservers before it are only the previous ones. `OwnerRecords::left` names the
records a request still has to remove and write, so a save that stopped halfway comes back with only what is missing.
`DnsPage::ending` says how it ended and names the registrar only for a recorded refusal.
