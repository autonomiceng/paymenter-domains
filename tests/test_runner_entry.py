# MIT, Copyright (c) 2026 Autonomic Engineering.
"""A test started outside the runner, or without a prerequisite, stops before any work and says what to run or restore."""
import contextlib
import importlib.util
import io
import os
from pathlib import Path
import subprocess
import sys
import tempfile
import unittest
from unittest import mock

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT/'scripts'))
spec = importlib.util.spec_from_file_location('entry_runner', ROOT/'scripts/test.py')
runner = importlib.util.module_from_spec(spec)
spec.loader.exec_module(runner)


class EntryTests(unittest.TestCase):
    def test_a_test_file_run_directly_stops_and_names_the_runner_command(self):
        # Run directly, a provider test passed without the runner's sandbox.
        test = 'tests/transfer-rdap-test.php'
        bare = subprocess.run([os.environ['PAYMENTER_TEST_PHP'], '-n', test], cwd=ROOT, capture_output=True, text=True, timeout=30)
        self.assertEqual((bare.returncode, bare.stdout), (2, ''))
        self.assertIn('Run: python3 scripts/test.py --only '+test, bare.stderr)
        wrapped = subprocess.run([str(ROOT/'scripts/php-test'), test], cwd=ROOT, capture_output=True, text=True, timeout=30)
        self.assertEqual(wrapped.returncode, 0, wrapped.stderr)

    def test_a_native_run_without_the_pinned_release_is_refused_before_the_image_starts(self):
        # The host started the image, and only the runner inside it refused the missing PAYMENTER_TEST_APP.
        class Started(Exception):
            pass
        with tempfile.TemporaryDirectory() as temp, mock.patch.dict(os.environ, {'PAYMENTER_TEST_APP': ''}), \
             mock.patch.object(tempfile, 'tempdir', temp), mock.patch.object(runner.php_suite, 'RUNTIME', Path(temp)/'absent'), \
             mock.patch.object(runner.php_suite, 'domains', side_effect=Started('launched')), \
             mock.patch.object(runner.sys, 'argv', ['test.py', '--suite', 'native']), contextlib.redirect_stderr(io.StringIO()):
            with self.assertRaises((ValueError, Started)) as raised:
                runner.main(launch=True)
        self.assertIn('PAYMENTER_TEST_APP, the pinned Paymenter release: prepare it with the download and Composer install '
                      'steps in .github/workflows/native.yml', str(raised.exception))


if __name__ == '__main__':
    unittest.main()
