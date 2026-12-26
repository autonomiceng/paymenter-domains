# NameSilo import

The deployment supplies the shared [import path](adoption-preview.md) through
`RegistrarFactories::bootstrapNameSilo`. Discovery sends `listDomains` on the batch route
with skipExpired=1 and pageSize=100, starting at page 1. It requires code 300 and
checks the returned page, size and total. A wrapped singleton becomes one row.
An explicit null or empty list requires a zero total.

`NameSiloAdoptionReader::factory($runtime, $limiter)` adapts the account-bound closure returned
by `AccountBindings::nameSiloRuntimeReaderFactory($binding, $clock, $readAcceptance)` to the
registry's `adoptionReaderFactory` argument. The balance-only enrollment composition stays
insufficient. The import factory does not accept a raw key or construct a fallback transport.
The runtime retains exact account/site/credential-revision acceptance and physical call limits.
Test and Live deployments both compose it from their own read runtime.

Each exact check makes one interactive `getDomainInfo`
request, with a one-read/90-second context and the usual 25-second exchange limit. No price,
inventory, availability, contact, auth-email, order or mutation request is made. Timeouts and
unknown responses refuse without retry. Missing/malformed flags, invalid dates, non-Active
state, absent complete nameservers, registrar auto-renew on and expired/out-of-horizon dates
refuse. Shared mapping rechecks customer/service/account isolation around the unlocked read.

Successful account-scoped domainInfo proves ownership of the requested name. NameSilo has no
opaque domain reference to manufacture: it stays null through evidence and the committed
holding. Expiry remains a provider date with `namesilo_domain_info` provenance and no timezone
or fabricated instant precision. Privacy, lock and normalized nameservers are retained in the
encrypted holding snapshot. Contact profiles are not imported or associated. Commit retains
native IDs/locks, replay behavior and evidence, after another unlocked read, with no purchase or invoice.

NameSilo does not report premium status for an owned domain. Before confirming, check that
NameSilo shows its standard renewal price for that name in that account. Staff with import
permissions can confirm during import or later on the domain page. The encrypted renewal
policy retains the staff ID, name, time, domain, holding generation and registrar account.
Without matching evidence, billing and registrar spending stay blocked. The first renewal
is for one year. Later renewals use the usual terms. A move requires fresh confirmation.
Owner do-not-renew intent and native cancellations are preserved independently.
