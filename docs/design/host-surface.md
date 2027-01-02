# What a host panel or theme uses

For whoever builds a panel or theme on Domains, or changes one of the methods below. To change a domain from another
extension, see [checked changes](../checked-changes.md).

Every method and result key here is read by `tests/host-surface-test.php`. Change one only together with its callers,
and keep this page and that test together.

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
| `Contracts/DomainChanges` | `preview`, `submit` and `status` for [checked changes](../checked-changes.md#any-change) by the owner or staff. `statuses` looks up a page for the owner. `Contracts/ChangeReason::next` gives the next step. |
| `Contracts/DnsChanges` | `preview`, `submit` and `status` for [one DNS change approved by the owner](../checked-changes.md#one-dns-change-by-the-owner) |
| `Contracts/Reads` | The reads [below](#reads) |
| `Catalogue/Publication/PolicyEndings` | `parse` |
| `Presentation/StaffTime` | `at` reads the config `domains.display_zone`: a callable that returns the zone this reader sees times in, or null for the site's. What is past due stays on `domains.time_zone`, and billing days on `app.timezone` |
| `Management/Contacts/PhoneNumber` | `read`: the `number` and `extension` of a typed phone, or the `refusal` to show. `callingCodes`. A phone saved to the account keeps its extension in the property `phone_ext`, as `+1.2065550100 ext 123`: it counts only while `phone` is that number |
| `Storefront/Checkout/CartLineRemoving` | an event, sent before the search removes cart line `line`: a host that offers Undo keeps the line then |

## Reads

`Contracts/Reads` answers from our own records:

- `requests`: whether the request of a failed job completed, and when.
- `staffServiceStatuses`: the staff status of domain services, and with `notes` the short note the Domains list shows.
- `staffServiceNotice`: the words of its domain page’s notice, with the link that settles it.
- `needsStaff`: what staff must do at a registrar account, and whether its calls of the day stopped domain search.
- `flaggedDomains`: the domains staff must act on, each once, with what is wrong and the requests that wait.
- `autoPayPaused`: whether only a payment pause keeps Auto Pay from a renewal invoice.
- `earlyRenewal`: the domain and expiry of an unpaid renewal its owner ordered early.
- `plannedRenewals`: the owner's next unissued bills and card days by domain id

## Search field and the Paid mail

A theme can also draw the domain search with `@include('domains::storefront.search-field')`: once per page, with no
arguments, where the `domains.domains.search` route is registered. It is empty while nothing is for sale.

`invoiceOutcome` serves the Paid mail: it reads the owner's USD invoice after commit, before any return is recorded, and
calls no registrar or gateway and writes nothing. Its `lines` are only that owner's Domains lines closed unsent; null
means none, or the payment covered only the invoice's other lines. Each line's `kind` is why it closed:
`acquisition_cancelled_unpaid`, `renewal_cancelled_unpaid` or `renewal_funds_expired`, and the invoice's own `kind` is
`mixed` when they differ. `money` is `pending` while any return is unrecorded, unfinished or unreadable, then
`returned`, `credit`, or `mixed` when some went back to the payment method and some became credit. `amount` is the
recorded return, null until there is one, so it can stand beside `pending`: neither is a refund promise.

## NativePresenter

A read-only singleton for themes:

- `service($owner,$serviceId)` and `services($owner,$ids)` (maximum 250) return safe owned DTOs keyed by native service
  ID, requiring both native and ledger ownership.
- `invoice($owner,$invoiceId)` returns DTOs keyed by exact retained native invoice-item bindings; unrelated or
  transferred lines return no DTO.
- `invoiceHistory($owner,$invoiceId)` returns what happened to each of those domains, newest first, as the customer's
  History shows it: `kind`, `outcome`, `title`, `lines`, `at` and the `invoice` as name and link.
- `checkout($owner,$cartItem)` returns canonical name, neutral registration/transfer label, term, holding-account
  renewal quote with its term (`$10.40 / year`) and a neutral owner/current-cart-scoped edit URL. Editing updates the
  existing native cart line through fresh admission rather than adding a duplicate. Missing quotes stay unavailable.

Owner forms check at most 100 domain requests that are open or concern money, and 100 related payment rows; above that
they expose no action. Free changes that ended do not count. Mutation authority still checks complete locked history.

`OwnedDomain::renewalDue` is the pending issued renewal invoice’s due date; `expiry` remains the registrar-confirmed
domain expiry. No-action held registrations display “Processing.” Customer actions can still require “Needs attention.”

## Planned renewals

`Contracts/Reads::plannedRenewals($owner, $domainIds)` takes up to 250 domain ids and returns one entry per owned
domain, keyed by id. The domain, service and order must all belong to the owner. Ask for the whole page together.

- With `state=planned`, `planned_issue` and `planned_due` are the days of the current term's next bill, in
  `app.timezone`. If the issue day passed, the estimate assumes billing runs today and gives the same notice as a late
  scan.
- `charge_state=planned` gives the first planned card day in `planned_charge`, on the gateway's calendar or at issue for
  immediate collection. `none` means no card charge is planned for this new bill. `unknown` includes a saved agreement
  whose gateway cannot confirm a usable card identity locally.
- Only when today's credit alone removes a planned card charge, `credit_cover` gives `currency`, `balance_minor`,
  `invoice_minor` and the card day `charge_without_credit`. Otherwise it is null. Two bills can each show the same
  balance even if it only covers one of them.
- With `state=none`, `reason` is `auto_renew_off`, `cancellation`, `renewals_stopped`, `transferred_away`, `deleted`,
  `departed` (no details), `departure_review`, `complimentary`, `not_managed`, `paused`, `too_late` or
  `existing_renewal`. For an existing renewal, read its own invoice and payment status. A stop on future billing can
  leave an issued bill payable.
- With `state=unknown`, `reason` is `late_renewal_check` if a late bill still depends on a fresh grace check,
  `term_unavailable` for missing or stale renewal evidence or `unavailable` for other missing facts such as the
  confirmed expiry or invoice settings.

All days are `Y-m-d`. Absent days and a planned bill's `reason` are null. Each estimate uses the current settings, saved
method and balance independently. The read reserves no credit and authorizes no payment. It shares account and server
settings across the page. Local eligibility checks can add a fixed cost per registrar account. The cycle reader checks
older replacement evidence in groups of 100.
