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
import types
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
        # Started from tests/, the command must still say where to run it.
        for path, where in ((test, ROOT), ('transfer-rdap-test.php', ROOT/'tests')):
            bare = subprocess.run([os.environ['PAYMENTER_TEST_PHP'], '-n', path], cwd=where, capture_output=True, text=True, timeout=30)
            self.assertEqual((bare.returncode, bare.stdout), (2, ''))
            self.assertIn(f'From {ROOT}, run python3 scripts/test.py --only {test}', bare.stderr)
        wrapped = subprocess.run([str(ROOT/'scripts/php-test'), test], cwd=ROOT, capture_output=True, text=True, timeout=30)
        self.assertEqual(wrapped.returncode, 0, wrapped.stderr)

    def test_php_test_outside_the_runner_names_the_test_file_or_the_default_suites(self):
        # php-test named its last argument, so a trailing flag or a lint target became the suggested test path.
        env = {key: value for key, value in os.environ.items() if not key.startswith('PAYMENTER_TEST_')}
        for args, command in {('tests/native-fixture-test.php', '--fail-after-boot'): ' --only tests/native-fixture-test.php',
                              ('-l', 'Domains/Probe.php'): ''}.items():
            result = subprocess.run([str(ROOT/'scripts/php-test'), *args], cwd=ROOT, env=env, capture_output=True, text=True, timeout=30)
            self.assertEqual(result.returncode, 1)
            self.assertTrue(result.stderr.rstrip().endswith('Run: python3 scripts/test.py'+command), result.stderr)

    def test_a_bare_pytest_run_is_refused_with_commands_that_run_from_anywhere(self):
        # The refusal translated pytest's selection, so a MariaDB file with another test, or a run from tests/, got a
        # command the runner refuses or cannot find.
        spec = importlib.util.spec_from_file_location('entry_conftest', ROOT/'tests/conftest.py')
        conftest = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(conftest)
        class Exit(Exception):
            pass
        def exit(reason, returncode):
            raise Exit(reason, returncode)
        for args, where in ((['tests/'], ROOT), (['tests/test_schema_mariadb.py', 'tests/test_runner_entry.py'], ROOT),
                            (['test_runner_entry.py::EntryTests'], ROOT/'tests')):
            config = types.SimpleNamespace(args=args, invocation_params=types.SimpleNamespace(dir=where))
            with mock.patch.dict(sys.modules, {'pytest': types.SimpleNamespace(exit=exit)}), self.assertRaises(Exit) as raised:
                conftest.pytest_configure(config)
            reason, code = raised.exception.args
            self.assertEqual(code, 2)
            self.assertIn(f'From {ROOT}, run python3 scripts/test.py', reason)
            self.assertNotIn('test_schema_mariadb', reason)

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
