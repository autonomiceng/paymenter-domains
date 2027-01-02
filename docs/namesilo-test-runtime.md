# Test registrar accounts

For setting up Enom TEST or NameSilo OTE on a demo or local site. A test result never qualifies a Live account.

## By hand

1. Set `domains.enom_identity.environment` or `domains.namesilo_account.environment` to `test` in the [site
   configuration](settings.md#site-configuration). The site needs the [shared queue and
   cache](runtime.md#what-the-site-must-provide).
2. Connect the account under **Domains → Settings → Registrars**.
3. Sync prices, choose the TLDs to sell and turn **Registrar requests** on. It starts off. Turning it off stops sends
   and keeps reads and reconciliation running.

## NameSilo OTE

- Requests go to `https://ote.namesilo.com` only. Calls and spend are counted apart from Live, with our own
  [limits](settings.md#site-configuration).
- OTE is closed during the .com and .net drop windows, and accepts only NAMESILO.COM nameservers.
- A registration reply has no order number, so it completes when one matching order appears in the order history. The
  built-in values for that, measured on OTE, are UTC dates, a 120 second delay and 30 days of history. A saved history
  setting replaces them.
- Each history read counts toward the limit of five, even when it confirms nothing. After the fifth the checks stop and
  staff are asked to check with NameSilo and record its answer.

## Test setup commands

For demo and local sites only. The commands come from `tests/Support/demo-console.php`; the package does not ship
them. Each command refuses on a production site, when `domains.enom_identity.environment`
is not `test`, and on a server that is not an enabled Domains server or holds a live account; the refusal names
the fix. Credentials are read as one JSON object from standard input. Every setup change goes through the
reviewed staff writers in the name of `--staff=<email>`.

- `domains:test-configure <server>` verifies and saves Enom TEST credentials; `domains:test-enroll <server>` connects
  a NameSilo OTE key. Repeating either with the same credentials changes nothing.
- `domains:test-prepare <server> com:10 ...` reads the account feed and each named ending's facts once, then turns on
  the TEST renewal and management reviews and processing, saves the demo value of each site rule nobody has saved, and
  sells each named ending with no seller yet. With `--first-free` it sells only the first named ending that no other
  account has as its seller, paused sales included, and prints which one.
- `domains:test-rules` saves the demo rules under Domains > Settings: price age, unpaid orders, renewal invoices, early
  and late renewal and reminder emails. It names no server, because the rules cover every registrar account. Repeating
  it changes nothing.
- `domains:test-catalogue <server>` turns on TEST transfers and sets up sales for every ending in the account feed that
  no other account sells: registration and transfer at every term, or registration alone where the terms refuse
  transfers. Endings it already sells are widened, so a rerun restores the full catalogue. The catalogue worker
  reads the facts new sales lack. For NameSilo it first checks one name on each ending, 12 to a list; an ending whose
  check gets no answer is not sold, and its sale stops if it was on sale.
  When no check answers, it refuses and changes nothing. It prints one JSON summary listing each refused ending
  with its reason. Run it for each TEST account; the first run claims endings both accounts price.
- `domains:test-refresh <server>` reads the account feed and each sold ending's facts once; a failed, deferred or
  busy read refuses and is not retried.
- `domains:test-readiness <server> [--json]` reports saved facts and one check per setup step without registrar
  requests, for at most 25 sold endings. `domains:test-proof <server> [--also=<id>]` prints the paused-site digest,
  whether nothing runs and each open request with whether it was never sent, reading at most 1,000 rows per table;
  when the site cannot pause it exits 1 and names the fix.
