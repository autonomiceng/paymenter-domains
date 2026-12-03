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
    def test_compare_reports_growth_shrinkage_and_removed_writer(self):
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
            writer = root / 'Domains/Writer.php'
            writer.write_text(r"""<?php namespace Fixture;
class Writer { function put() { DB::table(WidgetSchema::TABLE)->insert([]); } }
""")
            command = [sys.executable, str(ROOT / 'scripts/metrics.py'), '--root', scratch]
            baseline = subprocess.check_output([*command, '--json'], text=True)
            self.assertEqual(3, json.loads(baseline)['Schema/indexes'])
            self.assertEqual(2, json.loads(baseline)['Schema/columns'])
            base = root / 'base.json'
            base.write_text(baseline)
            schema.write_text(definition.replace(
                "                $t->unique('name', 'widgets_name_secondary_unique');\n", ""
            ).replace("            }\n        }];", "            }\n            $t->boolean('hidden');\n        }];"))
            writer.unlink()
            delta = subprocess.check_output([*command, '--compare', str(base)], text=True)
            for metric, change in [('Schema/columns', '+1'), ('Schema/indexes', '-1'),
                                   ('Production PHP/files', '-1')]:
                self.assertRegex(delta, rf'(?m)^{metric}: .+ \({re.escape(change)}\)$')
            self.assertIn(r'Writer classes (heuristic)/domains_widgets/classes: - Fixture\Writer', delta)
            self.assertNotIn('Schema/tables', delta)


if __name__ == '__main__':
    unittest.main()
