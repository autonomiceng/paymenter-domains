# Candidate release, rollback and support

Use this checklist with [runtime composition](runtime.md) and the
[native lifecycle contract](design/native-lifecycle.md). Record the candidate commit,
archive hash, environment, operator, time and independent acceptance receipts privately.
Keep credentials, contact data, transfer codes and raw provider replies out of tickets.

## Qualification and installed candidate

1. Start from a clean reviewed commit. Run the complete offline runner described in
   [verification setup](testing.md), with its pinned native fixture. Retain `receipt.json`,
   selected/omitted suites and command counts; a partial or skipped run is not a green run.
2. Build and verify a runtime archive in a fresh output directory:

   ```sh
   python3 scripts/build.py --output-dir /fresh/output
   python3 scripts/build.py --verify /fresh/output/paymenter-domains-0.1.0.zip
   ```

   Verification checks the embedded manifest and payload. Obtain the archive from a
   trusted source; a matching hash alone does not establish publisher identity.
   Development fixtures and the supplied site
   shell are separate artifacts and must not be added to the runtime ZIP.
3. Rehearse native upload, install and uninstall/reinstall with synthetic holdings and money.
   `tests/test_installed_package.py` and `tests/test_installed_package_fresh.py` exercise
   the native uploader, default-held registration and preservation of records across reinstalls.
   `tests/runtime-install-test.php` covers refusal of damaged retained storage.
   `tests/test_installed_package_upgrade.py` upgrades a retained install across one
   test-only schema step and installs the same package fresh.
   Also run `python3 scripts/test.py --only tests/test_schema_mariadb.py` with the prerequisites in
   [coverage notes](testing-coverage/native-lifecycle.md#mysqlmariadb-schema-identifiers-and-native-lifecycle).
   This opt-in rehearsal proves fresh install and retained reinstall/upgrade on real
   MariaDB, including reference cleanup, with empty and prefixed table names. Retain its
   receipt separately; the default native install tests use SQLite.
   A database created before the catalogue publication split still has the retired
   `catalogue_converted` TLD column, and the retained check refuses it as a schema
   mismatch. No upgrade drops that column: rebuild such a database with a fresh install.
4. Record the settings and acceptance checks below. Inspect both registrar accounts independently: binding/environment, exact accepted
   terms, annual renewal support, retail publication and selected seller. Install
   creates no account or sale offer. Processing, billing, optional reminders and every
   write feature remain off until their separate acceptance is complete. TEST evidence
   grants no live authority.
5. Keep processing paused and native workers drained after replacing files. Validate
   retained managed native dates with `php artisan domains:native-expiry`. A nonzero
   result changes nothing. Run the explicit `php artisan domains:native-expiry --clear`
   cleanup, then validate again before restarting any worker. Installation does not
   repair these dates. Preserve provider-confirmed expiry and hosting dates. Repeat
   validation after privileged maintenance. Rebuild route caches and restart PHP/queue
   workers only after that check passes. Upgrades from a build with Secure editor
   remaps must rebuild caches before serving requests; reload every open admin editor
   tab because its saved component class no longer exists. Check the
   native staff setup, owned pages, cart/checkout and invoice DTOs with the supplied
   site shell. Cover engine absent, Enom-only, NameSilo-only and both holders; inspect
   long names, keyboard access, narrow layouts, errors and distinct renewal due/expiry
   dates. Verify that only owner-safe DTO fields reach customer HTML. Shell/browser
   acceptance is coordinated in its own repository and is not supplied by engine tests.
6. Before reopening, verify shared atomic cache/session storage, asynchronous queue,
   accepted account compositions, live-site confirmation, retry/worker deadlines and
   single boot authority against [runtime requirements](runtime.md). Check two scheduler
   instances for account fairness and one-use work on the deployment's database. Never
   activate the legacy Enom writer alongside Domains. An expired scheduler lease does
   not make an uncertain provider request safe to replay.

A green synthetic receipt establishes only the scope named in that receipt. Separate
provider acceptance, concurrent database schedules, delivered-mail checks and installed
shell/browser acceptance remain release gates. Adoption remains off until its native
mutation, consumer and concurrency prerequisites are independently qualified. The concurrent User-deletion/checkout gap is closed by owner locks and retained deletion intent.
Verify the user deletion intent table before reopening domain checkout. Missing storage refuses domain acquisition
and customer deletion. Drain old requests and restart web/queue workers to install the guard.
If a customer deletion fails after the guard passes, retry and finish deletion. Domain
checkout and adoption for that customer stay blocked until then. Do not clear or expire
the marker: an original request may still resume its DELETE. Completed deletions retain
the marker too; manual numeric user-ID reuse is privileged maintenance. A safe action to
cancel abandoned deletion remains deferred.

New Paymenter releases run full qualification, the pinned-source tripwire and the
supplied-shell override diff. Re-review changed hook/template dependencies and update
pins only with that reviewed change. A green upstream qualification needs no extension
release. Runtime activation must never refuse solely because a version string changed.

## Request body limits

Set PHP `post_max_size` and the web server request body limit to bound overall request
memory. Laravel buffers JSON before owned handlers run. RawPost refuses declared
bodies over 1 MiB before accessing the body. JSON and form bodies use the resource
API with a read capped at 1 MiB plus one byte, regardless of Content-Length.
Symfony may copy already buffered JSON when a resource is requested. The parser
limit does not bound framework capture or replace deployment body limits.

## Settings and safe defaults

Set deployment configuration before extension boot; rebuild configuration caches and restart
web/queue workers after changes. These keys are not environment-variable names. Record effective
values per account before upgrade; retained values do not reset to fresh-install defaults.
Staff changes require current permissions, a fresh confirmation and a reason.

| Setting or control | Fresh default / safe release value | Staff page and verification |
| --- | --- | --- |
| Enom identity: `domains.enom_identity.environment` | Unset; choose `test` deliberately | **Registrars → account → Edit API credentials**. Use a new enabled Domains server; confirm TEST and the original lowercase UID, blank credential fields after reload and Processing Off. Saving a new key for the same account leaves Orders as staff left them. `live` permits identity/balance reads. Live catalogue and writes require the separate deployment settings below; identity never accepts a site or action. |
| Live actions: `domains.enom_live.catalogue`, `.registration`, `.transfer`, `.renewal`, `.management` | All Off; strict boolean `true` only | The account's **Setup checklist** on **Registrars** shows each live action separately. Writes also need the live catalogue opt-in. Use the same identity, exact catalogue terms, USD balance, processing and action review steps as TEST, against the Enom live API endpoint. Live transfer also needs its separate acceptance. Use Activate on the registrar account after setup; saving keys never starts sales. |
| Live site: `domains.enom_live.site`; account `live_site` | Unset / unbound | Require the exact canonical HTTPS app URL, for example `https://billing.example.com`. Configure and verify the account with all live action opt-ins off. Pause processing before re-verification; temporarily turn all live opt-ins off if needed. Deployment must deliberately call `app(AccountBindings::class)->confirmLiveSite($serverId, 'https://billing.example.com')` for the verified live server before enabling actions. Use the fully qualified class `Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings`. This existing binding is immutable; include the explicit server ID and site in deployment code. A copied site, mismatched fingerprint or UID retained as TEST refuses live composition and sends. |
| Live accounts: `domains.enom_live.accounts[lowercase_uid]` | Empty | Copy **Live account ID** from the account page on **Registrars**. Each entry requires that `fingerprint` for the exact live account/server, integer `daily_call_cap` (default `0`) and decimal string `daily_spend_limit_usd` (default `"0.00"`). Our safety limits are per UID per UTC day, shared across servers and actions. Calls and admitted USD cost are reserved before seal/send; failures, timeouts and unsent reservations retain usage. No automatic refund or counter reset. Invalid/unreadable limits refuse sends. Use PHP booleans, integers and decimal strings; string `"true"` and numeric spend values refuse sends. No environment-variable mapping is installed. Identity-only mode without any live action retains its existing read-only behavior. |
| Live acceptance: `domains_enom_live_transfer`, `domains_enom_live_renewal`, `domains_enom_live_management`; account catalogue acceptance | Unaccepted | Use **Activate** on the registrar account. It checks support, verified credentials/site, shared workers, current USD balance, our caps, accepted TLD terms/current USD prices and dated provider evidence, then records the selected Live features and starts Orders in one local audited transaction. Renewals saves `domains_enom_live_renewal`, `domains_billing_enabled` and `domains_manual_renewals_enabled` together. Each feature keeps its own deployment switch and staff Off control; later On uses the same setup checks. Late renewal needs its separate account switch and recorded evidence. **What you sell → Choose what you sell** stays. Saving records the fixed live route and 25-second interval; staff do not tick them. TEST rows and TEST checkboxes grant no live authority. Ordinary annual renewal and the same six management actions as TEST only; DNS tools retain their separate gate. |
| TEST catalogue: `domains.enom_catalogue.enabled` | Off | **Registrars → account** Setup checklist **What you sell → Choose what you sell**; **TLDs** for Sync prices, pricing, publication and seller. Tick TLDs and terms first. Import does not enable processing, sales or select a seller. Scheduled refresh keeps costs current (see below). Publish and reselect as needed. Old TEST cart lines are removed. |
| Live evidence: `domains.enom_live.accounts[lowercase_uid].evidence` | Missing; P35 has not been obtained | Site admin installs a reviewed, dated, redacted Enom answer retained separately: `fingerprint` and canonical `site` must match this account, `confirmed_on` is a YYYY-MM-DD date, `reference` is its safe case/document ID, `sha256` identifies the retained answer, `currency` is `USD`, and `complete_history` must be confirmed `true`. `history.registration`, `.renewal` and (only if offered) `.transfer` carry the confirmed `timezone` string and integer `lag`/`retention` in seconds, within the existing history reader’s supported ranges. No values are prefilled. Activate saves the supported history settings from that evidence itself. A contract the current reader cannot support needs a code change, never guessed values. Do not create this evidence from fixture data. Missing/changed evidence refuses new authority. |
| TEST send limit: `domains.enom_test_sends_per_day`, `domains.enom_test_sends_per_minute` | Integers `1000` and `60`; `0` refuses all TEST requests | **Registrars → account** **API calls, this 24-hour window** shows the count for that login. These are our own safety limits. Each Enom TEST login (UID) has its own limit: a daily and minute ceiling in cache-backed windows. Server rows with the same UID share it. Failed and timed-out requests count. Counts expire with their windows; cache clearing can reset them. Admitted attempts are never refunded. Valid values are 0 to 100000; an invalid value or an unreadable count refuses sends. The development-only conversion collector is not counted, because it runs with the app stopped and a read-only database. The cache-backed guard starts with empty windows after cutover. |
| Registration: `domains.enom_writes.registration` | Off; TEST only | **Registrars**, **TLDs**, **Registrar requests**. Review Purchase at the Enom TEST API endpoint, request interval (at least 25 seconds), exact terms, processing and sufficient USD funds checked by preflight immediately before sending. Require native funding before one Purchase; original order, charge, ownership and full-term expiry must confirm completion. |
| Renewals: `domains.enom_writes.renewal`, saved `domains_enom_test_renewal` acceptance and `domains_billing_enabled` | Off / unaccepted / Off; TEST ordinary renewal only | **Registrars → account** Setup checklist **Renewals** is one switch for send acceptance (checks Extend, fixed TEST route, interval and USD balance), scheduled invoices and customer early renewals, written in one audited save. Either half left on, or early renewal, shows On. Off clears all of them, stopping new invoices and sends. Issued invoices stay payable, and paid renewals wait with `renewal_acceptance_required` until it is back on. An Enom account gets no new invoice while it can't send, TEST or Live, including with the site flag off and on a site set to the other environment. A save with invalid invoice days refuses to turn it on. NameSilo has one **Renewals** switch too: it sets `domains_billing_enabled` and `domains_manual_renewals_enabled` in one audited save, with no send acceptance, and Off leaves paid renewals going out. Review annual renewal catalogue support and processing separately. **Registrar requests** must show original charge and full-term expiry; late renewal needs the separate account switch below; redemption still needs support. |
| Late renewal: account **Late renewal** switch | Off; TEST only until Live evidence is recorded | **Registrars → account → Setup checklist → Late renewal**. Requires Renewals on. One year only, fresh owned-domain/expired-list status, exact expiry, TLD reactivation status and matching current renewal prices. No saved grace values are used. One immutable native invoice per expired cycle uses fresh USD cost plus the regular dollar margin, rounded up to a cent; its cost ceiling and fresh deletion deadline are frozen. Late invoices remain payable but never grant Auto Pay, including replacements for an expired ordinary invoice. Cancellation/refund GracePeriod is ignored. Clean unpaid invoices close at the exact deadline; paid/uncertain money remains for the existing review/refund flow. |
| Live late-renewal evidence: `domains.enom_live.accounts[lowercase_uid].late_renewal_evidence` | Missing; P35 is still required | The normal Live activation, history evidence and renewal opt-in remain required. A reviewed dated Enom answer must additionally establish the exact supported lifecycle contract: `contract` = `enom_grace_v1`, safe `reference`, retained-answer `sha256` (64 lowercase hex), UTC `verified_at` in DATE_ATOM format, `expiry_timezone` = `America/Los_Angeles`, `deadline` = `expiry_plus_delete_day`, `price` = `getextendinfo_check_renewal`. This names the only implemented reader, not a claim that Enom guarantees it. Confirm the authenticated GetDomainInfo timestamp timezone, GetTLDDetails Renewal DeleteDay offset and reactivation flags, matching GetExtendInfo/Check renewal cost, and UpdateExpiredDomains fee/term semantics for this account before installing evidence. If Enom describes different rules, change the reader first. Never build this evidence from TEST captures or TLD database defaults. The switch is encrypted, account-bound and binds the evidence hash; changed evidence invalidates it. No evidence is shipped. |
| Owner requests: `domains_manual_renewals_enabled` | Off; works only while Renewals is on | **Registrars → account** **Renewal invoices and reminders → Customer can renew early**. Enable one account at a time and reload. Off stops new owner invoices only; existing debts remain payable. Billing needs processing, active native authority and a genuine confirmed acquisition/adoption anchor; display fixtures cannot qualify. |
| Invoice calendar: `domains_issue_days`, `domains_due_days` | 21 / 7 days before confirmed expiry | **Registrars → account** **Renewal invoices and reminders → Edit schedule**. Require whole days: `3 ≤ due < issue ≤ 365`. Scheduled issuance runs from issue day up to, but excluding, due day. An invoice the customer asks for after the due day is due that day, until the last day to order. Uses billing-clock and confirmed-expiry dates without timezone conversion. Invalid saved calendars refuse new debt. Later changes retain issued amount, term and dates. |
| Owner auto-renew: domain `renewal_policy.owner_auto_renew` | On when absent; account invoice gates still Off | **Domains → Domains → domain** shows Owner auto-renew changes; customer **Domains → domain** has the switch. Off cancels the unpaid renewal invoice and stops future scheduled invoices, complimentary cycles and Auto Pay. An invoice with a processing payment stays; the runtime cancels it if that payment fails. A partly paid invoice refuses Off until staff cancel it, which returns its payment. Staff **Turn off** and **Block renewals** on the domain page treat the invoice the same way. On restores only that preference, and the next billing run issues a new invoice before the due date. It does not change registrar auto-renew or prevent an otherwise eligible Renew now request. Staff/adoption stops and native cancellations take precedence. |
| Owner **Renew now** | Unavailable until owner requests and processing are enabled | **Domains → Domains**, **Registrar requests**, native **Invoices**. Request before the confirmed expiry date, including after the usual due day; a new late invoice is due today. The expiry date itself refuses online renewal. Offer only terms within ten years ahead; repeat the same request to reuse its invoice. A cancelled/review cycle needs staff disposition; do not create duplicate debt. Provider acceptance may support fewer terms than billing offers. |
| Renewal **Auto Pay** and native `settings.credits_auto_use` | No Domains Auto Pay switch; native credit use defaults On | New ordinary scheduled USD invoices apply sufficient allowed credit first. AE Stripe alone collects the remaining balance under the frozen agreement and consent count (up to three temporary-refusal retries 48 hours apart before due). Manual, late and unsupported debt never auto-charges. If the first charge doesn't start, minute work starts it again until the due day, once for each invoice. Staff use the native invoice and AE payment records; only succeeded transactions prove payment. |
| Management: `domains.enom_writes.management`, saved `domains_enom_test_management` acceptance; `domains_dns_tools` | Off / unaccepted / Off | **Registrars → account → Domain settings**: **DNS, nameservers and contacts** and **DNS tools** switches, **Domains → Domains**, **Registrar requests**. TEST supports nameservers, lock, DNS, SRV and DS only. DNS/SRV/DS also need DNS tools on; whole-list DNS/SRV edits require complete current inventory. Verify each change by readback; uncertain writes get reads only. Other management capabilities remain unavailable in this composition. |
| Inbound transfer: `domains.enom_writes.transfer`, saved `domains_enom_test_transfer` acceptance; `domains_transfer_endings`; creation/previous lock days | Off / unaccepted; no saved allowlist means the TLDs with Transfers on in What you sell; `domains_transfer_creation_lock_days=60`, `domains_transfer_previous_lock_days=60` (0–365) | **Registrars → account** Setup checklist **Transfers (experimental)** switch, TEST only and audited. Live uses `domains.enom_live.transfer` and separate encrypted `domains_enom_live_transfer` acceptance; the account row shows Off with the Activate helper. TEST opt-ins cannot authorize Live. **What you sell → Choose what you sell**, **TLDs**, **Registrar requests**. Acceptance records the environment-specific TP_CreateOrder route/interval. Tick annual terms and Transfers; confirm USD balance and complete transfer charge history with timezone/lag/retention. Deployment sets ending/lock policy. Require fresh provider/RDAP checks and owner code via POST. Code edits stop at verified payment +30×24 hours (UTC); status/charge/owned added-year expiry must agree. No provider-supported TEST transfer fixture is accepted yet: the switch is for trying it on TEST, and it does not prove transfers work. |
| Customer reminders; native staff notifications | Optional renewal/expiry schedule Off; staff alerts use native inbox without a Domains toggle | **Registrars → account** **Edit reminders**, domain page **Mark reminder checked** on open alerts, **Registrars** balances, native staff inbox. Verify templates, channels, customer preferences and authorized recipients. Paid missing-code and recorded-credit notices remain independent of optional reminders. Confirm actual delivery separately; reviewing an uncertain handoff retains its claim and sends nothing. |

The scheduler queues a price feed when it is due. Enom only reads prices when the account allows catalogue reads. In Live this requires `domains.enom_live.catalogue`. When reads are off, including identity-only Live setups, a due feed can show **Sync failed** without contacting Enom. Check the account settings before troubleshooting the connection.

A successful feed is next due 24 hours later. A failed feed retries with backoff and shows **Sync failed** under **TLD prices** in the account's Setup checklist. **Prices stay current for** controls how long new orders can use saved costs. The default is 48 hours and the range is 24 to 168 hours. A limit above 24 hours leaves room for a delayed refresh. Use **Sync prices** to request a refresh after accepting terms. If a feed failed, fixing the cause and pressing **Sync prices** leaves the scheduled retry time in place. A checkout price check covers one order and never refreshes the catalogue.

Keep catalogue reads enabled while sent operations need reconciliation. Discovery, reads and writes share one daily allowance. Leave room for renewal and reconciliation. Readiness checks and each send refuse invalid bindings. Deployment can still boot the application.

Read-only recovery can hold queued work as **Registrar writes disabled** while write opt-ins are off. After re-enabling writes, review and release those holds before resuming processing.

Each account's **Setup checklist** on Registrars reports saved local gates only; opening staff pages is not a provider
probe. Leave NameSilo sales and adoption off until their separate
acceptance is complete. Native server-edit permission includes access to saved credentials.

## Feature acceptance before reopening

Use isolated synthetic cases for failures, date boundaries and second cycles. Use only explicitly
approved TEST accounts, names, contacts and payment methods for provider checks. Record native
invoice/item/request IDs and actual TEST call deltas privately; browser submissions undercount
physical calls. A TEST receipt never qualifies live writes.

| Check | Required result |
| --- | --- |
| Registration and daily cap | Unpaid/partial funding sends nothing. One funded request sends once; duplicate worker delivery and reconciliation never resend Purchase. A low-cap isolated test refuses before send and keeps its reservation count. Capped scheduled reads can continue when calls return; a held write needs its supported audited disposition. |
| Billing and owner actions | Check issue/due boundaries, a request after due but before expiry, and refusal on expiry. Repeat requests reuse debt. Toggle auto-renew Off/On twice; verify staff audit, no registrar call, the unpaid invoice cancelled on Off and one new invoice after On. Complete a renewal, then qualify a second cycle; the settled earlier invoice must not block it. |
| Collection | Check sufficient credit, no agreement, owned/foreign agreement, disabled gateway, manual request, decline, asynchronous/partial payment and timeout. Only settled full native funding permits registrar execution; unknown collection retains evidence and has no retry. |
| Management and transfers | Check stale/missing inventory, unsupported actions, foreign owner, stale form, paused processing and revoked acceptance. Confirm supported management by fresh readback. Transfer pending/needs-action/unknown never implies completion or resend. Qualify code/deadline recovery offline until a supported TEST transfer fixture exists. |
| Notifications and staff permissions | Check authorized native inbox recipient and link, no customer/unauthorized staff alert, duplicate suppression, missing template/channel, render failure and uncertain handoff. Inspect queue failures and delivered test mail independently. |

## Rollback boundaries

Before reopening the application, restore the matching database, files and encryption
keys from a backup whose restore has been rehearsed. Verify retained identities, money,
schema and the catalogue activation receipt before restarting workers.

The first restarted entry point crosses the simple-restore boundary, even while web
maintenance is still active. After any new obligation, credit, native write or provider
request, stop new work, retain current database/files/keys and reconcile an explicit
repair plan. An old dump can erase a real provider purchase or credit. Identify every
post-backup native and provider outcome before any reviewed restore or repair.

| Stop or rollback case | Required action |
| --- | --- |
| New invoice or sale pause | Turn **Renewals** off on the account page; withdraw intended sales and pause processing separately. Issued invoices, native credit and payments already reserved by AE remain obligations. |
| TEST write acceptance revoked | Clearing renewal, management or transfer acceptance stops new sends, and Renewals off also stops new invoices; already sent work can reconcile while its deployment opt-in remains on. Unsent management work may send if acceptance is restored. Pause processing before changing acceptance. |
| TEST deployment opt-in removed | Stops that action's new writes, not necessarily provider reads. Another enabled TEST action can keep the shared runtime available: sealed uncertain management changes can still reconcile with management off and renewal on. Check each retained attempt and reader; stop relevant entry points/egress explicitly if all calls must stop. Preserve binding/evidence and arrange reviewed read-only reconciliation before reopening. Closing egress is not outcome proof. |
| Gateway charge or registrar request may have started | Retain current database/files/keys, invoice transactions, original payment command and provider IDs. No blind gateway/registrar retry, downgrade or old-dump restore. Reconcile the original attempt first. |

Uninstall and migration `down()` retain evidence; they do not undo purchases, refunds,
invoices or reservations. A seller change changes future offers only.
It cannot migrate holdings, restore legacy authority or settle an unknown operation.

Before verifying the cache-backed TEST release on a retained demo, drain the old
workers and back up the database. Remove the two retired tables,
`domains_enom_test_send_accounts` and `domains_enom_test_sends`, before verification.

### Stored-schema changes before production

No production installation exists yet. Before the first production install, every
stored-schema change reaches the demo by a fresh install; releases ship no
conversion of retained schema. After the first production install, a retained
database changes only by a release that ships its own schema step (below).

The release that moves renewal attempts to the operation step, attempt and evidence
tables registers a baseline without the four retired renewal columns. A retained
database from the earlier JSON-backed release has 42 tables, so the installer refuses it
with its history intact. Use this fresh-install procedure for the demo:

1. Pause sales, renewals and processing, then drain workers until no claim, send or
   registrar read is running. On the original installation, reconcile every sealed or
   uncertain attempt against the registrar and payment ledger using the original order
   or charge identifiers. Any unresolved attempt blocks the swap.
2. Keep the matching database dump, package archive and encryption keys from before the
   swap. Rehearse that restore before replacing anything.
3. List every money, provider and audit fact that must carry forward: paid invoices,
   credits, refunds, registrar orders and charges, reconciliation outcomes and staff reviews.
   Verify each against the provider and the ledger, and record it privately.
4. Replace the demo with a fresh install of the new package. Recreate only the reviewed
   facts from step 3 before reopening.
5. Confirm the full check records a fresh verification receipt. A reinstall of the same
   package must keep every attempt and evidence row.

Never point the new package at the old database.

### Schema steps after launch

The November baseline uses the frozen definitions in `Domains/Installation/Baseline/`
and seeds no rows. Keep those definitions, `Registry::BASELINE_SCHEMAS` and the
baseline migration unchanged. `tests/test_metrics.py` fails when a definition changes.
Keep `Registry::SCHEMAS` current and ship each later change with a new migration after
the baseline.

A feature's schema class returns its baseline class's definitions until the feature
changes a table. To change one, replace that call with the feature's own full
definitions and ship the migration in the same change.

- Its name has a later date and contains `domains`. It extends `Installation\SchemaChange`.
- `apply()` makes the change. `schemas()` lists classes defining each table the step
  creates or changes, as the step leaves them; like the baseline, they never change.
  A step that also converts rows extends `verify()` with a check of those rows.
- A released step never changes; a later change is a new step. No step drops a table yet.

The installer runs pending steps from the native install, upload and upgrade, and when
a Domains server is created, under its lock. It requires the recorded Domains migrations
to be an exact prefix of the package's list and the tables to match the shape that
prefix leaves. It runs each pending step in order and records it only after the step's
check, then checks the full current shape before it records verification. While a step is
pending, every new order is refused with a maintenance message before its invoice, the log
names the staff fix, and processing refuses. Deleting the verification record is not a pause.

For a release that carries a schema step:

1. Pause: turn processing and **Renewals** off on every Domains account and withdraw
   intended sales.
2. Drain workers until no claim, send, registrar read or queued Domains job is running.
   Sealed and uncertain attempts stay as they are; the step must keep them.
3. Back up the database with the matching package archive and encryption keys, and
   confirm the backup restores.
4. Rehearse on a private clone restored from that backup: upload the package and confirm
   the step is recorded after the baseline, the full check records verification, and
   every invoice, payment, credit, operation and evidence row is unchanged. On MariaDB
   also run `tests/test_schema_step_mariadb.py`.
5. Upload the package. Confirm the same three results.
6. Reopen: turn processing and **Renewals** back on per account once the feature checks
   above pass, and confirm one checkout.

If the upgrade stops, it has recorded nothing:

- "Domains migration history does not match this package": the database belongs to
  another package. Keep processing paused; upload the package that recorded it, or
  restore the backup taken with that package.
- "Domains tables differ from the shape their recorded migrations leave": schema changes
  commit as they run, so a step that stopped part way can leave its change unrecorded.
  Restore the backup from step 3 and upload again. Never repair tables or migration rows by hand.
- Any other step error: the step is not recorded, but its changes may remain. Restore the
  backup from step 3, fix the cause and upload again.

## Support decisions

Capture the safe operation/domain IDs, original registrar account and environment,
generation, state/reason, invoice/payment references, seal/send disposition, confirmed
expiry and last successful observation time. Inspect original encrypted evidence only
through current authorized staff tools. Check current account permissions and binding
before action; customer screenshots and native `Active` status do not prove ownership,
provider success or funding. Native service expiry stays null; provider-confirmed expiry
and invoice due dates are separate facts.

| State or report | Staff response |
| --- | --- |
| New offer unavailable | Inspect selected seller revision, accepted exact terms, price freshness, registry/annual renewal support and below-cost publication alert. Ask the customer to refresh the offer. Never fall back to another account |
| Old cart after a seller switch | Re-search/re-admit the line. Switching back does not revive an old revision receipt. Verify no native order/debt survived a refused checkout |
| Unpaid bound order | Retain original invoice, account and reservation. A later seller switch must not reprice or rebind it. Funding follows native payment evidence; missing transfer code is supplied only through the owned form |
| Paid setup/code hold | Inspect the safe setup/cutoff reason and the owned correction action. Before any credit, require current exact funds and definitely-unsent proof; only the supported audited action may refund |
| Pending or uncertain after a seal | Keep the original reservation/account and read/reconcile the original attempt. Timeouts, malformed replies and missing order IDs are not failure proof. No resend, fallback, automatic credit or manual unsent relabel |
| Below-cost renewal | Bill the owned retail and inspect the staff margin alert. Issued amount is frozen. No automatic surcharge/supplemental invoice or dispatch floor. A complimentary cycle needs separate audited term/currency/cap authority |
| Complimentary cap exceeded or cost unknown | Keep held and inspect current provider evidence. Do not increase the cap or infer zero cost. Any new authority requires its explicit audited workflow |
| Auto Pay pending or uncertain | Inspect AE Stripe's original payment command, native transactions and webhook outcome. A reservation is not settlement; never charge again to resolve uncertainty |
| Owner auto-renew off or late Renew now | Check the local preference separately from staff/cancellation/adoption stops. Turning it off cancels unpaid renewal debt unless a payment is processing or money is already on it. An eligible owner request can issue before expiry, even after the scheduled cutoff. Expiry-day requests go to support |
| Late/stale paid renewal | Retain issued debt, original base/expected expiry and holder account. Preference/seller changes do not erase it. Reconcile current eligibility; never purchase an extra year to clear a stale status |
| Cancelled/suspended native service | Retain the domain ledger, financial history and global reservation. Use the documented native lifecycle/owned stop controls. Cancellation is not evidence of provider nonownership or an unsent purchase |
| Missing native owner/order/service | Stop acquisition/renewal work and inspect the saved discrepancy. Retain the name reservation and history; do not recreate or reassign native identity from a provider observation |
| Failed/partial managed-record read | Preserve the last successful inventory and watermarks. Inspect the current hold; use the supported audited Resume scheduled reads action, then require a complete current-identity read before editing |
| Binding or key drift | Pause affected work, restore the original binding/key material and inspect authority. Re-verification with a different account does not rebind retained history |
| Notification handoff unknown | Inspect the original claim/provider delivery independently and record staff review. Never release/resend the original claim; queue acceptance is not delivery proof |
| Partial retained schema or missing activation receipt | Stop processing, preserve the database and restore or verify the matching installation. |

Repeated switching must leave both holding accounts operational for read-only facts,
financial reconciliation, renewals and reminders. Review account rotation lag, balance
forecasts, held renewals near expiry and failed native jobs independently of the seller.
If financial/expiry proof is incomplete, retain the unknown state and escalate with the
safe references and expiry deadline; do not silently abandon the renewal obligation.

## Live composition qualification

Keep every live opt-in off through upgrade. Configure and verify a dedicated live identity with
all live actions off. Bind its canonical site deliberately, then supply the exact account fingerprint
and approved daily limits in deployment configuration. Enable only separately approved actions.
Restart workers after configuration changes. Keep TEST credentials and acceptance separate.

The installed offline live test uses a socket-free transport. It proves native funded registration,
ordinary renewal, original charge/expiry reconciliation and pre-send refusals. It grants no provider,
production access or spending approval. Qualify the actual account, rates, site and shared database
before enabling production. Spend limits bound admitted costs; a provider charge discrepancy still
requires staff review and never permits a second write. Retained reservations are not actual charges.

### Deployment request policy

`domains.provider_send_guard` defaults to `null`. A deployment may supply a callable
`fn(string $registrar, string $environment, string $command, \DateTimeImmutable $utcNow): void`
to audit or refuse each physical registrar request. The final `Registrars\Accounts\ProviderSendGuard` class
exposes `CONTRACT = 1` and `beforeSend(string $registrar, string $environment, string $command): void`;
its docblock lists every exact command string. All built-in physical senders call this method. Registrar names are `enom` and `namesilo`;
environments are `test` (including NameSilo OTE) and `live`. The instant comes from the extension
clock converted to UTC. Workers retain their monotonic deadlines. No credentials, parameters or responses
are supplied. Throwing or invalid configuration refuses the send and discards the exception.
Enom uses its existing not-sent call-refusal path, retaining retryable operation evidence.
Live call reservations remain charged, including refused sends. An Enom TEST request refused by this guard or by the send limit is not counted. An attempt admitted by the limiter stays counted if its deadline then expires before sending. Null adds no policy.
The callback must finish promptly. Both registrars deduct it from the monotonic request budget
and refuse the send if the remaining budget is exhausted.

The policy covers Enom identity/balance enrollment, named reads (catalogue, retained adoption,
observation, reconciliation and Check balance), plus runtime acquisition, renewal, management
and ancillary reads. NameSilo's shared read transport covers key enrollment, Check balance,
catalogue, adoption, observation and reconciliation through interactive and background routes.
NameSilo purchases, renewals and management go through its
[admitted transport](design/namesilo-admitted-transport.md), which calls the same guard. A deployment that
registers its own exchange owns its send policy too.
