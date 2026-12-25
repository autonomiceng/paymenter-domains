# Adapted from Enom tests/test_runner.py; MIT, Copyright (c) 2026 Autonomic Engineering.
import contextlib
import importlib.util
import io
import json
import os
from pathlib import Path
import subprocess
import sys
import tempfile
import unittest
from unittest import mock

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT/'scripts'))
spec = importlib.util.spec_from_file_location('domains_runner', ROOT/'scripts/test.py')
runner = importlib.util.module_from_spec(spec); spec.loader.exec_module(runner)

class RunnerTests(unittest.TestCase):
    def setUp(self):
        memory = mock.patch.object(runner, 'available_memory_mib', return_value=8192)
        memory.start(); self.addCleanup(memory.stop)
        prepared = mock.patch.multiple(runner.test_workers, prepare_databases=mock.DEFAULT, prepare_opcodes=mock.DEFAULT)
        prepared.start(); self.addCleanup(prepared.stop)
        ae = mock.patch.object(runner.native, 'ae_source')
        ae.start(); self.addCleanup(ae.stop)

    def test_failures_keep_scheduling_including_installed_commands(self):
        paths = ['first', 'second', 'tests/test_installed_package.py', 'last']
        commands = [('native', [path]) for path in paths]
        for jobs in [1, 2]:
            with self.subTest(jobs=jobs), tempfile.TemporaryDirectory() as temp:
                root = Path(temp); (root/'Domains').mkdir(); output = root/'output'; output.mkdir()
                def execute(argv, **kwargs): return argv[-1].encode(), b'', int(argv[-1] in [paths[0], paths[2]]), False
                with mock.patch.object(runner, 'ROOT', root), mock.patch.object(runner, 'execute', side_effect=execute) as called, \
                     mock.patch.object(runner.Processes, 'cancel') as cancel, contextlib.redirect_stdout(io.StringIO()):
                    self.assertEqual(runner.run(commands, {}, output, ['native'], {}, jobs=jobs), 1)
                receipt = json.loads((output/'receipt.json').read_text())
                self.assertFalse(receipt['complete']); self.assertEqual(called.call_count, len(commands))
                cancel.assert_not_called(); self.assertEqual(receipt['not_run'], [])
                self.assertEqual([row['argv'] for row in receipt['results']], [argv for _, argv in commands])
                self.assertEqual([row['exit'] for row in receipt['results']], [1, 0, 1, 0])
                self.assertEqual(receipt['first_failure'], 0); self.assertEqual(receipt['failures'], [0, 2])
                for index, path in enumerate(paths): self.assertEqual((output/f'{index:03d}.stdout.txt').read_text(), path)

    def test_mariadb_skip_is_not_acceptance(self):
        with tempfile.TemporaryDirectory() as temp:
            root = Path(temp); (root/'Domains').mkdir(); (root/'output').mkdir()
            with mock.patch.object(runner, 'ROOT', root), mock.patch.object(runner, 'execute', return_value=(b'image unavailable', b'', 77, False)), contextlib.redirect_stdout(io.StringIO()):
                self.assertEqual(runner.run([('mariadb', ['probe'])], {}, root/'output', ['mariadb'], {}, jobs=4), 77)
            receipt = json.loads((root/'output/receipt.json').read_text())
            self.assertFalse(receipt['complete'])
            self.assertEqual(receipt['skipped_suites'], ['mariadb'])
            self.assertTrue(receipt['results'][0]['skipped'])
            self.assertEqual(receipt['jobs'], 1)

    def test_failure_timeout_or_source_mutation_preserves_output(self):
        for failure in ['timeout', 'exit', 'mutation']:
            with self.subTest(failure=failure), tempfile.TemporaryDirectory() as temp:
                root = Path(temp); (root/'Domains').mkdir(); (root/'output').mkdir()
                runtime = root/'Domains/Probe.php'; runtime.write_bytes(b'<?php')
                def execute(argv, **kwargs):
                    self.assertEqual(kwargs['timeout'], 60)
                    if failure == 'timeout':
                        return b'partial', b'problem', 124, True
                    if failure == 'mutation': runtime.write_bytes(b'<?php // changed')
                    return b'partial', b'problem', 1 if failure == 'exit' else 0, False
                with mock.patch.object(runner, 'ROOT', root), mock.patch.object(runner, 'execute', side_effect=execute) as called, \
                     contextlib.redirect_stdout(io.StringIO()), contextlib.redirect_stderr(io.StringIO()):
                    self.assertEqual(runner.run([('provider', ['php', 'probe']), ('provider', ['php', 'next'])], {}, root/'output', ['provider'], {}, fail_fast=True), 1)
                executed = 2 if failure == 'mutation' else 1
                self.assertEqual(called.call_count, executed)
                receipt = json.loads((root/'output/receipt.json').read_text())
                self.assertFalse(receipt['complete'])
                self.assertEqual(len(receipt['results']), executed)
                self.assertEqual(receipt['results'][0]['timed_out'], failure == 'timeout')
                self.assertEqual(receipt['results'][0]['runtime_unchanged'], failure != 'mutation')
                self.assertEqual((root/'output/000.stdout.txt').read_bytes(), b'partial')
                self.assertEqual((root/'output/000.stderr.txt').read_bytes(), b'problem')

    def test_manifest_assigns_unlisted_tests_to_native_and_refuses_misnamed_category_files(self):
        with tempfile.TemporaryDirectory() as temp:
            root = Path(temp); (root/'tests/Support').mkdir(parents=True)
            for name in ['b-test.php', 'test_probe.py', 'a-test.php', 'Support/nested-test.php',
                         'Support/Helper.php', 'helper.py', 'provider-test.php']:
                (root/'tests'/name).write_text('')
            suites = {name: [] for name in runner.CATEGORIES if name not in ['lint', 'native']}
            suites['provider'] = ['tests/provider-test.php']
            (root/'tests/suites.json').write_text(json.dumps(suites))
            with mock.patch.object(runner, 'ROOT', root):
                found = runner.manifest()
            self.assertEqual(list(found), [name for name in runner.CATEGORIES if name != 'lint'])
            self.assertEqual(found['native'], ['tests/Support/nested-test.php', 'tests/a-test.php',
                                               'tests/b-test.php', 'tests/test_probe.py'])
            self.assertEqual(found['provider'], ['tests/provider-test.php'])
            for kind, name in [('mariadb', 'test_probe_mariadb.py'), ('runner', 'test_runner_probe.py'),
                               ('package', 'test_package_probe.py')]:
                with self.subTest(kind=kind):
                    (root/'tests'/name).write_text('')
                    with mock.patch.object(runner, 'ROOT', root), self.assertRaisesRegex(ValueError, f'tests/{name} in the {kind} suite'):
                        runner.manifest()
                    suites[kind] = [f'tests/{name}']
                    (root/'tests/suites.json').write_text(json.dumps(suites))
                    with mock.patch.object(runner, 'ROOT', root):
                        self.assertEqual(runner.manifest()[kind], [f'tests/{name}'])
            (root/'tests/probe-test.cjs').write_text('')
            with mock.patch.object(runner, 'ROOT', root), self.assertRaisesRegex(ValueError, 'JavaScript'):
                runner.manifest()

    def test_default_boundary_keeps_every_registered_command_and_lint(self):
        suites = runner.manifest()
        with tempfile.TemporaryDirectory() as temp, \
             mock.patch.object(runner.tempfile, 'mkdtemp', return_value=temp), \
             mock.patch.dict(os.environ, {'PAYMENTER_TEST_APP': 'pristine'}), \
             mock.patch.object(runner.sys, 'argv', ['test.py', '--jobs', '1']), \
             mock.patch.object(runner.native, 'prepare', return_value={}), \
             mock.patch.object(runner, 'prepare', return_value=(Path(temp)/'runtime', Path(temp)/'runtime/php', Path(temp)/'runtime/curl.so')), \
             mock.patch.object(runner, 'run', return_value=0) as run, contextlib.redirect_stdout(io.StringIO()):
            (Path(temp)/'runtime').mkdir()
            self.assertEqual(runner.main(), 0)
        commands = run.call_args.args[0]
        expected = [(kind, path) for kind, paths in suites.items() if kind != 'mariadb' for path in paths]
        expected.sort(key=lambda item: (runner.ORDER.index(item[0]), not (item[0]=='native' and Path(item[1]).name.startswith(('test_installed_package','test_installed_namesilo_enrollment')))))
        self.assertEqual([(kind, argv[-1]) for kind, argv in commands if kind != 'lint'], expected)
        lint = [[str(ROOT/'scripts/php-test'), '-l', str(path.relative_to(ROOT))]
                for area in ['Domains', 'tests'] for path in sorted((ROOT/area).rglob('*.php'))]
        self.assertEqual([argv for kind, argv in commands if kind == 'lint'], lint)
        self.assertIsNone(run.call_args.kwargs['only'])

    def test_hygiene_and_physical_file_limit(self):
        paths = subprocess.check_output(['git', 'ls-files', '-z'], cwd=ROOT).decode().split('\0')
        private = {'.local', '.scratch', '.cache', 'private', 'backups', 'vendor', 'node_modules', 'dist', '__pycache__'}
        for name in filter(None, paths):
            path = ROOT/name
            self.assertFalse(private.intersection(Path(name).parts))
            self.assertFalse(path.is_symlink())
            # The line cap is for text; a bundled archive (a NUL byte) has no lines to read.
            if path.is_file() and b'\0' not in (data := path.read_bytes()): self.assertLessEqual(len(data.splitlines()), 800, name)
        self.assertEqual((ROOT/'LICENSE').read_bytes(), (ROOT/'Domains/LICENSE').read_bytes())


if __name__ == '__main__':
    unittest.main()
