# Data model

What Domains stores today, who writes it and how its times are encoded. The column lists are the schema classes
named below; read them for exact types. History of how the model got here lives in git.

## Install and verification

- `Installation/Registry.php` lists the 13 schema classes in install order; together they define the 21 tables
  below. One baseline migration (`database/migrations/2026_11_23_000001_create_domains_schema.php`) creates them.
- Later schema changes ship as ordered `Installation\SchemaChange` steps after the baseline. Once the launch release
  freezes the baseline, neither it nor a released step is edited. Before it runs pending steps, the installer requires
  the recorded history to be a prefix of the package's steps and, once a step is recorded, the tables to match the
  shape that prefix leaves. With no recorded history (a fresh install, or one that stopped before the baseline was
  recorded) there is nothing to compare yet: the baseline verifies the tables after creating or resuming them.
  The process is in the [release runbook](../release-runbook.md#schema-steps-after-launch).
- Turning on **Registrar requests** in `StaffSettingsWrites` calls `Verification::forOrders` to check the live tables
  against the current shape with `SchemaVerifier` when needed. On a Live account the same switch is the approval
  (`LiveApproval::approve`). Each order checks only that every step is recorded (`Verification::recorded`, one read,
  no table check), so orders are refused while a step is pending. One exception: inside the install run that owns an
  interrupted fresh install (`Installer::recovering`), a table whose columns match may get its missing indexes and
  foreign keys added before the comparison (`resumeIndexes`); a missing primary key is still refused.
- Uninstall keeps every table. Models for retained ledgers (`Domain`, `Account`, `Price`, `SalesPolicy`) refuse
  deletes. Model guards cover Eloquent saves only: raw SQL, query-builder and bulk writes and quiet saves bypass them.

## Time encodings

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

- UTC `dateTime`: attempt and evidence times are written by `OperationAttempts::at`, event times by `Audit`. They
  hold UTC wall time, so no session time zone converts them.
- App time zone `dateTime`: `NativeCancellation` and `NativeUserDeletion` insert `now()`.
- `domains_prices`: `CurrentCost` and the `Price` model read and write both price times as UTC.
- Every `timestamp` is an Eloquent model time in the app time zone (`RenewalRepeatWait` compares
  `completed_at` in that zone).
- `date` columns hold a registry calendar date with no time.

Keep the app and database session time zones at UTC from installation through every restore.
New time columns use Unix seconds for schedules and leases and a UTC `dateTime` for recorded instants.

## Tables

Owner is the class that defines the write rules for the table. "Also written by" names other direct writers today.

### Holdings and accounts (`Installation/FoundationSchema.php`)

| Table | Holds | Owner and writers |
| --- | --- | --- |
| `domains_domains` | One row per native domain service: canonical name, account binding, status, provenance, provider expiry, billing mode and price mode | `Models/Domain` refuses deletes, identity edits and adoption changes outside their writers. Identity and reservation: `DomainReservations` and `Holding/Adoption/AdoptionCommit`. Confirmed status, expiry and billing anchor: `Holding/HoldingWriter`. `price_mode`: `ComplimentaryAccounts`. Other `status` changes and each key of `snapshot`, `renewal_policy` and `observation` are written by the feature that owns that key (see Encrypted fields) |
| `domains_accounts` | One row per Domains native server: registrar, environment, encrypted stable identity, live site, processing and New sales switches; catalogue defaults, offer feed state, balance, call limits and reminder schedule | Binding identity, `live_site`, `processing_enabled` and `sales_enabled`: `AccountBindings` (`NativeServerGuard` turns processing off). `catalogue_defaults`: `Catalogue/Publication/OfferPublication`. `offer_*`: `Catalogue/Feed` (`FeedTurn`, `FeedQueue`). `balance_observation`: `BalanceReads`. `call_limits`: `ApiCallLimits`. `reminder_*`: `ReminderSchedules` |
| `domains_complimentary_accounts` | One row per customer granted free domains, with actor, reason and time | `ComplimentaryAccounts` |
| `domains_business_choices` | One row (`id` 1) of site-wide choices: pricing rule, card fee, site nameserver template and its revision, each stored as JSON | `BusinessSetting` (the row is also their lock) |

### Requests (`Operations/Authority/OperationSchema.php`)

| Table | Holds | Owner and writers |
| --- | --- | --- |
| `domains_operations` | One row per request on a holding: register, transfer, renew and each management kind (`action`). State, reason (`safe_code`), revision, funding basis, invoice line, expected and confirmed expiry, schedule, return decision | `Operations/Authority/Operations` writes state, reason and revision and checks `OperationInvariants`; `Operations::issue` creates rows. What the customer owes is not stored: `Operation::amount` is zero for `complimentary`, `non_billable_management` and `offline_demo` funding, the price of the request's own invoice line for `paid_invoice`, and a refusal when that line is missing. Registrar cost is separate (encrypted `cost`). Unique keys: `operation_key`; (`invoice_item_id`, `action`); (`server_id`, `profile_fingerprint`) |
| `domains_operation_steps` | Steps of a request, with the current attempt | `Operations/Authority/OperationWriter` |
| `domains_operation_attempts` | Each claimed attempt of a step: claim, seal, send state, read token, encrypted purchase evidence. `authorized_amount` and `authorized_currency` are the amount the sealed send is authorized for (`OperationWriter::seal`), not the invoice line. A retry is a new attempt with the next `ordinal` | `OperationWriter`; read through `OperationAttempts` |
| `domains_operation_evidence` | Append-only provider and local evidence per request or attempt | `OperationWriter` (`WritesOperationEvidence`) |

Steps, attempts and evidence reference their parent with restricting foreign keys.

### Catalogue and prices

| Table | Holds | Owner and writers |
| --- | --- | --- |
| `domains_tlds` (`Catalogue/Publication/OfferSchema.php`) | One offer row per account and ending: staff intent, provider facts, catalogue revision, published revision, retained annual renewal retail | `Catalogue/Publication/OfferPublication` with `OfferMutation`; offer feed results are written through them |
| `domains_sales_policies` (same file) | One row per ending: the selected seller account and whether registration and transfer are on | `OfferPublication` (`Models/SalesPolicy` refuses deletes) |
| `domains_prices` (`Catalogue/Pricing/PriceSchema.php`) | Registrar cost per account, ending, action, term and currency, with source, unit and freshness. The `restore` action only sets the restore fee, so offers read `OfferState::prices`. No retail: retail goes to native plan prices and `catalogue_retained_annual_retail` | `Catalogue/Pricing/PriceWriter` |

### Scheduling and limits

| Table | Holds | Owner and writers |
| --- | --- | --- |
| `domains_read_budgets` (`Holding/Observation/ObservationSchema.php`) | Per-account read window, leases, next daily and manual read times, and the login pause: `login_refused` is what the registrar refused (`key`, or `address` with the IP address it named), null while the login works, and `login_refused_at` is the last refusal. The outage wait: `down_since` is the first call that got no reply with none answered since, null while the registrar answers, and `down_until` is when the next test call may go, 0 while nothing waits | `AccountReadBudget` |
| `domains_observation_work` (same file) | Due holding reads per domain, generation and phase, with claim and lease | `HoldingObservationWork` |
| `domains_runtime_turns` (`Operations/Work/RuntimeSchema.php`) | Resumable scan position per producer and server | `Operations/FairDueScan` |
| `domains_enom_live_calls` (`Registrars/Enom/Accounts/EnomLiveCallSchema.php`) | Calls, catalogue calls and spend per registrar account and UTC day. The key hashes the registrar, environment and identity, except Enom Live, which hashes the identity alone. Enom TEST alone carries forward unexpired counts into the new day. Its two 24-hour expiries are Unix seconds in `call_counts` (`CallWindows`). | `CallReservations` |
| `domains_public_read_pool` (`Storefront/Search/PublicQuotaSchema.php`) | Public RDAP and DNS lookup quota per scope | `Storefront/Search/RdapQuota`, `PublicDnsQuota` |

### Alerts, audit and other records

| Table | Holds | Owner and writers |
| --- | --- | --- |
| `domains_obligation_alerts` (`Renewal/Reminders/ReminderSchema.php`) | Staff alerts keyed by `alert_key`: code, domain, generation, request, first and last seen, resolved | `ObligationAlerts`. Also written by `Money/Returns/DisputeRecoveries`, `Money/Returns/RefundRepairs`, `Renewal/Reminders/NoticeReviews`, `FundsWaits`, `AcquisitionRetirement`, `AcquisitionPaymentReviews`, `HoldingDeparture` and `Reminders` |
| `domains_events` (`Audit/EventSchema.php`) | Encrypted audit events per subject, and keyed customer notices. `registrar_change`: a setting a registrar read found changed with no open request of ours to explain it (`setting`, `from`, `to`) | `Audit/Audit`. `Holding/Retention/EventRetention` marks ordinary events older than 13 months `cold:`; after 3 years it deletes an event without a `notice_key` and replaces a keyed one with an `expired` remnant (`Audit::remnant`) that keeps the key |
| `domains_dns_templates` (`Management/Records/DnsTemplatesSchema.php`) | Staff nameserver templates: name, nameservers, revision, enabled, editor and encrypted reason | `Management/Records/DnsTemplateWrites` |
| `domains_native_intents` (`Holding/Identity/NativeIntentSchema.php`) | One row per native service Domains is cancelling or retiring, so the native lifecycle guard allows it | `NativeCancellation` |
| `domains_user_deletions` (`Holding/Identity/UserDeletionSchema.php`) | One row per customer whose deletion Domains accepted | `NativeUserDeletion` |

A [checked Auto-renew change](management.md#checked-auto-renew) keys its existing `owner_auto_renew`
event with the SHA-256 of the owner-scoped management key. Its encrypted details include a digest
of the approved effect and the normalized caller reference for History. When On applies to later years
only, the event also keeps the separate renewal step shown at approval. The switch, any invoice closures and this receipt commit together. All checked
writers check operation and event keys while holding the owner row. A cold event remains readable.
Erasure leaves the key spent and removes the result.

The encrypted management policy of a checked DNS edit keeps the requested action and whether the
records were in use at approval. Older operations and events can lack these details.

[Checked Renew now](management.md#checked-renew-now) uses the same key on a `checked_renewal`
event. It records the owner and actor, approval digest, caller reference, exact operation and invoice
IDs and whether the invoice was reused. The receipt commits in the same transaction as any new
invoice and request. A new request freezes the actor in `authorized_by` and the reference in the
encrypted renewal policy. Reuse only appends an event. A cycle key alone cannot identify a caller.

## Encrypted fields

Encrypted with the app key. Losing the key makes them unreadable; keep old keys in `APP_PREVIOUS_KEYS` until every
encrypted column is re-encrypted.

| Field | Holds | Written by | Read by |
| --- | --- | --- | --- |
| `domains_domains.snapshot` | Frozen checkout evidence (`checkout`) and adopted holding identity (`holding`) | `InvoiceBinding`, `AdoptionCommit`; `Models/Domain` freezes both keys | `HoldingIdentitySource`, checkout evidence checks |
| `domains_domains.renewal_policy` | Billing anchor, owner auto renew, complimentary authorization, staff stop and history, departure record, spend pause | `HoldingWriter`, `OwnerAutoRenew`, `RenewalCycles`, `StaffHoldingReview`, `HoldingDeparture`, `Renewal/Execution` | Renewal billing and execution, owner and staff domain pages |
| `domains_domains.observation` | Last registrar readback, what the last complete one of this holding gave (`complete_read`), drift, departure checks, renewal ownership, DNS and glue records | `ObservationProjection`, `RegistrarChanges`, `HoldingObservationWork`, `Holding/Observation/ObservationRecords`, `DepartureChecks`, `Jobs/SyncDomainRecords` | Owner and staff domain pages, renewal decisions |
| `domains_operations.payload` | Request input: contacts, management changes | Request issuers | Drivers and management readback |
| `domains_operations.policy` | Per-action facts, about 50 top-level keys (management input, sequence, the nameservers in use before a change and the names of changed contact fields, renewal replacement, unpaid retirement, new account review, reconciliation, calendar) | Request issuers and `Operations::apply` | Request writers, staff request pages; several readers pick rows by a key after decrypting each request of a domain |
| `domains_operations.cost` | Estimated and actual registrar cost | `InvoiceBinding`, `AcquisitionSettlement`, `RenewalCompletion` | Staff request pages, money checks |
| `domains_operation_attempts.purchase_evidence` | Provider order and charge facts of a purchase | `PurchaseEvidence` through `OperationWriter` | `PurchaseEvidence`, reconciliation |
| `domains_operation_evidence.evidence` | Evidence body | `OperationWriter` | `OperationAttempts::evidence` |
| `domains_events.details` | Audit entry | `Audit` | `Audit`, staff activity |
| `domains_accounts.stable_identity` | Provider account identity | `AccountBindings` | `AccountBindings`, `AcquisitionAuthority`, Enom live call limits (`ApiCallLimits`, `CallReservations`) |
| `domains_accounts.profile_index_key` | Random 32-byte key, hex, set once; the `updating` hook refuses any change | `Models/Account` `creating` hook | `ProfileContactOperations::fingerprint`, which hashes a provider contact profile ID with it into `domains_operations.profile_fingerprint`. Losing it breaks contact profile proof for the account |
| `domains_dns_templates.reason` | Staff reason, encrypted | `DnsTemplateWrites` | Staff nameserver template pages |

Plain JSON columns: `domains_accounts.catalogue_defaults`, `balance_observation`, `offer_work`, `call_limits`;
`domains_tlds.registry_fields`, `catalogue_intent`, `catalogue_facts`, `catalogue_published_revision`;
`domains_read_budgets.leases`; `domains_runtime_turns.pending`; `domains_public_read_pool.active`;
`domains_dns_templates.nameservers`; every column of `domains_business_choices`. `Catalogue/StaffCatalogue` filters
on `catalogue_intent` keys in SQL.

## Settings

Settings live in five stores. The class named owns the key and its default.

| Store | Keys and owner |
| --- | --- |
| `domains_business_choices` row | Default pricing rule (`PricingRules`), card fee (`CardFee`), site nameserver template (`SiteDnsDefault`). The rules every registrar account shares, saved by `SiteRules`: `price_age_hours` (`CatalogueFreshness`), `unpaid_minutes` (`UnpaidHoldSetting`), `invoice_days` (`BillingCalendar`), `early_renewal` (`DomainBilling`), `late_renewal` (`LateRenewal`), `reminders` (`ReminderSchedules`), `registrar_privacy` (`SiteRules::privacy`). `transfer_lock_days` (`TransferPrecheck`) has no form |
| Paymenter site settings (no `settingable`) | `domains_schema_verified` (`Installation/Verification`), `domains_catalogue_activation` (`Catalogue/CatalogueActivation`), `domains_new_account_limits` (`Registration/Checkout/NewAccountLimits`), `domains_suggested_endings` (`Storefront/Search/SuggestedEndings`), `domains_dns_resolver` (`DnsResolverSettings`) |
| Paymenter server settings, per Domains server | Credentials: `domains_credentials` (encrypted), `domains_verified_credentials` (`AccountBindings`). Nothing reads a leftover `domains_setup_note`. Enrolment: `domains_local_account_enrollment` (`LocalAccountEnrollment`). Nothing reads a leftover `domains_namesilo_sandbox_enrollment`. Write acceptance: `domains_live_activation` (`LiveActivation`), `domains_history_acceptance*` (`HistoryAcceptances`), `domains_enom_bill_zone` (`EnomBillZones`). Renewals, their scheduled invoices and transfers save nothing of their own: they follow Registrar requests (`Accounts`). Others: `domains_restore_cost` (`Catalogue/Pricing/RestoreCost`, for TLDs without a `restore` cost), `domains_search_share` (`Registrars/Dispatch/CallLimits`, search's percent of the day's calls; no row means 40), `domains_staff_settings_audit*` (`StaffSettingsReview`) |
| Native product, service and user rows | Product settings `domains_catalogue`, `domains_tld_id`, `domains_action`, `domains_registrar` mark a Domains product (`Catalogue/Projection` writes them; `NativeCatalogue` reads them). Invoice property `domains_pre_cancel_note_id`: the highest adjustment note ID when the invoice was cancelled, written by `NativeDomainGuard` (staff cancel) and `AcquisitionRetirement::reissue` (if not yet set) and read by `AcquisitionRetirement` and `UnpaidAcquisitionProof`. User property `domains_dispute_release:<key>` (`AccountMoneyHolds`) |
| Laravel config `domains.*` | Deployment choices, not staff settings: adoption, registrar environments and Live account lists, TEST send limits, the provider send guard, support URL, time zone, site DNS default. Listed with defaults in the [release runbook](../release-runbook.md) |

`AccountBindings` treats a server as fresh only if it has no `domains_*` server setting outside a short list, so a
new server key changes that check.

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
