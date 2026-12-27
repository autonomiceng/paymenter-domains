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
from metrics import (code_only, json_key_sites, money_write_sites, operation_write_sites, operation_writer,
                     without_strings)

# The tables every store starts from. Current schemas follow this code, so no other check sees it change.
BASELINE_SHA256 = '5963db0cbddd19ae76f5bc9fd3aebaa7e199b2b8025e0f05ee9b0944e9d1f0f5'

# Operation state, reason and revision writes, issue and lease decisions. Operations::apply
# owns them all; a new site anywhere else must call the owner instead. Counts may only decrease.
FROZEN_OPERATION_WRITES = {
    'Operations/Authority/Operations.php': {
        'ORM fill safe_code': 1, 'ORM fill state': 1, 'issue': 1,
        'raw forwarded update': 1, 'ORM forwarded forceFill': 1, 'lease rule': 1,
    },
}


def write_refusals(root, frozen, scanner, fix):
    actual = {path.relative_to(root).as_posix(): sites for path in sorted(root.rglob('*.php'))
              if (sites := scanner(path.read_text()))}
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
