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
    def test_targets_and_comparison(self):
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
            self.assertIn('(target <= 65,007)', delta)
            self.assertEqual(5, delta.count('(target no growth)'))
            for metric, change in [('Schema/columns', '+1'), ('Schema/indexes', '-1')]:
                self.assertRegex(delta, rf'(?m)^{metric}: .+ \({re.escape(change)}\)$')
            self.assertNotIn('Schema/tables', delta)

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
