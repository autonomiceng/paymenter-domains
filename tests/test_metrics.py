# MIT, Copyright (c) 2026 Autonomic Engineering.
import hashlib
import json
from pathlib import Path
import re
import subprocess
import sys
import tempfile
import unittest

ROOT = Path(__file__).resolve().parents[1]


sys.path.insert(0, str(ROOT / 'scripts'))
from metrics import (code_only, json_key_sites, money_write_sites, operation_write_sites, operation_writer, wait_checkpoints,
                     wait_sites, without_strings)

# The tables every store starts from. Current schemas follow this code, so no other check sees it change.
BASELINE_SHA256 = '9e760bf35915c963820c12a48c0901b4c76831f86926afb60dab60af374ee4dc'

# Operation state, reason and revision writes, issue and lease decisions. Operations::apply
# owns them all; a new site anywhere else must call the owner instead. Counts may only decrease.
FROZEN_OPERATION_WRITES = {
    'Operations/Authority/Operations.php': {
        'ORM fill safe_code': 1, 'ORM fill state': 1, 'issue': 1,
        'raw forwarded update': 1, 'ORM forwarded forceFill': 1, 'lease rule': 1,
    },
}


def write_refusals(root, frozen, scanner, fix, skip=()):
    actual = {path.relative_to(root).as_posix(): sites for path in sorted(root.rglob('*.php'))
              if path.relative_to(root).as_posix() not in skip and (sites := scanner(path.read_text()))}
    problems = []
    for file in sorted(actual.keys() | frozen.keys()):
        found, allowed = actual.get(file, {}), frozen.get(file, {})
        if file in frozen and not allowed:
            problems.append(f'{file}: no frozen kinds; remove the file entry.')
        for kind in sorted(found.keys() | allowed.keys()):
            lines, count = found.get(kind, []), allowed.get(kind, 0)
            if kind in allowed and count <= 0:
                problems.append(f'{file}: {kind}: remove the empty frozen entry.')
            elif len(lines) > count:
                problems.append(f'{file}:{",".join(map(str, lines))}: {kind}: '
                                f'{len(lines)} sites, {count} frozen; {fix}')
            elif len(lines) < count:
                problems.append(f'{file}: {kind}: {len(lines)} sites, {count} frozen; shrink the frozen list.')
    return problems


def operation_write_refusals(root, frozen):
    return write_refusals(root, frozen, operation_write_sites, 'call the operation owner instead.')


# Stored waits in tests (file: kind: count). Support/stored-waits.php owns the pairs and their facts;
# every other site is a wait label, a legacy or history row, a raw ledger or input fixture, or an
# action that is not yet proved through checkedWait or refusedWait. Counts may only decrease.
WAIT_OWNER = 'Support/stored-waits.php'
FROZEN_WAIT_SITES = {
    'Support/ConsumerFixtures.php': {'ledger read': 2},
    'Support/acquisition-evidence-fixture.php': {'ledger read': 3, 'ledger write': 2},
    'Support/captured-charge-review.php': {'ledger read': 1, 'ledger write': 2},
    'Support/departure-render.php': {'seed': 1, 'unchecked run': 1},
    'Support/enom-registration-contracts-cases.php': {
        'unchecked addPayment': 1, 'unchecked commerceCheckout': 2, 'unchecked operation': 1,
    },
    'Support/enom-transfer-capacity-cases.php': {'unchecked run': 1},
    'Support/frozen-contact-lifecycle.php': {'unchecked commerceCheckout': 1, 'unchecked commerceLegacyCheckout': 1},
    'Support/hook-attribution.php': {'unchecked operation': 4},
    'Support/installed-fresh.php': {'ledger read': 1},
    'Support/late-contact-matrix.php': {'input write': 11},
    'Support/management-attempts.php': {'ledger read': 2, 'ledger write': 3},
    'Support/mariadb-operation-schema.php': {'ledger read': 5, 'ledger write': 2},
    'Support/mariadb-receipt-lock-order.php': {'ledger read': 1, 'wait literal': 1},
    'Support/mariadb-schema.php': {'ledger write': 3, 'wait literal': 1},
    'Support/namesilo-renewal-readback.php': {'ledger read': 1, 'ledger write': 2},
    'Support/native-commerce.php': {'input write': 1},
    'Support/native-paid-baseline-cases.php': {'unchecked commerceCheckout': 1, 'unchecked operation': 1},
    'Support/native-paid-hooks-cases.php': {'unchecked operation': 3},
    'Support/operation-fixture.php': {
        'unchecked commerceCheckout': 1, 'unchecked commerceLegacyCheckout': 1, 'unchecked execute': 1,
        'unchecked readyCheckout': 1, 'unchecked submitCode': 1,
    },
    'Support/owned-tone-cases.php': {'seed': 2},
    'Support/paired-driver.php': {'unchecked commerceCheckout': 1},
    'Support/rate-limit-cases.php': {'unchecked execute': 5},
    'Support/renewal-attempts.php': {'ledger read': 7, 'ledger write': 9},
    'Support/renewal-deadline-cases.php': {'ledger read': 1, 'ledger write': 3},
    'Support/renewal-holding.php': {'ledger read': 3, 'ledger write': 1},
    'Support/runtime-activation.php': {'seed': 2},
    'Support/seller-switch-lifecycle.php': {
        'unchecked commerceCheckout': 2, 'unchecked execute': 3, 'unchecked operation': 1,
        'unchecked paymentAccepted': 1,
    },
    'Support/staff-filter-lookalikes.php': {'wait literal': 2},
    'Support/staff-operation-fixture.php': {'ledger read': 1, 'ledger write': 2},
    'Support/staff-panel.php': {'input write': 1},
    'Support/staff-release-states.php': {'input write': 2, 'unchecked retireUnpaid': 1},
    'Support/staff-transfer.php': {'unchecked run': 1},
    'Support/transfer-completion-enom-fixture.php': {'unchecked execute': 1},
    'Support/transfer-completion-namesilo-fixture.php': {'unchecked execute': 1, 'unchecked run': 1},
    'Support/transfer-dispatch-fixture.php': {'input write': 1, 'unchecked execute': 3},
    'Support/transfer-fixture.php': {
        'seed': 1, 'unchecked commerceLegacyCheckout': 1, 'unchecked readyCheckout': 1, 'unchecked submitCode': 1,
    },
    'Support/transfer-input-evidence-ready.php': {'input write': 1, 'unchecked paymentAccepted': 1},
    'Support/transfer-input-fixture.php': {'unchecked commerceLegacyCheckout': 1},
    'acquisition-retirement-cron-test.php': {'unchecked addPayment': 1, 'unchecked commerceCheckout': 2},
    'acquisition-retirement-gateway-returns-test.php': {'ledger read': 1},
    'acquisition-retirement-refusals-test.php': {
        'unchecked addPayment': 3, 'unchecked commerceCheckout': 2, 'unchecked creditRetired': 1,
    },
    'acquisition-retirement-reissue-rollback-test.php': {'unchecked commerceCheckout': 1},
    'acquisition-retirement-review-test.php': {'ledger write': 1},
    'acquisition-retirement-test.php': {'unchecked addPayment': 1, 'unchecked commerceCheckout': 2},
    'cancelled-renewal-payment-test.php': {
        'unchecked addPayment': 15, 'unchecked creditRetired': 8, 'unchecked invoice': 9, 'unchecked retireUnpaid': 4,
        'unchecked run': 1,
    },
    'cancelled-renewal-receipt-owner-test.php': {'unchecked addPayment': 2, 'unchecked retireUnpaid': 1},
    'complimentary-acquisition-receipt-test.php': {
        'unchecked addPayment': 4, 'unchecked commerceCheckout': 1, 'unchecked creditRetired': 3,
        'unchecked execute': 3, 'unchecked run': 1, 'unchecked submitCode': 2,
    },
    'complimentary-call-history-closure-test.php': {'ledger read': 1},
    'contact-setup-test.php': {'unchecked commerceLegacyCheckout': 1},
    'customer-renewal-history-test.php': {'unchecked addPayment': 1},
    'departure-credit-actions-test.php': {'unchecked addPayment': 7, 'unchecked run': 1},
    'dns-summary-readback-test.php': {'ledger write': 1},
    'domain-state-parity-test.php': {'seed': 2, 'unchecked retireUnpaid': 1},
    'domain-summary-managed-test.php': {'seed': 3},
    'domains-list-rows-test.php': {'wait literal': 2},
    'enom-multiyear-native-test.php': {'ledger read': 1, 'ledger write': 2},
    'invoice-binding-test.php': {'unchecked commerceCheckout': 5},
    'late-renewal-deadline-test.php': {
        'unchecked addPayment': 3, 'unchecked invoice': 5, 'unchecked run': 7,
    },
    'management-privacy-test.php': {'unchecked run': 14},
    'management-progress-test.php': {'ledger read': 1},
    'management-send-recovery-test.php': {'ledger read': 1},
    'missing-next-step-test.php': {'wait literal': 2},
    'namesilo-profile-operations-test.php': {'ledger read': 1, 'ledger write': 1},
    'native-paid-runtime-ports-test.php': {'unchecked operation': 1},
    'observation-acquisition-work-test.php': {'wait literal': 2},
    'observation-namesilo-followup-test.php': {'unchecked run': 1},
    'observation-test.php': {'ledger write': 1},
    'offer-pay-check-test.php': {'unchecked commerceCheckout': 2, 'unchecked creditRetired': 2, 'unchecked stop': 9},
    'operation-writer-test.php': {'ledger read': 2, 'ledger write': 4},
    'order-payment-test.php': {'wait literal': 15},
    'owner-renewal-retained-test.php': {'wait literal': 3},
    'owner-renewal-test.php': {
        'unchecked addPayment': 1, 'unchecked invoice': 4, 'unchecked retireUnpaid': 1, 'unchecked run': 2,
    },
    'pay-check-test.php': {'unchecked commerceCheckout': 1, 'unchecked stop': 1},
    'provider-send-guard-operation-test.php': {'ledger read': 1},
    'refund-renewals-test.php': {'ledger read': 3, 'ledger write': 8},
    'registrar-balances-test.php': {'seed': 1, 'unchecked addPayment': 1},
    'registrar-purchase-answer-test.php': {'ledger read': 1},
    'registration-enom-refusal-test.php': {'ledger read': 1},
    'registration-namesilo-test.php': {'unchecked execute': 1},
    'reminder-transfer-test.php': {'input write': 1},
    'renewal-attempt-reader-test.php': {'ledger read': 2, 'ledger write': 4},
    'renewal-autopay-test.php': {
        'unchecked addPayment': 8, 'unchecked invoice': 31, 'unchecked retireUnpaid': 6, 'unchecked run': 1,
    },
    'renewal-billing-margin-test.php': {'unchecked invoice': 5, 'unchecked run': 1},
    'renewal-billing-test.php': {'unchecked addPayment': 1, 'unchecked invoice': 12, 'unchecked run': 2},
    'renewal-cycles-test.php': {'wait literal': 2},
    'renewal-deadline-test.php': {'ledger read': 2, 'ledger write': 3},
    'renewal-dispatch-test.php': {'wait literal': 1},
    'renewal-safety-test.php': {'unchecked addPayment': 1, 'unchecked invoice': 1, 'unchecked run': 13},
    'renewal-worker-contention-test.php': {'wait literal': 2},
    'runtime-operations-test.php': {
        'unchecked commerceCheckout': 1, 'unchecked invoice': 1, 'unchecked operation': 1,
    },
    'runtime-presenter-test.php': {
        'seed': 1, 'unchecked addPayment': 1, 'unchecked commerceCheckout': 1, 'unchecked creditRetired': 2,
    },
    'runtime-wire-registration-test.php': {
        'unchecked commerceCheckout': 2, 'unchecked invoice': 1, 'unchecked operation': 4, 'unchecked run': 3,
    },
    'runtime-worker-test.php': {'unchecked invoice': 3, 'unchecked operation': 3, 'unchecked run': 3},
    'schema-test.php': {'ledger read': 2, 'ledger write': 3},
    'staff-domain-record-edits-test.php': {'ledger write': 1},
    'staff-domain-status-test.php': {'input write': 1, 'wait literal': 16},
    'staff-domain-unreadable-test.php': {'ledger read': 1, 'ledger write': 1},
    'staff-domains-list-test.php': {'wait literal': 2},
    'staff-domains-test.php': {'wait literal': 1},
    'staff-hold-unpaid-test.php': {
        'unchecked addPayment': 2, 'unchecked paymentAccepted': 2, 'unchecked submitCode': 1,
    },
    'staff-navigation-badges-test.php': {'seed': 1},
    'staff-open-renewal-invoice-test.php': {'seed': 1},
    'staff-operation-lease-test.php': {'ledger read': 1, 'ledger write': 1},
    'staff-operation-reads-test.php': {
        'ledger read': 5, 'ledger write': 4, 'unchecked addPayment': 1, 'unchecked invoice': 4, 'unchecked run': 10,
    },
    'staff-price-cost-alert-test.php': {'seed': 1},
    'staff-registration-pending-test.php': {'ledger read': 1},
    'staff-renewal-release-test.php': {'ledger read': 4, 'ledger write': 1},
    'staff-request-page-test.php': {'wait literal': 3},
    'status-pages-test.php': {'seed': 2, 'unchecked submitCode': 1},
    'status-pill-test.php': {'wait literal': 1},
    'status-sets-test.php': {'wait literal': 3},
    'status-tones-test.php': {'wait literal': 2},
    'terminal-proof-test.php': {'ledger read': 1},
    'test_installed_comp_account_recovery-test.php': {
        'unchecked commerceCheckout': 1, 'unchecked paymentAccepted': 1, 'unchecked run': 2,
        'unchecked submitCode': 1,
    },
    'test_installed_comp_account_transfer-test.php': {'unchecked execute': 4},
    'test_installed_customer_renewal_options-test.php': {'seed': 1, 'unchecked invoice': 2, 'unchecked run': 1},
    'test_installed_registrar_account_counts-test.php': {'seed': 1},
    'transfer-ceiling-test.php': {'unchecked execute': 2},
    'transfer-completion-test.php': {
        'unchecked execute': 3, 'unchecked invoice': 2, 'unchecked run': 27, 'unchecked submitCode': 1,
    },
    'transfer-dispatch-namesilo-test.php': {'ledger read': 3},
    'transfer-dispatch-refusals-test.php': {'unchecked execute': 9, 'unchecked run': 2, 'unchecked submitCode': 1},
    'transfer-input-contacts-test.php': {'unchecked paymentAccepted': 1, 'unchecked submitCode': 1},
    'transfer-inputs-test.php': {
        'input write': 2, 'unchecked commerceCheckout': 2, 'unchecked paymentAccepted': 5, 'unchecked submitCode': 11,
    },
    'transfer-watch-deadline-test.php': {'ledger write': 4},
    'unpaid-hold-test.php': {
        'seed': 1, 'unchecked addPayment': 11, 'unchecked commerceCheckout': 2, 'unchecked creditRetired': 3,
        'unchecked execute': 1,
    },
}
# Each owning fixture phase checks the wait it leaves; dropping a checkpoint is refused.
FROZEN_WAIT_CHECKPOINTS = {
    'Support/operation-fixture.php': 6, 'Support/transfer-fixture.php': 5, 'Support/transfer-input-fixture.php': 2,
    # The staff editor test has its own fixture. Both unpaid checks stay with checkout.
    'runtime-presenter-test.php': 2,
}
# 'waiting' is the stored wait wherever it appears, except as another vocabulary's ordinary word. Each such use is
# listed here by file and count, with its meaning, and is added to that file's allowed wait literals.
ORDINARY_WAITING = {
    'Support/demo-console.php': (1, 'the TEST purchase outcome for every unfinished registration without a staff stop'),
    'customer-pending-change-rows-test.php': (2, 'the pending-change section that opens later'),
    'default-followers-preview-test.php': (2, 'the follower preview list of observations still to come'),
    'missing-next-step-test.php': (1, 'a customer view key proved absent'),
    'staff-domain-page-test.php': (5, 'the row progress flag'),
    'staff-domains-test.php': (1, 'a SellRule row decision word'),
    'test-proof-sealed-renewal-test.php': (1, 'the TEST purchase receipt outcome word'),
    'tld-pricing-publish-test.php': (1, 'the pricing dialog list of accounts still to publish'),
}
WAIT_FIX = ('prove the action with checkedWait or refusedWait, or check the wait with a StoredWait checkpoint '
            '(tests/Support/stored-waits.php); do not add an exception.')


def wait_refusals(root, frozen, checkpoints, ordinary=None):
    allowed = {file: dict(kinds) for file, kinds in frozen.items()}
    for file, (count, _) in (ordinary or {}).items():
        allowed.setdefault(file, {})['wait literal'] = allowed.get(file, {}).get('wait literal', 0) + count
    problems = write_refusals(root, allowed, wait_sites, WAIT_FIX, skip={WAIT_OWNER})
    for file, count in sorted(checkpoints.items()):
        found = wait_checkpoints((root / file).read_text())[0] if (root / file).exists() else 0
        if found != count:
            problems.append(f'{file}: {found} wait checkpoints, {count} frozen; '
                            + ('restore the omitted checkpoint.' if found < count else 'raise the frozen count.'))
    owner = code_only((root / WAIT_OWNER).read_text()) if (root / WAIT_OWNER).exists() else ''
    users = ''.join(without_strings(code_only(path.read_text())) for path in sorted(root.rglob('*.php'))
                    if path.relative_to(root).as_posix() != WAIT_OWNER)
    for name in re.findall(r'public static function (\w+)\s*\(', owner) + re.findall(r'^function (\w+)\s*\(', owner, re.M):
        if name != 'seed' and not re.search(r'(?:StoredWait::|(?<![\w>:$]))' + name + r'\s*\(', users):
            problems.append(f'{WAIT_OWNER}: {name} is never used; remove it or use it.')
    return problems


# Posting sites and distinct literal keys may only disappear as money moves to
# one owner. Native auto-pay and the constructor followed by save count too.
FROZEN_MONEY_WRITES = {
    'Money/Allocations/AccountCredit.php': {'Credit save': 1, 'InvoiceTransaction addPayment': 1, 'InvoiceTransaction save': 1},
}
# The funding column is gone; any funding key written again is refused.
FROZEN_FUNDING_KEYS = set()
MONEY_FIX = 'call the one money posting function once it lands; do not add an exception.'


def money_refusals(root, frozen_writes, frozen_keys):
    problems = write_refusals(root, frozen_writes, money_write_sites, MONEY_FIX)
    actual_keys = set()
    for path in sorted(root.rglob('*.php')):
        source = code_only(path.read_text())
        sites = json_key_sites(source, without_strings(source), 'funding', guard=True)
        actual_keys.update(sites)
        for key in sorted(sites.keys() - frozen_keys):
            lines = ','.join(map(str, sites[key]))
            problems.append(f'{path.relative_to(root)}:{lines}: new funding key {key}; {MONEY_FIX}')
    for key in sorted(frozen_keys - actual_keys):
        problems.append(f'tests/test_metrics.py: funding key {key} no longer found; remove the frozen key.')
    return problems


class MetricsTest(unittest.TestCase):
    def test_baseline_stays_frozen(self):
        files = sorted((ROOT / 'Domains/Installation/Baseline').glob('*.php'))
        actual = hashlib.sha256(b''.join(file.name.encode() + file.read_bytes() for file in files)).hexdigest()
        self.assertEqual(BASELINE_SHA256, actual, 'The launch tables changed. Restore Domains/Installation/Baseline and '
                         'ship a migration (docs/release-runbook.md). Update the hash only while no store has installed Domains.')

    def test_money_boundary(self):
        self.assertEqual([], money_refusals(ROOT / 'Domains', FROZEN_MONEY_WRITES, FROZEN_FUNDING_KEYS))

    def test_money_ratchet(self):
        with tempfile.TemporaryDirectory() as scratch:
            root = Path(scratch)
            path = root / 'Writer.php'
            writer = "<?php $credit->save(); $op->update(['funding' => ['refund' => []]]);"
            frozen = {'Writer.php': {'Credit save': 1}}
            keys = {'refund'}
            path.write_text(writer)
            self.assertEqual([], money_refusals(root, frozen, keys))
            extra = root / 'Extra.php'
            for source, kind in [
                ("$credit->save();", 'Credit save'),
                ("Credit::where('id', 1)->increment('amount', 1);", 'Credit increment'),
                ("$row = new Credit(); $row->save();", 'Credit save'),
                ("$l['credit']->update(['amount' => 1]);", 'Credit update'),
                ("InvoiceTransaction::create($data);", 'InvoiceTransaction create'),
                ("$row = new InvoiceTransaction($data); $row->save();", 'InvoiceTransaction save'),
                ("$row = new InvoiceTransaction; $row->amount = 10; $row->save();", 'InvoiceTransaction save'),
                ("$invoice->transactions()->create($data);", 'InvoiceTransaction create'),
                ("ExtensionHelper::addPayment(1, null, amount: 10);", 'InvoiceTransaction addPayment'),
                ("DB::table('invoice_transactions')->insert($data);", 'InvoiceTransaction insert'),
                ("$op->funding['new_key'] = true;", 'funding key new_key'),
                ("$op->update(['funding' => [...$op->funding, 'new_key' => 1]]);", 'funding key new_key'),
                ("$f = $op->funding; $f['new_key'] = true;", 'funding key new_key'),
                ("$f = $op->funding; $f = array_merge($f, ['new_key' => true]);", 'funding key new_key'),
                ("$op->update(['funding' => array_replace($op->funding ?? [], ['new_key' => true])]);", 'funding key new_key'),
                ("$op->update(['funding' => array_replace($op->funding, ['new_key' => true])]);", 'funding key new_key'),
            ]:
                with self.subTest(source=source):
                    extra.write_text('<?php ' + source)
                    problems = money_refusals(root, frozen, keys)
                    self.assertEqual(1, len(problems), problems)
                    self.assertIn('Extra.php:1:', problems[0])
                    self.assertIn(kind, problems[0])
                    self.assertIn(MONEY_FIX, problems[0])
            extra.unlink()
            path.write_text(writer + ' $credit->save();')
            self.assertEqual(1, len(money_refusals(root, frozen, keys)))
            path.write_text("<?php $credit->amount; // $credit->save();\n"
                            "Credit::where('id', 1)->first(); InvoiceTransaction::where('id', 1)->get();\n"
                            "$message = '$op->funding[\"new_key\"]';")
            problems = money_refusals(root, frozen, keys)
            self.assertEqual(2, len(problems), problems)
            self.assertTrue(any('Writer.php' in p and 'Credit save' in p for p in problems), problems)
            self.assertTrue(any('funding key refund' in p for p in problems), problems)
            self.assertTrue(money_refusals(root, {'Writer.php': {'Credit save': 0}}, set()))
            self.assertTrue(money_refusals(root, {'Writer.php': {}}, set()))
            self.assertEqual([], money_refusals(root, {}, set()))

    def test_operation_write_boundary(self):
        self.assertEqual([], operation_write_refusals(ROOT / 'Domains', FROZEN_OPERATION_WRITES))

    def test_one_operation_writer(self):
        # Operations saves every operation row and checks its invariants; a save hook on the model would be a second writer.
        sources = {path.relative_to(ROOT).as_posix(): path.read_text() for path in sorted((ROOT / 'Domains').rglob('*.php'))}
        self.assertEqual(['Domains/Operations/Authority/Operations.php'],
                         [path for path, source in sources.items() if operation_writer(path, source, sources)])
        # A model whose own hooks serve other rows still counts when it writes an operation row directly.
        hooked = ("<?php class Hooked { protected static function booted() { static::saving(fn () => null); }"
                  " function finish(Operation $op) { $op->update(['provider_order_id' => 'x']); } }")
        self.assertTrue(operation_writer('Domains/Models/Hooked.php', hooked, sources))
        # A query write that opens a function body is still a statement of its own.
        opening = "<?php class Opening { function stop() { DB::table('domains_operations')->where('id', 1)->update(['provider_order_id' => 'x']); } }"
        self.assertTrue(operation_writer('Domains/Support/Opening.php', opening, sources))
        # Braces inside the query's own arguments do not end the statement.
        matched = ("<?php $mode = 1;\nOperation::where('id', match ($mode) {\n    1 => 10, default => 20\n})"
                   "->update(['provider_order_id' => 'fixture']);")
        self.assertTrue(operation_writer('Domains/Support/Matched.php', matched, sources))

    def test_writer_changes_by_position(self):
        # The changes array is found by position: a following $to argument or a trailing comma does not hide it.
        for call in ("Operations::apply($op, $event, ['payload' => ['epp' => $code]])",
                     "Operations::apply($op, $event, ['payload' => ['epp' => $code]],)",
                     "Operations::apply($op, $event, ['payload' => ['epp' => $code]], $ready ? 'queued' : $op->state)",
                     "operationWrite($op, ['payload' => ['epp' => $code]])"):
            self.assertEqual([1], wait_sites('<?php ' + call + ';').get('input write'), call)
        self.assertIsNone(wait_sites("<?php Operations::apply($op, $event, [], 'queued', ['epp' => 1]);").get('input write'))

    def test_operation_write_ratchet(self):
        with tempfile.TemporaryDirectory() as scratch:
            root = Path(scratch)
            path = root / 'Writer.php'
            frozen = {'Writer.php': {'ORM update state': 1}}
            writer = "<?php $op->update(['state' => 'queued']);"
            path.write_text(writer)
            self.assertEqual([], operation_write_refusals(root, frozen))
            # Add a new file and also try expanding an existing frozen writer.
            extra = root / 'Extra.php'
            for source, kind in [
                (writer, 'ORM update state'),
                ("<?php DB::table('domains_operations')->where('id', 1)->update(['state' => 'held']);",
                 'raw update state'),
                ("<?php $op->fill(['safe_code' => 'held']);", 'ORM fill safe_code'),
                ("<?php $op->transition_revision = 2; $op->save();", 'assignment transition_revision'),
                ("<?php Operation::create($data);", 'issue'),
                ("<?php Operation::query()\n    ->create($data);", 'issue'),
                ("<?php Operation :: query ( ) -> create($data);", 'issue'),
                ("<?php $op->update($changes);", 'ORM forwarded update'),
                # A lease decision counts in a file with no write site.
                ("<?php return $op->state === 'running' && $op->lease_expires_at > $now;", 'local lease check'),
                ("<?php return $facts->claimUntil <= $now;", 'local lease check'),
                ("<?php return $op->lease_expires_at->toDateTimeImmutable() > $this->clock->now();", 'local lease check'),
                ("<?php return $op->lease_expires_at?->getTimestamp() <= $now;", 'local lease check'),
                ("<?php ContactRecovery::financialDisposition($op, ['state' => 'rejected']);", 'financial disposition'),
            ]:
                with self.subTest(kind=kind):
                    extra.write_text(source)
                    problems = operation_write_refusals(root, frozen)
                    self.assertTrue(any('Extra.php' in problem and kind in problem for problem in problems), problems)
            # Read-only candidate selection and a helper call without state are not decisions or writes.
            extra.write_text("<?php Operation::where('lease_expires_at', '<=', $now)->get();\n"
                             "ContactRecovery::financialDisposition($op, $funding);\n"
                             "$help = 'TransferRejections::saveFee(';")
            self.assertEqual([], operation_write_refusals(root, frozen))
            extra.unlink()
            path.write_text(writer + "\n" + writer.removeprefix('<?php '))
            self.assertTrue(operation_write_refusals(root, frozen))
            # Moving the last direct write also invalidates the old entry.
            path.write_text("<?php $op->state === 'queued'; // $op->update(['state' => 'held']);")
            self.assertTrue(operation_write_refusals(root, frozen))
            self.assertTrue(operation_write_refusals(root, {'Writer.php': {'ORM update state': 0}}))
            self.assertTrue(operation_write_refusals(root, {'Writer.php': {}}))
            self.assertEqual([], operation_write_refusals(root, {}))

    def test_wait_boundary(self):
        self.assertEqual([], wait_refusals(ROOT / 'tests', FROZEN_WAIT_SITES, FROZEN_WAIT_CHECKPOINTS, ORDINARY_WAITING))

    def test_wait_ratchet(self):
        with tempfile.TemporaryDirectory() as scratch:
            root = Path(scratch)
            (root / 'Support').mkdir()
            owner = ("<?php final class StoredWait { public static function unpaid($op) {} public static function seed($w) {} }\n"
                     "function checkedWait($e, $a, $s, $l) {}\n")
            (root / WAIT_OWNER).write_text(owner)
            fixture = root / 'Support/fixture.php'
            fixture.write_text("<?php $a->submitCode($r, 1); StoredWait::unpaid($op)->check('Checkout waits');")
            test = root / 'checked-test.php'
            test.write_text("<?php checkedWait(StoredWait::unpaid($op), fn () => $engine->execute($op->id), fn () => [], 'Waits');")
            frozen = {'Support/fixture.php': {'unchecked submitCode': 1}}
            checkpoints = {'Support/fixture.php': 1}
            self.assertEqual([], wait_refusals(root, frozen, checkpoints))
            extra = root / 'extra-test.php'
            for source, kind in [
                # An omitted wrapper: the action runs and nothing names the state.
                ("$engine->execute($op->id); StoredWait::unpaid($op)->check('Late');", 'unchecked execute'),
                ("ExtensionHelper::addPayment($id, null, 10); StoredWait::unpaid($op)->check('Paid');", 'unchecked addPayment'),
                ("commerceCheckout($user, $cart); StoredWait::unpaid($op)->check('Checkout');", 'unchecked commerceCheckout'),
                ("readyCheckout($cart, $admission); StoredWait::unpaid($op)->check('Checkout');", 'unchecked readyCheckout'),
                ("$management->run($op->id, $driver); StoredWait::unpaid($op)->check('Run');", 'unchecked run'),
                ("$billing->invoice($holding->id, $user); StoredWait::unpaid($op)->check('Bill');", 'unchecked invoice'),
                # An unused checkpoint is built and never checked.
                ("StoredWait::unpaid($op);", 'loose checkpoint'),
                ("$wait = StoredWait::unpaid($op);", 'loose checkpoint'),
                # Direct tuples and raw ledger or input rewrites.
                ("same(['waiting', null], [$op->state, $op->safe_code], 'Waits');", 'wait literal'),
                ("$op->update(['state' => 'waiting']);", 'wait literal'),
                ("same('Awaiting payment', RequestStatus::SET['awaiting_payment'][0], 'Word');", 'wait literal'),
                ("DB::table(OperationSchema::ATTEMPTS)->where('id', 1)->delete();", 'ledger write'),
                ("DB::table('domains_operation_steps')->insert($row);", 'ledger write'),
                ("DB::statement('delete from domains_operation_attempts');", 'ledger write'),
                ("DB::table(OperationSchema::ATTEMPTS)->count();", 'ledger read'),
                # A closure's own statements do not end the scan, so a later write is still seen; a read-only one is a read.
                ("DB::table(OperationSchema::ATTEMPTS)->where(function ($q) { $q->where('id', 1); })->delete();", 'ledger write'),
                ("DB::table(OperationSchema::ATTEMPTS)->where(function ($q) { $q->where('id', 1); })->count();", 'ledger read'),
                ("DB::table(OperationSchema::EVIDENCE)->where('operation_id', 1)->delete();", 'ledger write'),
                ("$payload = $op->payload; unset($payload['epp']);", 'input write'),
                ("unset($policy['code_saved_at'], $policy['note']);", 'input write'),
                ("$op->update(['payload' => array_replace($op->payload, ['epp' => 'raw'])]);", 'input write'),
                ("Operation::create(\\operationRow(['action' => 'transfer', 'payload' => ['epp' => 'raw']]));", 'input write'),
                ("$policy['paid_at'] = $now;", 'input write'),
                ("$policy['paid_at'] ??= $now;", 'input write'),
                ("$op->forceFill(['policy' => [...$op->policy, 'code_saved_at' => $now]])->save();", 'input write'),
                ("operationWrite($op->fresh(), ['payload' => [...$op->payload, 'epp' => null]]);", 'input write'),
                ("Operations::apply($op, OperationEvent::Note, ['policy' => [...$op->policy, 'paid_at' => $now]]);", 'input write'),
            ]:
                with self.subTest(source=source):
                    extra.write_text('<?php ' + source)
                    problems = wait_refusals(root, frozen, checkpoints)
                    self.assertEqual(1, len(problems), problems)
                    self.assertIn('extra-test.php:1:', problems[0])
                    self.assertIn(kind, problems[0])
                    self.assertIn(WAIT_FIX, problems[0])
            # A worker run inside one balanced checkedAttempt call is proved by its observations. The same run unwrapped,
            # after the call, or in an unclosed call is refused, and the call is no wait checkpoint.
            wait = "<?php StoredWait::unpaid($op)->check('Checkout'); "
            extra.write_text(wait + "checkedAttempt([1], fn () => $engine->execute($id), fn () => [1], 'Sent');")
            self.assertEqual([], wait_refusals(root, frozen, checkpoints))
            for source in ["$engine->execute($id);",
                           "checkedAttempt([1], fn () => null, fn () => [1], 'Sent'); $engine->execute($id);",
                           "checkedAttempt([1], fn () => $engine->execute($id), fn () => [1], 'Sent';"]:
                with self.subTest(source=source):
                    extra.write_text(wait + source)
                    self.assertIn('extra-test.php:1: unchecked execute', ' '.join(wait_refusals(root, frozen, checkpoints)))
            # A file that uses checkedAttempt with no StoredWait still counts an action left outside the call.
            extra.write_text("<?php checkedAttempt([1], fn () => $engine->execute($id), fn () => [1], 'Sent');")
            self.assertEqual([], wait_refusals(root, frozen, checkpoints))
            extra.write_text("<?php checkedAttempt([1], fn () => null, fn () => [1], 'Sent'); $engine->execute($id);")
            self.assertIn('extra-test.php:1: unchecked execute', ' '.join(wait_refusals(root, frozen, checkpoints)))
            extra.write_text("<?php checkedAttempt([1], fn () => StoredWait::unpaid($op), fn () => [1], 'Sent');")
            self.assertIn('loose checkpoint', ' '.join(wait_refusals(root, frozen, checkpoints)))
            # Reading a saved input is not a write, and outside a wait file an action is not counted.
            extra.write_text("<?php $label = $op->payload['epp'] ?? null; $engine->execute($op->id);")
            self.assertEqual([], wait_refusals(root, frozen, checkpoints))
            # A stored tuple split over two lines is still a wait literal, on the line of the state.
            extra.write_text("<?php same(['waiting',\n    null], [$op->state, $op->safe_code], 'Waits');")
            problems = wait_refusals(root, frozen, checkpoints)
            self.assertEqual(1, len(problems), problems)
            self.assertIn('extra-test.php:1: wait literal', problems[0])
            # 'waiting' as another vocabulary's word passes only when listed by file and count.
            extra.write_text("<?php same(true, $row['waiting']);")
            self.assertIn('extra-test.php:1: wait literal', ' '.join(wait_refusals(root, frozen, checkpoints)))
            ordinary = {'extra-test.php': (1, 'a row flag')}
            self.assertEqual([], wait_refusals(root, frozen, checkpoints, ordinary))
            extra.write_text("<?php same(true, $row['ready']);")
            self.assertIn('shrink the frozen list', ' '.join(wait_refusals(root, frozen, checkpoints, ordinary)))
            extra.unlink()
            # An omitted fixture checkpoint, a dropped exception and an unused owner helper are refused.
            fixture.write_text("<?php $a->submitCode($r, 1);")
            problems = wait_refusals(root, {}, checkpoints)
            self.assertEqual(['Support/fixture.php: 0 wait checkpoints, 1 frozen; restore the omitted checkpoint.'], problems)
            fixture.write_text("<?php StoredWait::unpaid($op)->check('Checkout waits');")
            self.assertIn('shrink the frozen list', ' '.join(wait_refusals(root, frozen, checkpoints)))
            (root / WAIT_OWNER).write_text(owner + "function refusedWait($e, $a, $s, $l) {}\n")
            problems = wait_refusals(root, {}, checkpoints)
            self.assertEqual([f'{WAIT_OWNER}: refusedWait is never used; remove it or use it.'], problems)
            self.assertTrue(wait_refusals(root, {'Support/fixture.php': {}}, checkpoints))

    def test_reads_every_table_of_the_package(self):
        # A pull request compares these counts; a column whose name is not written out stops the comparison.
        command = [sys.executable, str(ROOT / 'scripts/metrics.py'), '--root', str(ROOT), '--json']
        self.assertGreater(json.loads(subprocess.check_output(command, text=True))['Schema/columns'], 0)

    def test_schema_and_comparison(self):
        with tempfile.TemporaryDirectory() as scratch:
            root = Path(scratch)
            installation = root / 'Domains/Installation'
            installation.mkdir(parents=True)
            (installation / 'Registry.php').write_text(
                '<?php namespace Fixture\\Installation;\n'
                r'use Fixture\{WidgetSchema};' '\n'
                'final class Registry { const SCHEMAS = [WidgetSchema::class]; }\n')
            schema = installation / 'WidgetSchema.php'
            definition = r"""<?php namespace Fixture;
final class WidgetSchema {
    const TABLE = 'domains_widgets';
    function definitions() {
        return [self::TABLE => static function (Blueprint $t): void {
            if ($sqlite) {
                $t->id();
                $t->string('name')->unique();
            } else {
                $t->unsignedBigInteger('id')->primary();
                $t->string('name');
                $t->unique(["name"], 'widgets_name_unique');
                $t->unique('name', 'widgets_name_secondary_unique');
            }
        }];
    }
}
"""
            schema.write_text(definition)
            command = [sys.executable, str(ROOT / 'scripts/metrics.py'), '--root', scratch]
            baseline = subprocess.check_output([*command, '--json'], text=True)
            self.assertEqual(3, json.loads(baseline)['Schema/indexes'])
            self.assertEqual(2, json.loads(baseline)['Schema/columns'])
            base = root / 'base.json'
            base.write_text(baseline)
            # A feature that returns its frozen class's definitions counts the same tables, columns and indexes.
            (installation / 'Baseline').mkdir()
            frozen = installation / 'Baseline/WidgetSchema.php'
            frozen.write_text(definition.replace('namespace Fixture;', r'namespace Fixture\Installation\Baseline;'))
            schema.write_text(r'''<?php namespace Fixture;
use Fixture\Installation\{Baseline, TableSchema};
final class WidgetSchema { function definitions() { return Baseline\WidgetSchema::definitions(); } }
''')
            shared = json.loads(subprocess.check_output([*command, '--json'], text=True))
            counts = lambda metrics: {key: value for key, value in metrics.items() if key.startswith('Schema/')}
            self.assertEqual(counts(json.loads(baseline)), counts(shared))
            frozen.unlink()
            schema.write_text(definition.replace(
                "                $t->unique('name', 'widgets_name_secondary_unique');\n", ""
            ).replace("            }\n        }];", "            }\n            $t->boolean('hidden');\n        }];"))
            delta = subprocess.check_output([*command, '--compare', str(base)], text=True)
            self.assertNotIn('Design targets', delta)
            for metric, change in [('Schema/columns', '+1'), ('Schema/indexes', '-1')]:
                self.assertRegex(delta, rf'(?m)^{metric}: .+ \({re.escape(change)}\)$')
            self.assertNotIn('Schema/tables', delta)

    def test_reset_tripwires(self):
        with tempfile.TemporaryDirectory() as scratch:
            root = Path(scratch)
            installation = root / 'Domains/Installation'
            installation.mkdir(parents=True)
            (installation / 'Registry.php').write_text('<?php class Registry { const SCHEMAS = []; }')
            writer = root / 'Domains/Writer.php'
            writer.write_text(r"""<?php
                $op->update(['policy' => ['outer' => ['inner' => true]], 'state' => 'uncertain',
                    'safe_code' => 'stale_claim']);
                $message = "$op->state = 'held'";
                $credit->amount = 10;
                $domain->fill(['status' => 'active', 'provider_expires_at' => $expiry]);
                $funding = $op->funding;
                $funding['refund']['to'] = 'account_credit';
                array_key_exists('released', $op->funding ?? []);
                $op->cost = ['actual' => ['currency' => 'USD']];
                $op->attempt['claim']['token'];
                Setting::updateOrCreate(['key' => 'domains_cursor'], ['value' => '1']);
                DB::table('ae_stripe_receipts')->exists();
                // $op->funding['comment'];
            """)
            alternate = root / 'Domains/Alternate.php'
            alternate.write_text(r"""<?php
                $op->state = 'held'; $op->save();
                $op->update(['safe_code' => $ok ? 'confirmed' : 'stale_claim']);
                $credit->update(['amount' => 11]);
                $domain->provider_expires_at = $expiry; $domain->save();
                $setting = $server->settings()->firstOrNew(['key' => 'domains_cursor']);
                $setting->value = '2'; $setting->save();
                $before = $op->getOriginal('policy'); $before['frozen'];
                $op->policy['outer'];
            """)
            (root / 'Domains/Reader.php').write_text(r"""<?php
                $op->state === 'uncertain';
                $clone = clone $op; $clone->state = 'queued';
                Operation::create(['state' => 'queued']);
                $credit->amount === 10;
                $domain->provider_expires_at;
                $credit->update(['meta' => ['amount' => 1]]);
                $op->update(['safe_code' => 'other', 'policy' => ['outer' => 'stale_claim', 'state' => 'note']]);
                $op->policy['outer'];
                Setting::where('key', 'domains_cursor')->first();
                // DB::table('ae_stripe_receipts')->exists();
            """)
            command = [sys.executable, str(ROOT / 'scripts/metrics.py'), '--root', scratch]
            result = subprocess.check_output([*command, '--json'], text=True)
            counts = {
                'Authority/state writer files': 2,
                'Authority/stale claim reason writer files': 2,
                'Money/credit writer files': 2,
                'Holding/expiry writer files': 2,
                'Ownership/settings writer files': 2,
                'Ownership/external table reader files': 1,
                'JSON keys/funding': 3,
                'JSON keys/policy': 4,
                'JSON keys/cost': 2,
                'JSON keys/attempt': 2,
            }
            metrics = json.loads(result)
            plain = subprocess.check_output(command, text=True)
            base = root / 'base.json'
            base.write_text(result)
            writer.unlink()
            alternate.unlink()
            delta = subprocess.check_output([*command, '--compare', str(base)], text=True)
            for metric, count in counts.items():
                with self.subTest(metric=metric):
                    self.assertEqual(count, metrics[metric])
                    self.assertIn(f'{metric}: {count}', plain)
                    after = 2 if metric == 'JSON keys/policy' else 0
                    self.assertIn(f'{metric}: {count} -> {after} ({after-count:+d})', delta)
            self.assertIn('Authority/state writer files: 2 -> 0 (-2)', delta)
            self.assertNotIn('Design targets', plain)

    def test_external_roots(self):
        with tempfile.TemporaryDirectory() as scratch:
            root = Path(scratch)
            installation = root / 'Domains/Installation'
            installation.mkdir(parents=True)
            (installation / 'Registry.php').write_text('<?php class Registry { const SCHEMAS = []; }')
            landing = root / 'landing'
            extension = landing / 'apps/paymenter/extensions/HostPanel'
            extension.mkdir(parents=True)
            (extension / 'Reader.php').write_text("<?php DB::table('domains_operations')->exists();")
            (extension / 'Unrelated.php').write_text("<?php // DB::table('domains_operations');")
            tests = landing / 'apps/paymenter/tests'
            tests.mkdir(parents=True)
            (tests / 'Seed.php').write_text(r"<?php use Paymenter\Extensions\Servers\Domains\Models\Operation;")
            blade = landing / 'apps/paymenter/theme/views/vendor/domains'
            blade.mkdir(parents=True)
            (blade / 'list.blade.php').write_text(r"<?php use Paymenter\Extensions\Servers\Domains\Models\Domain;")
            ae = root / 'stripe/extension/AeStripe'
            ae.mkdir(parents=True)
            (ae / 'DomainsRenewal.php').write_text(r"""<?php
                use Paymenter\Extensions\Servers\Domains\Contract;
                const AUTH = 'Paymenter\\Extensions\\Servers\\Domains\\Contract';
                class_exists(self::AUTH); app(self::AUTH);
                new ReflectionClass('Other');
                new ReflectionClass(Contract::class);
            """)
            command = [sys.executable, str(ROOT / 'scripts/metrics.py'), '--root', scratch]
            absent = json.loads(subprocess.check_output([*command, '--json'], text=True))
            for metric in ('Landing/production table reference files', 'Landing/files naming Domains internals',
                           'AE Stripe/dynamic Domains references'):
                with self.subTest(metric=metric):
                    self.assertIsNone(absent[metric])
            base = root / 'base.json'
            base.write_text(json.dumps(absent))
            command += ['--landing-root', str(landing), '--stripe-root', str(root / 'stripe')]
            result = subprocess.check_output([*command, '--json'], text=True)
            metrics = json.loads(result)
            plain = subprocess.check_output(command, text=True)
            delta = subprocess.check_output([*command, '--compare', str(base)], text=True)
            counts = {
                'Landing/production table reference files': 1,
                'Landing/files naming Domains internals': 3,
                'AE Stripe/dynamic Domains references': 4,
            }
            for metric, count in counts.items():
                with self.subTest(metric=metric):
                    self.assertEqual(count, metrics[metric])
                    self.assertIn(f'{metric}: {count}', plain)
                    self.assertIn(f'{metric}: unavailable -> {count}', delta)
            base.write_text(result)
            delta = subprocess.check_output([*command, '--compare', str(base)], text=True)
            self.assertIn('Landing/files naming Domains internals: 3 -> 3 (+0)', delta)

    def test_duplicate_basename_skips_names_shared_by_both_providers(self):
        with tempfile.TemporaryDirectory() as scratch:
            root = Path(scratch)
            installation = root / 'Domains/Installation'
            installation.mkdir(parents=True)
            (installation / 'Registry.php').write_text('<?php class Registry { const SCHEMAS = []; }')
            for folder, names in [('Registrars/Enom', ['Shared', 'Collision']),
                                  ('Registrars/NameSilo', ['Shared']), ('Contracts', ['Shared', 'Collision'])]:
                directory = root / 'Domains' / folder
                directory.mkdir(parents=True)
                for name in names:
                    (directory / f'{name}.php').write_text(f'<?php class {name} {{}}')
            metrics = json.loads(subprocess.check_output(
                [sys.executable, str(ROOT / 'scripts/metrics.py'), '--root', scratch, '--json'], text=True))
            self.assertEqual(1, metrics['Types/duplicated basenames'])
            self.assertIn('Duplicated type basenames/Collision', metrics)
            self.assertNotIn('Duplicated type basenames/Shared', metrics)


if __name__ == '__main__':
    unittest.main()
