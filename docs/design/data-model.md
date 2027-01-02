# Data model

Read this before you change a table, an encrypted field, a setting's storage or a lock. Column types are in the schema
classes. How to ship a table change is in the [release runbook](../release-runbook.md#schema-steps-after-launch). How
long rows stay is in [retention](../retention.md).

| To change | Start at | Test |
| --- | --- | --- |
| A table | Its schema class below, plus a new `Installation\SchemaChange` | `tests/test_installed_package_upgrade.py` |
| A request's state or reason | `Operations/Authority/Operations` | `tests/operation-claim-lifecycle-test.php` |
| A step, attempt or evidence | `OperationWriter`, the only writer | `tests/operation-claim-lifecycle-test.php` |
| A lock | `HoldingLocks`, [lock order](#lock-order) | `tests/test_receipt_lock_order_mariadb.py` |

- `Installation/Registry.php` lists the 13 schema classes in install order, with 21 tables. One baseline migration
  creates them. Neither it nor a released step is ever edited.
- Turning **Registrar requests** on compares the live tables with the code (`Verification::forOrders`). Each order only
  checks that every step is recorded, so orders are refused while one is pending.
- Uninstall keeps every table. `Domain`, `Account`, `Price` and `SalesPolicy` refuse deletes. These guards see Eloquent
  saves only. Raw SQL, bulk writes and quiet saves pass them.

## Times

Keep the app and database time zones at UTC from installation through every restore. New columns use Unix seconds for
schedules and leases, and a UTC `dateTime` for recorded moments.

| Table | Unix seconds, UTC (unsigned integer) | `dateTime` | `timestamp` | Other |
| --- | --- | --- | --- | --- |
| `domains_domains` | | | `last_synced_at`, `created_at`, `updated_at` | `provider_expires_at`: `date` |
| `domains_accounts` | `offer_feed_tried_at`, `offer_feed_succeeded_at`, `offer_feed_failed_at`, `offer_lease` | | `created_at`, `updated_at` | |
| `domains_complimentary_accounts` | `changed_at` | | | |
| `domains_operations` | `due_at`, `deadline_at` | | `completed_at`, `created_at`, `updated_at` | `base_expires_at`, `expected_expires_at`, `confirmed_expires_at`: `date` |
| `domains_operation_attempts` | | `claimed_at`, `claim_until`, `released_at`, `sealed_at`, `dispatch_until`, `grant_consumed_at`, `read_until` (UTC) | | |
| `domains_operation_evidence` | | `observed_at`, `recorded_at` (UTC) | | |
| `domains_tlds`, `domains_sales_policies`, `domains_dns_templates` | | | `created_at`, `updated_at` | |
| `domains_prices` | | `observed_at`, `fresh_until` (UTC) | `created_at`, `updated_at` | |
| `domains_read_budgets` | `window_at`, `next_api_at`, `daily_due_at`, `manual_due_at`, `down_since`, `down_until` | | | |
| `domains_observation_work` | `due_at`, `lease_until` | | | |
| `domains_runtime_turns` | `due_at`, `finished_at` | | | |
| `domains_obligation_alerts` | `first_seen`, `last_seen`, `resolved_at` | | | |
| `domains_public_read_pool` | `window_at`, `lease_until`, `backoff_until` | | | |
| `domains_events` | | `occurred_at` (UTC) | | |
| `domains_native_intents`, `domains_user_deletions` | | `created_at` (app time zone) | | |
| `domains_enom_live_calls` | | | | `day`: `string(10)` UTC `Y-m-d` (`CallReservations::day`) |

Every `timestamp` is in the app time zone. A `date` is the registry's calendar day.

## Tables

The class named writes the table. Nothing else should.

### Domains and accounts (`Installation/FoundationSchema.php`)

- **`domains_domains`**: one row per native domain service. `DomainReservations` and `AdoptionCommit` own its identity,
  `HoldingWriter` the confirmed status, expiry and billing anchor, `ComplimentaryAccounts` its `price_mode`. Each key of
  `snapshot`, `renewal_policy` and `observation` belongs to the feature that writes it ([below](#encrypted-fields)).
- **`domains_accounts`**: one row per Domains server. `AccountBindings` owns its identity, `live_site` and both
  switches. `OfferPublication` owns `catalogue_defaults`, `Catalogue/Feed` `offer_*`, `BalanceReads` the balance,
  `ApiCallLimits` `call_limits` and `ReminderSchedules` `reminder_*`.
- **`domains_complimentary_accounts`**: customers with [free domains](../complimentary-accounts.md)
  (`ComplimentaryAccounts`).
- **`domains_business_choices`**: one row of site-wide choices as JSON. `BusinessSetting` owns it, and the row is its
  lock.

### Requests (`Operations/Authority/OperationSchema.php`)

- **`domains_operations`**: one row per request on a domain. What the customer owes is not stored: `Operation::amount`
  reads the request's own invoice line, or zero for free and unbilled work, and refuses when that line is missing. The
  registrar's cost is separate. Unique: `operation_key`, (`invoice_item_id`, `action`), (`server_id`,
  `profile_fingerprint`).
- **`domains_operation_steps`**: its steps, each with the current attempt.
- **`domains_operation_attempts`**: each try: claim, seal, send state and encrypted purchase evidence.
  `authorized_amount` is what the sealed send may cost, not the invoice line. A retry is a new row with the next
  `ordinal`.
- **`domains_operation_evidence`**: what a registrar or we found. Rows are only added.

### Prices

- **`domains_tlds`**: one offer per account and ending: what staff want, what the registrar says and what is published
  (`OfferPublication`, `OfferMutation`).
- **`domains_sales_policies`**: per ending, the registrar for new orders and what is sold (`OfferPublication`).
- **`domains_prices`**: registrar costs per account, ending, action and term (`PriceWriter`). No retail: that goes to
  native plan prices. The `restore` action sets only the restore fee.

### Limits and schedules

- **`domains_read_budgets`**: calls a minute, read times, a refused login and the wait after an outage
  (`AccountReadBudget`).
- **`domains_observation_work`**: which domain is read next (`HoldingObservationWork`).
- **`domains_runtime_turns`**: where each scan goes on (`FairDueScan`).
- **`domains_enom_live_calls`**: calls and cost per account and UTC day, for both registrars despite its name
  (`CallReservations`). Its key hashes registrar, environment and identity; Enom Live hashes the identity alone. Only
  Enom TEST carries running counts into the next day.
- **`domains_public_read_pool`**: public RDAP and DNS lookups (`RdapQuota`, `PublicDnsQuota`).

### Alerts and records

- **`domains_obligation_alerts`**: staff alerts by `alert_key` (`ObligationAlerts`). Disputes, refund repairs, notice
  reviews, funds waits, closed orders and departures also write it.
- **`domains_events`**: encrypted history and customer notices (`Audit`). `registrar_change` is a setting we found
  changed without a request of ours. `EventRetention` ages them. [Checked changes](../checked-changes.md) keep their
  receipt here, or in the request's policy, in the same transaction as the change.
- **`domains_dns_templates`**: nameserver templates (`DnsTemplateWrites`).
- **`domains_native_intents`**, **`domains_user_deletions`**: a native cancellation or customer deletion that Domains
  accepted. Never clear them: an older request may still write.

## Encrypted fields

They use the app key. Losing it makes them unreadable. After a key change keep old keys in `APP_PREVIOUS_KEYS` until
every column is encrypted again.

| Field | Holds |
| --- | --- |
| `domains_domains.snapshot` | The checkout's or import's evidence. Never changes. |
| `domains_domains.renewal_policy` | Billing anchor, Auto-renew, staff stop, departure and spending pause |
| `domains_domains.observation` | The last read, DNS and glue lists, differences and departure checks |
| `domains_operations.payload` | What was asked: contacts and changes |
| `domains_operations.policy` | About 50 facts of its action. Some readers decrypt every request of a domain to find one. |
| `domains_operations.cost` | Estimated and actual registrar cost |
| `domains_operation_attempts.purchase_evidence` | The registrar's order and charge |
| `domains_operation_evidence.evidence`, `domains_events.details` | The record itself |
| `domains_accounts.stable_identity` | The account's identity at the registrar |
| `domains_accounts.profile_index_key` | A random key set once. Losing it breaks the proof of saved contact profiles. |
| `domains_dns_templates.reason` | The staff reason |

## Where settings are stored

What they do is in [settings](../settings.md).

| Store | Keys |
| --- | --- |
| `domains_business_choices` | Price rule, card fee, default nameservers and the site rules (`SiteRules`) |
| Paymenter settings of the site | `domains_schema_verified`, `domains_catalogue_activation`, `domains_new_account_limits`, `domains_suggested_endings`, `domains_dns_resolver` |
| Settings of each Domains server | Credentials, enrolment, `domains_live_activation`, `domains_history_acceptance*`, `domains_enom_bill_zone`, `domains_restore_cost`, `domains_search_share` and the staff audit |
| Product settings | `domains_catalogue`, `domains_tld_id`, `domains_action`, `domains_registrar` mark a Domains product (`Projection`) |
| Invoice and user properties | `domains_pre_cancel_note_id` and `domains_dispute_release:<key>` |
| `domains.*` config | What the site's admin sets |

`AccountBindings` calls a server new only while it has no `domains_*` setting outside a short list, so a new server key
changes that check.

## Lock order

Two lock sequences exist today.

Holding writers (`HoldingLocks::take`):

1. Native rows (`Money/Native/HoldingNativeLocks::take`): owner and staff users, staff role, owner properties and
   credit, invoices, invoice items and adjustment notes, orders, services, products, plans and cancellations,
   service configs and properties, product settings, product upgrades and config links, tax rate.
2. An optional caller step (`beforeCatalogue`). The pay check uses it to admit its offer batch again through
   `OfferReader`, which locks servers, accounts, sales policies by ending, offers, then prices.
3. Server, account, that server's settings, the offer (`domains_tlds`), its renew prices, the holding, its
   requests.
4. Native payment rows of the locked invoices (`HoldingNativeLocks::transactions`; a plain read inside a
   `FreshTransaction`).
5. Steps, attempts and evidence of the locked requests.

Without the pay check's step 2, this sequence takes no sales policy row.

Lock the rows of a customer, invoice, service or domain through `HoldingNativeLocks::matching` (a list of values) or
`rows` (one parent). Both find the keys in the index and then take each row by its key. For a list, an `OR` or
`where parent = ? order by id`, MariaDB may read the whole table, and a locking read waits on every row it reads, also
another customer's.

Reviewed catalogue publication (`Catalogue/Publication/ReviewedPublication::locks`):

1. Staff user and role (`StaffSettingsReview::lockActor`).
2. When the edit has product seeds, the native Domains category, products, plans and plan prices (`Projection::lock`).
3. Every Domains server, then their accounts (`StaffSettingsReview::lockAccounts`).
4. Sales policies by ending, offers (`domains_tlds`), Domains prices (`OfferPublication::lock`), then the settings of
   every Domains server.

Server settings come before offers and prices in the first sequence (without step 2) and after them in the second.
Both sequences lock the server row first, so they wait on it rather than cross.
