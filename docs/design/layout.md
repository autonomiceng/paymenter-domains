# Runtime layout

Where code belongs under `Domains/`. Namespaces follow folders from `Paymenter\Extensions\Servers\Domains`.

## Choosing a folder

1. Name the business job the class does, not its technical kind. There is no `Services/`, `Helpers/` or `Utils/` folder.
2. Find that job in the table below and put the class there, beside the classes it changes with.
3. If two features use it, the feature that writes the data or makes the decision owns it. The other one calls it.
4. If no folder fits, add one named after the job, with a row here in the same change.

A value type, exception, schema or notice lives with the feature that creates it. Only types with no single owner
go in `Data/`.

## Rules

- A directory under `Domains/` holds at most 40 PHP files of its own (a test enforces it, no exceptions). Split a full
  folder by job, not by class kind.
- `Registrars/<Provider>/Api/` is wire protocol code. It names only its own namespace, global PHP names such as
  `\InvalidArgumentException` and the shared contract types listed in `tests/test_registrar_api_imports.py`.
- Other code reaches a provider through `Registrars/Dispatch/`. Today's direct references to provider classes,
  including the `Enom*` and `NameSilo*` classes in `Registrars/Accounts/`, are listed in
  `tests/registrar-reverse-imports.json` and may only shrink.
- A provider folder never names the other provider. Code that must name both goes in `Registrars/Accounts/`.
- A feature folder owns its writer, rules and read projection. Other features read its published types and ports.
- Moving a class touches every caller, so a move lands in its own move-only PR. A behaviour PR leaves files in place.
- A moved class leaves nothing at its old name. Update every caller in the same release set, including
  the host panel and AE Stripe. Keep the names below that installed sites store.

## Names that are stored or used outside

- Queued jobs in `Jobs/` and models in `Models/` keep their names: queued jobs and saved rows hold them.
- `Catalogue/CallerRouting` hashes the short names of the classes it wires. Installed sites store that hash, so these
  classes may move but not change name.
- `scripts/build.py` packs a top folder only when `Domains.php`, `Admin/` or a folder they reach names it.
- A host panel or theme uses `Domains`, `Registrars/Accounts/ProviderSendGuard`, `Installation/FreshInstallation`,
  `Support/DemoData`, parts of `Admin/Support/`, `Presentation/`, `Contracts/` and `Data/`, and the methods in the next section.

## What a host panel or theme uses

A host calls these methods and reads the result keys in `tests/host-surface-test.php`. Change a method or key only with
its callers, and keep this list and that test together.

| Class | Methods |
|---|---|
| `Storefront/Storefront` | `typedDomain`, `endings`, `check`, `transferForRegistered`, `offer`, `termFacts`, `checkoutPlans`, `registrationConfig` |
| `Presentation/TermChoice` | `years`, `cartTotal`, `cartSaving`, `renewal` |
| `Presentation/TermFacts` | `registrationSaving` |
| `Holding/Customer/NativePresenter` | `service`, `services`, `invoice`, `invoiceServices`, `closedOrder`, `invoiceOutcome`, `invoiceHistory` |
| `Presentation/DomainPage` | the constant `EXPIRY_PENDING`: what stands beside an expiry while a paid renewal is under way |
| `Registration/Checkout/PayCheck` | `stop` (at Pay), `held`, `heldAmong` (for a page or a list: read our own records, close nothing) |
| `Money/Returns/StaffRefund` | `quote`, `decide` |
| `Money/Native/InvoiceTotals` | `noteRefusal`: why staff can add no credit or debit note now, or null. The save refuses with the same words |
| `Storefront/Checkout/CartNotice` | `priceMissing`: some domain line has no price, so show no totals. `clear`: call it after changing a cart line. It drops the last message, but `priceMissing` stays true until those lines leave the cart or a check gets their price |
| `Contracts/DomainChanges` | `preview`, `submit` and `status` for [checked changes](management.md#checked-changes) by the owner or staff. `statuses` looks up a page for the owner. `Contracts/ChangeReason::next` gives the next step. |
| `Contracts/DnsChanges` | `preview`, `submit` and `status` for [one DNS change approved by the owner](management.md#dns-changes-from-another-extension) |
| `Contracts/Reads` | `requests`: whether the request of a failed job completed, and when. `staffServiceStatuses`: the staff status of domain services, and with `notes` the short note the Domains list shows. `staffServiceNotice`: the words of its domain page’s notice, with the link that settles it. `needsStaff`: what staff must do at a registrar account, and whether its calls of the day stopped domain search. `flaggedDomains`: the domains staff must act on, each once, with what is wrong and the requests that wait. `autoPayPaused`: whether only a payment pause keeps Auto Pay from a renewal invoice. `earlyRenewal`: the domain and expiry of an unpaid renewal its owner ordered early. `plannedRenewals`: the owner's next unissued bills and card days by domain id |
| `Catalogue/Publication/PolicyEndings` | `parse` |
| `Presentation/StaffTime` | `at` reads the config `domains.display_zone`: a callable that returns the zone this reader sees times in, or null for the site's. Due days and cutoffs stay on `domains.time_zone` |
| `Management/Contacts/PhoneNumber` | `read`: the `number` and `extension` of a typed phone, or the `refusal` to show. `callingCodes`. A phone saved to the account keeps its extension in the property `phone_ext`, as `+1.2065550100 ext 123`: it counts only while `phone` is that number |
| `Storefront/Checkout/CartLineRemoving` | an event, sent before the search removes cart line `line`: a host that offers Undo keeps the line then |

A theme can also draw the domain search with `@include('domains::storefront.search-field')`: once per page, with no
arguments, where the `domains.domains.search` route is registered. It is empty while nothing is for sale.

`invoiceOutcome` serves the Paid mail: it reads the owner's USD invoice after commit, before any return is recorded, and
calls no registrar or gateway and writes nothing. Its `lines` are only that owner's Domains lines closed unsent; null means
none, or the payment covered only the invoice's other lines. Each line's `kind` is why it closed:
`acquisition_cancelled_unpaid`, `renewal_cancelled_unpaid` or `renewal_funds_expired`, and the invoice's own `kind` is
`mixed` when they differ. `money` is `pending` while any return is unrecorded, unfinished or unreadable, then `returned`,
`credit`, or `mixed` when some went back to the payment method and some became credit. `amount` is the recorded return,
null until there is one, so it can stand beside `pending`: neither is a refund promise.

## Feature folders

| Folder | Owns |
|---|---|
| `Registration/Checkout` | Offers for new orders, eligibility receipts, availability, contact and registry fields, invoice binding, the check before payment, unpaid order closure and late payment reviews |
| `Registration/Execution` | A paid order: registration and transfer setup, the registrar send, its result, first DNS, contact profiles, contact recovery and refusals |
| `Renewal` | Types shared by the renewal folders: request, decision, eligibility, phase and billing calendar |
| `Renewal/Cycle` | Renewal cycles, billing, Auto Pay, renewal acceptance, late renewal quotes and renewal stops |
| `Renewal/Execution` | The admitted attempt, its authority, proof, completion, retries, refusals and holds |
| `Renewal/Reminders` | Reminder schedules, templates, delivery and the alert table |
| `Transfer/Input` | Transfer checks, restrictions and the transfer code |
| `Transfer/Execution` | Transfer polling, follow-up, rejections, notices, payments and the time a transfer may run |
| `Operations` | Types every operation shares: dispatch seal, execution record, refusal, hold and the fair due scan |
| `Operations/Authority` | The operation, step, attempt and evidence tables, every operation write, claims and send decisions |
| `Operations/Reconciliation` | Comparing an unclear outcome with the registrar: charge review, history, answers and proof |
| `Operations/Work` | Due work: candidates, dispatch, deadlines, diagnostics and balance retries |
| `Management/Changes` | Changes to an owned domain: request, approval, send, readback, corrections and owner form checks |
| `Management/Records` | Nameserver templates, record inventory, record forms and nameserver hosts |
| `Management/Contacts` | Contact values and their validation |
| `Holding/Identity` | Domain name, owner, reservation, native service link, cancellation, expiry and user deletion |
| `Holding/Adoption` | Importing domains already at a registrar |
| `Holding/Observation` | Reading domains at the registrar and storing what was seen |
| `Holding/History` | What happened to a domain, one list for staff and its customer, and the changes found at the registrar |
| `Holding/Retention` | Domains that left, the proof and the event sweep |
| `Holding/Customer` | What a customer sees of their domains: ownership reads, state, summaries and the native service view |
| `Money` | Entry points for invoice money and decisions, price display and the AE Stripe boundary |
| `Money/Native` | Invoice and receipt locks, invoice projections, paid hooks and money request types |
| `Money/Allocations` | Renewal reservations, funding waits, postings and invoice balances |
| `Money/Returns` | Refunds, returned receipts, reversals, disputes and account money holds |
| `Money/Complimentary` | Free domains granted to a customer: grant, cost and invoices |
| `Catalogue` | Offer facts, evaluation, writer, routing, activation and staff commands |
| `Catalogue/Feed` | Reading registrar prices and offers on schedule |
| `Catalogue/Pricing` | Costs, pricing rules, card fee, retail and renewal prices and native price projection |
| `Catalogue/Publication` | Which TLDs are offered, published revisions and native stock |
| `Catalogue/Staff` | Staff catalogue tables, price list, sales setup, TLD facts and import failures |
| `Storefront` | Public search and prices, and their cache |
| `Storefront/Checkout` | Cart lines, cart admission, refresh, the contact form's data, handoff and notices |
| `Storefront/Search` | Public DNS and RDAP lookups, quotas and suggestions |
| `Staff/Access` | Staff permissions and grants |
| `Staff/Alerts` | Alerts to staff about requests and obligations |
| `Staff/Holdings` | Staff reads and reviews of a domain. `DomainNote` is the short reason under its status in a list. `PageNotice` decides what its page and a host’s service page say it needs |
| `Staff/Release` | Releasing held work |
| `Staff/Requests` | Staff reads, reviews, reasons and writes for a request |
| `Staff/Settings` | Settings inventory, reviews, writes, site-wide choices and account checklists |
| `Registrars` | HTTP transport shared by the providers |
| `Registrars/Accounts` | Registrar accounts: binding, enrolment, Live activation, call and spending limits, balances and provider switches |
| `Registrars/Contract` | Types every provider driver shares |
| `Registrars/Dispatch` | Choosing and building the provider for a call |
| `Registrars/Enom`, `Registrars/NameSilo` | One provider: driver, mapping, reads and writes. `Accounts/` holds its account rules, `Api/` its wire protocol |
| `Audit` | Encrypted events and subject history. `Holding/Retention` owns the sweep |
| `Installation` | Install, verification, table definitions with several owners and the schema registry. `Baseline/` holds the frozen first schema |
| `Installation/Runtime` | Starting the extension: container bindings, hooks, ports and the native server guard |

## Shared folders

- `Admin/`: Filament pages and resources. `Admin/Actions/` holds dialogs and buttons. `Admin/Support/` holds only page
  parts, table and form setup and styles; a class that reads facts or decides access goes in `Staff/` or `Catalogue/Staff/`.
  `Admin/CustomerPage/` holds the panels Domains adds to the native customer page.
- `Data/`: value types with no single owner, such as money, account binding, registrar evidence and request context.
- `Contracts/`: interfaces implemented by another folder or by tests.
- `Presentation/`: customer and staff view values. New ones take their facts as arguments instead of querying.
- `Dns/`: resolvers, resolver settings and neutral DNS types.
- `Support/`: the clock, demo data, the fresh transaction helper, one page's shared account reads and the log of unexpected errors. Nothing about domains.
- `Http/`, `Jobs/`, `Mail/`, `Console/`, `Models/`, `Policies/`, `routes/`, `database/`: Laravel roles.
- `resources/views/`: `admin/` staff pages, `storefront/` search and cart, `management/` the owner's domain page and
  forms, `components/` Blade components, `partials/` parts used by more than one of these.
