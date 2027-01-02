# How imports are checked

For changes to domain imports. How staff import a domain is in [Domain imports](../adoption.md).

| To change | Start at | Test |
| --- | --- | --- |
| The list of domains to import | `Contracts/InventorySource`, `ImportInventory` | `tests/adoption-enom-test.php` |
| One exact check at Enom | `Registrars/Enom/EnomAdoptionReader` | `tests/adoption-enom-test.php` |
| One exact check at NameSilo | `Registrars/NameSilo/NameSiloAdoptionReader` | `tests/adoption-namesilo-test.php` |
| The review | `AdoptionReader::preview` | `tests/adoption-preview-test.php` |
| The write | `AdoptionCommit` | `tests/adoption-commit-test.php` |
| NameSilo's price question | `AdoptionRenewalEligibility` | `tests/adoption-namesilo-commit-test.php` |

A preview is evidence for staff. It is never a holding, a payment, a permission to send or a renewal date. An import
buys nothing, changes nothing at the registrar and creates no invoice.

## Reading

Each registrar has its own import reader (`RegistrarFactories::enomAdoption`, `bootstrapNameSilo`), which may send only
the commands below. A general reader can't be used for imports. Nothing retries.

- **List.** Enom `GetDomains`, NameSilo `listDomains` on the batch route, 100 a page. A missing page, bad date, repeated
  name or wrong count rejects that account's whole list. Local services can still be checked. The list proves nothing.
  Only its time, counts and hashes are cached. The account page never fetches it.
- **Enom, one name.** GetDomainInfo, GetDomainExp, GetRenew and GetExtendInfo: at most six requests in 90 seconds. The
  [expiry dates](enom-driver.md#expiry) must agree.
- **NameSilo, one name.** One `getDomainInfo`. It proves that the account holds the name. NameSilo has no domain
  reference, so that stays null, and the expiry stays a date without a time zone. Contacts are not imported.

Refused: an unknown account or reference, unclear or past expiry, a local time without a known
zone, expiry over ten years ahead, auto-renew on or unknown
at the registrar, hold, redemption or any unknown state, and a name not proved ordinary. NameSilo also needs a complete
nameserver list and the exact state Active.

NameSilo doesn't say whether a name in the account is premium. Until staff confirm the standard renewal price, at import
or later on the domain page, no invoice goes out. That record names the person, domain, generation and account. A move
needs a new one. The first renewal is for one year.

## Review

The preview takes digests first, reads outside locks, checks again and returns an encrypted ticket for this person, good
for 120 seconds. Nothing is saved. It shows no account IDs or raw replies.

- The service must be annual, quantity one, USD, without a native expiry and owned by the order's customer.
- Another service for the same name competes when Domains sells it or a holding names it. Hosting doesn't. Another
  registrar extension looks like hosting, so staff end it first.
- Open debt, or an earlier request without proof that it was never sent, refuses.
- Cost unknown or a price below cost only warns.
- A native end-of-period cancellation forces **Do not renew**. The import never creates or removes one, and nobody can
  edit or delete the one it relied on.
- A pending import compares the expiry with its `source_expiry`, or with the registrar date already saved on the domain.
  With neither, or when they disagree, it refuses. A date just read never fills the gap
  (`AdoptionMapping::holdingExpiry`).
- A TEST account works only in a shop with test payments and no Live registrar account (`AdoptionSite`). That is checked
  again at the write and before every renewal. Every renewal also needs the environment recorded at the import to match
  the account.

## Write

1. A second exact read must equal the review, apart from the time.
2. Users and invoice history are locked. A new order, pending service and domain property are inserted directly, which
   avoids provisioning and mail. Creating them needs both native create permissions.
3. Everything is checked again, then the name is reserved and the service activated in the same transaction. Any failure
   undoes it all.

The domain's snapshot keeps the identity, account, expiry, staff member, reason, digest and the do-not-renew choice, and
never changes. An import never replaces the proof of a domain we already hold. Repeating the same import returns it
without another read. A missing or unreadable renewal choice stops renewal. An order date chosen by staff goes on the
order and service alone, at midnight of the site's day.

History shows the invoices of the service for its owner only. A former owner's invoices stay with them.
