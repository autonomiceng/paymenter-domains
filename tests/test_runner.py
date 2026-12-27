# Adapted from Enom tests/test_runner.py; MIT, Copyright (c) 2026 Autonomic Engineering.
import argparse
import contextlib
import importlib.util
import io
import itertools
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
import case_budget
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

    def test_only_paths_run_every_requested_test(self):
        suites = runner.manifest()
        native = [path for path in suites['native'] if path.endswith('-test.php')][:7]
        installed = [path for path in suites['native'] if Path(path).name.startswith('test_installed_package')][:1]
        cases = [(['tests/test_package.py'], ['package'], 1), (['tests/test_schema_mariadb.py'], ['mariadb'], 1),
                 (native[:1], ['native'], 1), (native[:1], ['native'], 2), (native, ['native'], 1),
                 ([*installed, *native[:2]], ['native'], 2), ([native[0], 'tests/test_runner.py'], ['native', 'runner'], 1)]
        for requested, selected, jobs in cases:
            with self.subTest(requested=requested, jobs=jobs), tempfile.TemporaryDirectory() as temp, \
                 mock.patch.dict(os.environ, {'PAYMENTER_TEST_APP': 'pristine'}), \
                 mock.patch.object(runner, 'git_tree', return_value=(None, 'fixture')), \
                 mock.patch.object(runner.tempfile, 'mkdtemp', return_value=temp), \
                 mock.patch.object(runner.sys, 'argv', ['test.py', '--jobs', str(jobs), '--only', *requested]), \
                 mock.patch.object(runner, 'available_memory_mib', return_value=4096), \
                 mock.patch.object(runner.test_workers, 'environments', return_value=([], {})), \
                 mock.patch.object(runner.native, 'prepare', return_value={'source': 'digest'}), \
                 mock.patch.object(runner, 'prepare', return_value=(Path(temp)/'runtime', Path(temp)/'runtime/php', Path(temp)/'runtime/curl.so')), \
                 mock.patch.object(runner, 'run', return_value=0) as run, contextlib.redirect_stdout(io.StringIO()):
                (Path(temp)/'runtime').mkdir()
                self.assertEqual(runner.main(), 0)
                # A named test the runner drops would leave its failure unexecuted.
                expected = [(kind, path) for kind, paths in suites.items() for path in paths if path in requested]
                expected.sort(key=lambda item: (runner.ORDER.index(item[0]), not (item[0]=='native' and Path(item[1]).name.startswith(('test_installed_package','test_installed_namesilo_enrollment')))))
                self.assertEqual([(kind, argv[-1]) for kind, argv in run.call_args.args[0]], expected)
                self.assertEqual(run.call_args.args[3], selected)
                self.assertEqual(run.call_args.kwargs['only'], requested)
                if 'mariadb' in selected:
                    self.assertEqual(run.call_args.kwargs['ae_stripe'], {'verified': True, 'skipped_checks': []})

    def test_container_forwards_mounted_timing_receipt_and_requires_complete_output(self):
        suite = runner.php_suite
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            group = root/'cgroup'/'scope'
            group.mkdir(parents=True)
            (group/'cgroup.subtree_control').write_text('memory')
            repo = root/'repo'
            repo.mkdir()
            timing = root/'prior run.json'
            timing.write_text('{"results": []}')
            flags = ['--jobs', '1', '--suite', 'provider']
            def no_receipt(bundle, rootfs, argv, cwd, env, mounts, **options):
                parser = argparse.ArgumentParser()
                parser.add_argument('--timings-from', action='append')
                parsed, other = parser.parse_known_args(argv[2:])
                self.assertEqual(other, flags)
                path = parsed.timings_from[-1]
                self.assertEqual(cwd, repo)
                # Neither the checkout nor /tmp is writable; the runner's home lives in its own output.
                self.assertEqual((options.get('temporary', ()), cwd in options['writable']), ((), False))
                self.assertTrue(Path(env['HOME']).is_relative_to(options['writable'][0]))
                self.assertEqual(mounts[cwd/path], timing)
                self.assertNotIn(cwd/path, options['writable'])
                self.assertEqual(runner.history(cwd/path), {})
                self.assertEqual(parsed.timings_from, [str(timing)])
                return 0
            with mock.patch.dict(os.environ, {}, clear=True), mock.patch.object(suite, 'CGROUP', group.parent), \
                 mock.patch.object(suite, 'grant_scope', return_value=group), \
                 mock.patch.object(suite, 'membership', return_value=Path('/scope')), \
                 mock.patch.object(tempfile, 'tempdir', directory), \
                 mock.patch.object(suite, 'image_root', return_value=contextlib.nullcontext((root, 'image'))), \
                 mock.patch.object(suite, 'run_bundle', side_effect=no_receipt) as launch, contextlib.redirect_stderr(io.StringIO()), \
                 contextlib.chdir(root), mock.patch.object(runner, 'ROOT', repo), \
                 mock.patch.object(runner, 'manifest', return_value={'provider': [], 'mariadb': []}), \
                 mock.patch.object(suite, 'RUNTIME', root/'absent'), \
                 mock.patch.object(sys, 'argv', ['test.py', '--timings-from', 'old', *flags, '--timings-from='+timing.name]):
                with self.assertRaises(RuntimeError):
                    runner.main(launch=True)
                launch.assert_called_once()
            receipt, = root.glob('domains-tests-*/receipt.json')
            self.assertFalse(json.loads(receipt.read_text())['complete'])

    def test_resources_are_recorded_only_after_the_cgroup_drains(self):
        for drained, status, oom in [(True, 0, 0), (True, 124, 0), (True, 0, 1), (False, 0, 0)]:
            with self.subTest(drained=drained, status=status, oom=oom), tempfile.TemporaryDirectory() as temp:
                root = Path(temp)
                receipt = root/'case.json'
                args = ['case_budget.py', '--name', 'probe', '--test-scope', '--wall', '10',
                        '--memory', '1048576', '--receipt', str(receipt), '--', 'probe']
                event_reads = []
                read_text = Path.read_text

                def execute(argv, *, grace_seconds, env, wall, preexec_fn):
                    group, = root.glob('test-*')
                    self.assertNotIn('DOMAINS_TEST_CGROUP', env)
                    self.assertEqual((group/'memory.max').read_text(), '1048576')
                    self.assertEqual((group/'memory.swap.max').read_text(), '0')
                    self.assertEqual((group/'memory.oom.group').read_text(), '1')
                    self.assertEqual((argv, wall), (['probe'], 10))
                    subprocess.run(['/bin/true'], env=env, preexec_fn=preexec_fn, check=True)
                    self.assertEqual((group/'cgroup.procs').read_text().strip(), '0')
                    (group/'memory.peak').write_text('4096')
                    (group/'memory.events').write_text(f'oom_kill {oom}\n')
                    (group/'cpu.stat').write_text('usage_usec 25000\n')
                    return status

                def read(path, *args, **kwargs):
                    if path.name == 'cgroup.events':
                        self.assertEqual((path.parent/'cgroup.kill').read_text(), '1')
                        event_reads.append(path)
                        return 'populated 0\n' if drained and len(event_reads) > 1 else 'populated 1\n'
                    if path.name == 'memory.peak':
                        self.assertGreaterEqual(len(event_reads), 2)
                    return read_text(path, *args, **kwargs)

                def remove(group):
                    self.assertTrue(drained)
                    self.assertGreaterEqual(len(event_reads), 2)
                    self.assertFalse(receipt.exists())

                with mock.patch.object(sys, 'argv', args), mock.patch.dict(os.environ, DOMAINS_TEST_CGROUP=temp), \
                     mock.patch.object(case_budget, 'time', mock.Mock(monotonic=itertools.count(step=0.25).__next__)), \
                     mock.patch.object(case_budget, 'supervise', side_effect=execute), \
                     mock.patch.object(case_budget.resource, 'getrusage', return_value=mock.Mock(ru_maxrss=8)), \
                     mock.patch.object(Path, 'read_text', read), mock.patch.object(Path, 'rmdir', remove):
                    if drained:
                        self.assertEqual(case_budget.main(), status or oom)
                    else:
                        with self.assertRaises(TimeoutError):
                            case_budget.main()
                self.assertEqual(receipt.exists(), drained)
                if drained:
                    data = json.loads(receipt.read_text())
                    self.assertEqual((data['process_exit'], data['oom_kill'], data['exit']), (status, oom, status or oom))
                    self.assertEqual((data['wall_seconds'], data['memory_bytes'], data['cpu_seconds']), (0.25, 4096, 0.025))

    def test_mariadb_skip_is_not_acceptance(self):
        with tempfile.TemporaryDirectory() as temp:
            root = Path(temp); (root/'Domains').mkdir(); (root/'output').mkdir()
            with mock.patch.object(runner, 'ROOT', root), mock.patch.object(runner, 'execute', return_value=(b'image unavailable', b'', 77, False)), contextlib.redirect_stdout(io.StringIO()):
                ae = {'verified': False, 'skipped_checks': ['receipt_owner_contract']}
                self.assertEqual(runner.run([('mariadb', ['probe'])], {}, root/'output', ['mariadb'], {}, jobs=4, ae_stripe=ae), 77)
            receipt = json.loads((root/'output/receipt.json').read_text())
            self.assertEqual(receipt['ae_stripe'], ae)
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

    def test_all_requires_a_green_database_run_before_the_offline_suites(self):
        with mock.patch.dict(os.environ, {'PAYMENTER_TEST_APP': 'pristine'}), \
             mock.patch.object(sys, 'argv', ['test.py', '--all', '--jobs', '1']), \
             mock.patch.object(subprocess, 'Popen') as database, \
             mock.patch.object(os, 'execv', side_effect=SystemExit) as offline:
            database.return_value.wait.side_effect = [77, KeyboardInterrupt, 0, 0]
            self.assertEqual(runner.main(), 77)
            with self.assertRaises(KeyboardInterrupt):
                runner.main()
            database.return_value.terminate.assert_called_once_with()  # The database run removes its own container.
            offline.assert_not_called()
            with self.assertRaises(SystemExit):
                runner.main()
            command = [sys.executable, runner.__file__, '--jobs', '1']
            self.assertEqual(database.call_args.args[0], [*command, '--suite', 'mariadb'])
            offline.assert_called_once_with(sys.executable, command)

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
            with mock.patch.object(runner.native, 'ae_source', return_value=None), contextlib.redirect_stderr(io.StringIO()):
                self.assertEqual(runner.main(), 0)
                standalone = run.call_args.args[0]
                self.assertEqual(run.call_args.kwargs['coverage'], 'standalone')
                ae = run.call_args.kwargs['ae_stripe']
                self.assertFalse(ae['verified'])
                self.assertIn('card_capture', ae['skipped_checks'])
                self.assertIn('class_references', ae['skipped_checks'])
                self.assertIn('receipt_owner_contract', ae['skipped_checks'])
                pair = next(path for path in suites['native'] if path.startswith('tests/paired/'))
                self.assertIn(pair, ae['skipped_checks'])
                with mock.patch.object(sys, 'argv', ['test.py', '--only', pair]), self.assertRaises(ValueError):
                    runner.main()
                run.assert_called_once()
                with mock.patch.object(sys, 'argv', ['test.py', '--suite', 'mariadb']):
                    self.assertEqual(runner.main(), 0)
                    self.assertEqual(run.call_args.kwargs['ae_stripe'], {'verified': False, 'skipped_checks': ['receipt_owner_contract']})
            self.assertEqual(runner.main(), 0)
            self.assertEqual(run.call_args.kwargs['ae_stripe'], {'verified': True, 'skipped_checks': []})
        commands = run.call_args.args[0]
        self.assertEqual(standalone, [(kind, argv) for kind, argv in commands
                                      if kind != 'native' or not argv[-1].startswith('tests/paired/')])
        expected = [(kind, path) for kind, paths in suites.items() if kind != 'mariadb' for path in paths]
        expected.sort(key=lambda item: (runner.ORDER.index(item[0]), not (item[0]=='native' and Path(item[1]).name.startswith(('test_installed_package','test_installed_namesilo_enrollment')))))
        self.assertEqual([(kind, argv[-1]) for kind, argv in commands if kind != 'lint'], expected)
        lint = [[str(ROOT/'scripts/php-test'), '-l', str(path.relative_to(ROOT))]
                for area in ['Domains', 'tests'] for path in sorted((ROOT/area).rglob('*.php'))]
        test_files = [argv[-1] for argv in lint if argv[-1].startswith('tests/')]
        lint.append([str(ROOT/'scripts/php-test'), 'tests/unused-imports.php', *test_files])
        self.assertEqual([argv for kind, argv in commands if kind == 'lint'], lint)
        self.assertIsNone(run.call_args.kwargs['only'])

    def test_lint_reports_unused_class_aliases_in_their_namespace(self):
        with tempfile.TemporaryDirectory() as temp:
            path = Path(temp)/'example.php'
            path.write_text(r"""<?php
namespace First {
    use Example\{Annotation, Marker, Embedded, Quoted, Later, Path as Prefix,
        Missing as Stale, function helper, const FLAG};
    use function Example\{one, two};
    /** @param Annotation $arg */
    #[Marker]
    function fixture($arg) {
        $source = <<<'CODE'
Embedded::class
CODE;
        return function () use ($source) { return ['Quoted', Prefix\Leaf::class]; };
    }
    class Sample { use Feature; const NAMESPACE = 1; function run(Later $value) {} }
}
namespace Second {
    use Example\Marker;
    new Stale();
}
""")
            result = subprocess.run([ROOT/'scripts/php-test', ROOT/'tests/unused-imports.php', path],
                                    text=True, capture_output=True)
            self.assertEqual(result.returncode, 1, result.stdout + result.stderr)
            errors = result.stderr.splitlines()
            self.assertEqual(len(errors), 2, result.stderr)
            for error, (line, alias) in zip(errors, [(4, 'Stale'), (17, 'Marker')]):
                self.assertIn(f'{path}:{line}:', error)
                self.assertIn(alias, error)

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
