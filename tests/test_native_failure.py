# MIT, Copyright (c) 2026 Autonomic Engineering.
"""An exception rendered by Laravel must still fail the native fixture."""
import subprocess
import unittest
from pathlib import Path


class NativeFailureTest(unittest.TestCase):
    def test_rendered_native_exception_has_failure_exit(self):
        root = Path(__file__).resolve().parents[1]
        result = subprocess.run([str(root/'scripts/php-test'), 'tests/native-fixture-test.php', '--fail-after-boot'],
                                cwd=root, capture_output=True, timeout=60)
        self.assertNotEqual(result.returncode, 0)
        self.assertIn(b'synthetic native failure', result.stdout + result.stderr)


if __name__ == '__main__':
    unittest.main()
