# MIT, Copyright (c) 2026 Autonomic Engineering.
import json
from pathlib import Path
import re
import subprocess
import sys
import tempfile
import unittest

ROOT = Path(__file__).resolve().parents[1]


class MetricsTest(unittest.TestCase):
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
                'Authority/stale claim reason writer files': 1,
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
            extension = landing / 'apps/paymenter/extensions/BecoAdmin'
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
