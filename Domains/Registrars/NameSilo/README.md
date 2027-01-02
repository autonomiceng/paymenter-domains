# NameSilo adapter

Read this before you change a file here. What NameSilo does is in
[provider facts](../../../docs/design/namesilo-provider-facts.md), its commands in the
[API contract](../../../docs/design/api-contract.md), keys, sends and contacts in
[NameSilo accounts](../../../docs/design/namesilo-accounts.md).

- `Driver` reads through the bounded client. Get it from `AccountBindings::reader`. `PurchaseMapping` can't reach it.
- `AdmittedTransport` sends purchases, renewals and changes. Nothing else may.
- `Management` makes all changes: nameservers, contacts, flags, glue, and DNS and DS records as
  [sequences](../../../docs/design/management-sequence.md).
- `ObservationReader` reads a domain and its records. `NameSiloAdoptionReader` is for imports only.

Traps:

- `acceptedAnnualActions` is empty by default. Each action needs its own accepted yearly rate.
- An unknown cost throws. It never becomes "no price".
- A failed read never proves that an earlier request failed.
- An expiry is a date without a time zone, and a missing premium flag stays null.
- A normal renewal needs exactly `Active`, an expiry at least two UTC days ahead and a current quote. It also needs the
  domain's own completed registration with its charge, or staff's price confirmation for an import.
- Order history gives candidates only: up to seven days around the attempt and a day on each side, 20 orders and 200
  lines. It matches `<name> - registration|renewal|transfer` with exact years. Zero, one or many matches alone never
  allow a second send or a refund. That is for [reconciliation](../../../docs/design/transfers.md#completion).
- A credited line, or one with an unknown status, has an unknown charge. A line's amount is never the order's total.
