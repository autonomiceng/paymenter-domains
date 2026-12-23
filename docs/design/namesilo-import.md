# NameSilo import

Adapter for the existing shared preview/commit path. The deployment's NameSilo registration supplies it through
`RegistrarFactories::nameSiloAdoption`, and Import domain lists every account whose registrar has an import reader.
No routes, processing flags or writer ports are changed. Enom keeps its import reader.

`NameSiloAdoptionReader::factory($runtime, $limiter)` adapts the account-bound closure returned
by `AccountBindings::nameSiloRuntimeReaderFactory($binding, $clock, $readAcceptance)` to the
registry's existing `adoptionReaderFactory` argument. The balance-only enrollment composition stays
insufficient. The import factory does not accept a raw key or construct a fallback transport.
The runtime retains exact account/site/credential-revision acceptance and physical call limits.
Test and Live deployments both compose it from their own read runtime.

The source exposes only `binding` and one-name `read`. It makes one interactive `getDomainInfo`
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

Offline tests exercise the real admitted read runtime with a namespaced fake physical wire,
shared preview/commit, no-money/no-operation behavior, encrypted settings, nullable reference,
date precision, local replay, billing refusals and one paid renewal. They establish no provider acceptance.
