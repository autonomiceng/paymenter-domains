# Runtime layout

Where code belongs under `Domains/`. Namespaces follow folders from `Paymenter\Extensions\Servers\Domains`.
Most runtime code still sits in a few large folders. Moving a class touches every caller, so a move lands in its
own move-only PR; a behaviour PR leaves existing files where they are. New code goes straight to its target folder.

## Rules

- A directory holds at most 40 PHP files of its own. `Services/`, `Admin/Support/`, `Data/` and
  `resources/views/partials/` are above that today and may only shrink; `tests/test_directory_sizes.py` holds
  their counts.
- `Registrars/<Provider>/Api/` is wire protocol code and names only its own namespace, global PHP names such as
  `\InvalidArgumentException`, and the shared contract types listed in `tests/test_registrar_api_imports.py`;
  its list of other references is empty.
- Other code reaches a provider through `Registrars/Dispatch/`. Today's direct references to provider classes,
  including the `Enom*` and `NameSilo*` classes in `Services/`, are listed in `tests/registrar-reverse-imports.json`
  and may only shrink.
- A feature folder owns its writer, rules and read projection. Other features read its published types and ports;
  shared value types keep their current contract.
- A class moved out of a folder keeps a narrow entry point at its old name only while proven outside callers use
  it: host integrations, Blade, reflection, discovery, schema registration or test file names. Check both names
  resolve to the same object. Remove the entry point once callers move.

## Feature folders

Status: **exists** when the folder is in the tree today, **target** when it is still planned. Class names are
today's names in `Services/` unless a folder is given.

| Folder | Owns | Status and code to move there |
|---|---|---|
| `Registration/Checkout`, `Registration/Execution` | Registration order and frozen acquisition intent, admissibility, first send, result, initial DNS and profile handoff | `Checkout/` owns offer admission and payment quotes, eligibility receipts, registration availability, frozen checkout evidence, preflight, unpaid closure proof and late payment reviews. `AcquisitionOffers` and `CheckoutEligibility` remain the catalogue and cart entry points. Purchase decisions in `CartAdmission` and `ContactSetup` still belong here. `Execution/` is the target for registration in `DomainOperations`, acquisition ports, setup and the remaining `Registration*` classes |
| `Renewal/Execution`, `Renewal/Cycle`, `Renewal/Reminders` | Renewal obligation, admitted attempt, completion and expiry; cycles, Auto Pay and billing; reminder schedules and notices | `Execution/` exists with the admitted attempt, renewal authority, decision, proof, completion, repeat wait, refund replacements, retries, refusals, holds and contention; `Cycle/` exists with renewal cycles, Auto Pay, Auto Pay authority, renewal acceptance, renewal stops, billing settings and ownership; `Reminders/` exists with the reminder run, renewal reminders, delivery, reminder schedules, templates and alert table, and notice reviews. `DomainBilling`. Funding stays with Money |
| `Transfer/Input`, `Transfer/Execution` | Precheck, auth code acceptance, deadline, transfer attempt, provider pending and completion | `Execution/` exists with observation, polling, follow-up, rejections, notifications, read budget and payments; `Input/` exists with the preflight, precheck, restriction and `TransferInputs`. Transfer execution still uses the acquisition ports in `Services/` |
| `Operations/Authority`, `Operations/Reconciliation`, `Operations/Work` | Shared operation and attempt writer, authority revision, send certainty, reconciler, due work and status projection | `Authority/` owns the operation, step, attempt and evidence tables, `Operations` (every operation state, reason and revision write, issue and the lease rule), `OperationWriter` and `OperationAttempts`. `Reconciliation/` owns acquisition reconciliation, charge matching and local terminal proof. `Work/` exists with the paused-site lifecycle proof and is the target for shared `Runtime*` work and dispatch. `OperationClaims`, `ReconciliationEvidence` and `CapturedChargeReview` remain in `Services/` |
| `Management/Changes`, `Management/Records`, `Management/Contacts` | Management writer and step readback; DNS templates and record inventory; contact profiles and recovery | `Changes/` owns the engine, step approval, readback, sequence and progress. `Records/` owns the DNS template tables and writer, owner record inventory and glue. `Contacts/` holds contact profiles. `OwnerSetup`, `ContactDetails` and `ContactValidation` remain in `Services/`. Neutral DNS value types and wire contracts stay in `Dns/` |
| `Holding/Identity`, `Holding/Adoption`, `Holding/Observation`, `Holding/Retention` | Canonical name, verified owner, epoch and registrar; adoption; observation and read budgets; departure and archive | `Identity/` (holding identity, holding locks, renewal anchors, native identity, native domain guards, marker failures, identity discrepancies and user deletion), `Adoption/`, `Observation/` (observation records, eligibility, work and read retries) and `Retention/` (holding departure and archive) exist. `Holding*` (except `HoldingNativeLocks`, which goes to Money), `DomainReservations`, `Adoption*`, `Observation*`, `DomainObservation`, `Departure*`, `History*`, `Retention*`, `PrivacyRetirement`. `OwnedDomains`, `DomainState*` and `NativePresenter` read from here. `Models/Domain` stays the ORM record |
| `Money/Native`, `Money/Allocations`, `Money/Returns` | Native invoice and receipt locks, settled amounts, funding reservations and allocations, returns, reversals and disputes | `Native/` owns invoice locks, paid hooks and `InvoiceProjection` reads for display and locked decisions. `Allocations/` owns renewal reservations, signed native postings and `InvoiceBalance` calculations for receipts and returns. `Returns/` owns receipt returns, reversals and disputes. `Services/InvoiceMoney` keeps the public entry points, waiver writes and locked recovery. Shared billing policies and some return callers remain in `Services/` |
| `Catalogue/Publication`, `Catalogue/Pricing`, `Catalogue/Feed`, `Catalogue/Staff` | Seller selection, publish revision, admitted terms, native price projection, offer feed and expiry; staff catalogue next steps, snapshots and settings reads | `Catalogue/`, `Publication/`, `Pricing/`, `Feed/` and `Staff/` exist. `Publication/` owns `NativeStock` and `NativeActivationInformation`. `Pricing/` owns `NativeCatalogue`. `PolicyEndings`, `PriceCatalogue`, `PricingRules`, `HolderPricing`; split the `Catalogue/` root by role |
| `Storefront/Checkout`, `Storefront/Search` | Query translation, cart refresh and handoff, public lookup quotas | `Search/` exists with the DNS and RDAP quotas; `Checkout/` is target. `Storefront*`, `Cart*`, `EndingChoices`, `PriceList`, `Rdap*`, `PublicRegistryReader`. Reads published facts through Catalogue; Registration approves acquisition |
| `Staff/Access`, `Staff/Release`, `Staff/Requests`, `Staff/Holdings`, `Staff/Settings` | Staff authorization, actions and request, holding and settings projections | `Access/` owns staff authorization and financial permissions. `Requests/` owns request reads, staff operations and their writes, reviews, refusals, reasons and notices. `Holdings/` owns holding and sync reviews. `Release/` exists. `Settings/` owns the settings inventory, writes and reviews. `Admin/Support/` classes move as their screens change |
| `Registrars/Accounts`, `Registrars/Enom`, `Registrars/NameSilo`, `Registrars/Dispatch` | Verified registrar assignment and environment, enrolment, provider caps, send grants, factories and driver results | `Enom/` (including `Enom/Accounts/` for live accounts, call and send limits, reservations, bill date zones, registration, renewal, late renewal and transfer), `NameSilo/` (including `NameSilo/Accounts/` for sandbox enrolment) and `Dispatch/` (`RegistrarRegistry`, `RegistrarFactories`, `Accounts`, `Offers`, `RenewalWriter`, `RenewalUnsent`) exist; `Accounts/` is target. `AccountBindings`, the `Enom*` and `NameSilo*` classes in `Services/`, balance code and `AccountReadBudget` |
| `Audit` | Encrypted events and bounded subject history | Owns the event schema and append API; Holding/Retention owns the sweep |
| `Installation`, `Installation/Runtime` | Fresh install and verification, autoload and bootstrap, native composition, one registry of feature-owned table definitions | `Installation/` exists; `Runtime/` is target. `FreshInstallation`, `Installation`, `Runtime`, `RuntimePorts`, `RuntimeComposition`, `NativeServerGuard`, hook registration |
| `Support` | Clock and typed shared infrastructure | Exists |

## Folders that keep their role

- `Admin/`: Filament pages, resources and their presentation adapters. `Admin/Support/` classes that only configure
  Filament (for example `DialogFooter`) stay; classes that decide access or read facts move to Staff subfolders.
  `Admin/CustomerPage/` holds the panels Domains adds to the native customer page.
- `Data/`: genuinely shared value types. Feature-owned types move to their feature or a named contract subfolder.
- `Contracts/`, `Dns/`, `Models/`, `Presentation/`, `Http/`, `Jobs/`, `Mail/`, `Console/`, `Policies/`, `Casts/`,
  `resources/`, `routes/`, `database/`: unchanged.
