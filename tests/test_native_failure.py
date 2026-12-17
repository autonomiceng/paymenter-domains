# MIT, Copyright (c) 2026 Autonomic Engineering.
"""An exception rendered by Laravel must still fail the native fixture."""
import subprocess
import tempfile
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]


class NativeFailureTest(unittest.TestCase):
    def test_rendered_native_exception_has_failure_exit(self):
        result = subprocess.run([str(ROOT/'scripts/php-test'), 'tests/native-fixture-test.php', '--fail-after-boot'],
                                cwd=ROOT, capture_output=True, timeout=60)
        self.assertNotEqual(result.returncode, 0)
        self.assertIn(b'synthetic native failure', result.stdout + result.stderr)

    def test_a_throwing_support_file_fails_after_an_earlier_one_completed(self):
        # A completed support file leaves $nativeSuccessful true, so a failed assertion before the test reset it
        # was rendered by Laravel with exit 0 and the test passed.
        with tempfile.TemporaryDirectory() as temp:
            support = Path(temp).resolve()/'throwing-support.php'
            support.write_text("<?php\nrequire '"+str(ROOT/'tests/native-app.php')+"';\n$nativeSuccessful = true;\n"
                               "expect(false, 'synthetic support failure');\n")
            test = support.with_name('throwing-support-test.php')
            test.write_text("<?php\nrequire __DIR__.'/throwing-support.php';\n$nativeSuccessful = false;\n")
            result = subprocess.run([str(ROOT/'scripts/php-test'), str(test)], cwd=ROOT, capture_output=True, text=True,
                                    timeout=60)
        self.assertEqual(result.returncode, 1, result.stdout + result.stderr)
        self.assertIn(f'{support}:4: uncaught RuntimeException: synthetic support failure', result.stderr)


if __name__ == '__main__':
    unittest.main()
