# MIT, Copyright (c) 2026 Autonomic Engineering.
"""Affected-test selection for pull request CI: reach, widening, cap, shards, pushes and the status check."""
import importlib.util
import json
from pathlib import Path
import subprocess
import sys
import tempfile
import unittest
from unittest import mock

ROOT = Path(__file__).resolve().parents[1]
spec = importlib.util.spec_from_file_location('domains_affected', ROOT/'scripts/affected.py')
affected = importlib.util.module_from_spec(spec); spec.loader.exec_module(affected)

FILES = {
    'Domains/Support/Clock.php': '<?php\nfinal class Clock {}\n',
    'Domains/Support/Billing.php': '<?php\nfinal class Billing { public function __construct(private Clock $clock) {} }\n',
    'tests/clock-test.php': '<?php\n$clock = new Clock();\n',
    'tests/billing-test.php': '<?php\n$billing = new Billing(new Clock());\n',
    'scripts/test.py': 'print("runner")\n',
    'README.md': 'Clock.php and Billing.php\n',
    **{f'tests/other-{n}-test.php': '<?php\n' for n in range(7)},
}
MAP = {'scan': ['Domains', 'tests', 'scripts'], 'depth': 1, 'core': ['scripts/test.py'],
       'explicit': {'Domains/Support/Billing.php': ['tests/other-0-test.php']}, 'no_tests': ['*.md']}


class AffectedTests(unittest.TestCase):
    def setUp(self):
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        self.root = Path(temp.name)
        for name, text in FILES.items():
            (self.root/name).parent.mkdir(parents=True, exist_ok=True)
            (self.root/name).write_text(text)
        subprocess.run(['git', 'init', '-q', str(self.root)], check=True)
        subprocess.run(['git', '-C', str(self.root), 'add', '.'], check=True)
        patch = mock.patch.object(affected, 'ROOT', self.root)
        patch.start()
        self.addCleanup(patch.stop)
        self.tests = {name for name in FILES if name.startswith('tests/')}

    def pick(self, *files, tests=None):
        return affected.pick(list(files), MAP, self.tests, tests or self.tests)

    def test_class_users_within_depth_and_explicit_tests_are_affected(self):
        self.assertEqual(self.pick('Domains/Support/Clock.php'), (['tests/billing-test.php', 'tests/clock-test.php'], 2, []))
        self.assertEqual(self.pick('Domains/Support/Billing.php'),
                         (['tests/other-0-test.php', 'tests/billing-test.php'], 2, []))

    def test_changed_test_runs_itself_and_docs_run_nothing(self):
        self.assertEqual(self.pick('tests/other-3-test.php'), (['tests/other-3-test.php'], 1, []))
        self.assertEqual(self.pick('README.md'), ([], 0, []))

    def test_core_file_widens_to_the_whole_suite(self):
        ranked, count, notes = self.pick('scripts/test.py')
        self.assertEqual((sorted(ranked), count), (sorted(self.tests), 0))
        self.assertEqual(notes, ['scripts/test.py: core file; widened to the whole suite'])

    def test_shared_file_widens_to_two_hops(self):
        (self.root/'tests/other-1-test.php').write_text('<?php\n$billing = new Billing(new Clock());\n')
        (self.root/'tests/other-2-test.php').write_text('<?php\nnew Billing();\n')
        ranked, count, notes = self.pick('Domains/Support/Clock.php')
        self.assertEqual(ranked[:count], ['tests/billing-test.php', 'tests/clock-test.php', 'tests/other-1-test.php'])
        self.assertEqual(ranked[count:], ['tests/other-2-test.php'])
        self.assertIn('shared (4 of 9 tests within 2 hops); widened', notes[0])

    def test_nightly_test_runs_when_it_changed_when_named_and_in_the_full_run(self):
        spec = {**MAP, 'nightly': ['tests/billing-test.php', 'tests/other-0-test.php'], 'every_change': ['tests/other-0-test.php']}
        select = lambda *files: affected.select(list(files), spec, self.tests, self.tests, 120)[0]
        # billing-test names Billing.php and explicit names other-0-test for it: only the explicit entry picks a nightly test.
        self.assertEqual(select('Domains/Support/Billing.php'), ['tests/other-0-test.php'])
        self.assertFalse({'tests/billing-test.php', 'tests/other-0-test.php'} & set(select('scripts/test.py')))
        self.assertEqual(select('tests/billing-test.php'), ['tests/billing-test.php'])
        runner = mock.Mock(manifest=lambda: {'native': sorted(self.tests)}, test_scheduling=mock.Mock(SLOW_NATIVE=()))
        with mock.patch.object(affected, 'load_runner', return_value=runner), \
                mock.patch.object(affected, 'MAP', mock.Mock(read_text=lambda: json.dumps(spec))), \
                mock.patch.object(sys, 'argv', ['affected.py', '--all']), mock.patch('builtins.print') as out:
            affected.main()
        self.assertIn('tests/billing-test.php', ' '.join(str(call.args[0]) for call in out.call_args_list))
        with self.assertRaisesRegex(SystemExit, 'tests/gone-test.php'):
            affected.select(['README.md'], {**spec, 'nightly': ['tests/gone-test.php']}, self.tests, self.tests, 120)
        # The nightly run checks the list too, so a gone path cannot drop a test there unseen.
        gone = mock.Mock(read_text=lambda: json.dumps({**spec, 'nightly': ['tests/gone-test.php']}))
        with mock.patch.object(affected, 'load_runner', return_value=runner), mock.patch.object(affected, 'MAP', gone), \
                mock.patch.object(sys, 'argv', ['affected.py', '--all']), self.assertRaisesRegex(SystemExit, 'tests/gone-test.php'):
            affected.main()

    def test_cap_keeps_the_nearest_tests_and_says_what_it_left(self):
        self.assertEqual(affected.capped(['b', 'a'], 1, 5), (['a', 'b'], None))
        tests, note = affected.capped(['c', 'a', 'b', 'd'], 1, 2)
        self.assertEqual(tests, ['a', 'c'])
        self.assertIn('capped at 2 of 4 (1 affected, 3 widened)', note)
        self.assertIn('covers the other 2', note)

    def test_shards_hold_each_test_once_and_spread_slow_tests(self):
        tests = [f'tests/t{n}-test.php' for n in range(10)] + ['tests/test_installed_a.py', 'tests/slow-test.php']
        plan = affected.shards(tests, 4, 3, {'slow-test.php'})
        self.assertEqual(len(plan), 3)
        self.assertEqual(sorted(t for part in plan for t in part), sorted(tests))
        self.assertEqual([len(part) for part in plan], [4, 4, 4])
        slow = [sum(t in ('tests/test_installed_a.py', 'tests/slow-test.php') for t in part) for part in plan]
        self.assertEqual(sorted(slow), [0, 1, 1])
        self.assertEqual(affected.shards(tests, 100, 3), [sorted(tests)])
        self.assertEqual(affected.shards([], 4, 3), [])


class InstalledSelection(unittest.TestCase):
    def select(self, *files, cap=120):
        manifest = affected.load_runner().manifest()
        all_tests = {test for tests in manifest.values() for test in tests}
        spec = json.loads(affected.MAP.read_text())
        return affected.select(list(files), spec, all_tests, set(manifest['native']), cap), spec, all_tests, manifest

    def test_class_references_never_takes_a_capped_plan_slot(self):
        (tests, notes), spec, all_tests, manifest = self.select('Domains/Operations/Work/RuntimeWork.php')
        pool = set(manifest['native']) - set(spec['nightly'])
        ranked, count, _ = affected.pick(['Domains/Operations/Work/RuntimeWork.php'], spec, all_tests, pool)
        self.assertGreater(len(ranked), 120)
        self.assertIn('capped at 120', notes[-1])
        self.assertEqual(len(tests), 121)
        self.assertLessEqual(set(ranked[:120]), set(tests))
        self.assertIn('tests/test_class_references.py', tests)

    def test_any_change_but_docs_runs_class_references(self):
        for path in ['tests/Support/dns-template-render.php', 'tests/Support/registrar-transfer-render.php',
                     'tests/Support/request-order-unproven-render.php']:
            with self.subTest(path=path):
                self.assertEqual(self.select(path)[0], (['tests/test_class_references.py'], []))
        self.assertEqual(self.select('docs/testing.md', 'README.md')[0], ([], []))

    def test_installed_harness_changes_select_their_native_tests(self):
        manifest = affected.load_runner().manifest()
        all_tests = {test for tests in manifest.values() for test in tests}
        native = set(manifest['native'])
        selection = json.loads(affected.MAP.read_text())
        installed = {
            'tests/test_installed_namesilo_enrollment.py',
            'tests/test_installed_package.py',
            'tests/test_installed_package_acquisition.py',
            'tests/test_installed_package_enom_exchange.py',
            'tests/test_installed_package_enom_live.py',
            'tests/test_installed_package_enom_management.py',
            'tests/test_installed_package_enom_renewal.py',
            'tests/test_installed_package_enom_test.py',
            'tests/test_installed_package_enom_transfer.py',
            'tests/test_installed_package_fresh.py',
            'tests/test_installed_package_namesilo.py',
            'tests/test_installed_package_upgrade.py',
        }
        cases = {
            'tests/package-lifecycle.php': installed,
            'tests/test_installed_package.py': installed,
            'tests/Support/enom-renewal-race.php': {'tests/test_installed_package_enom_renewal.py'},
            'tests/Support/enom-renewal-restart.php': {'tests/test_installed_package_enom_renewal.py'},
        }
        for path, expected in cases.items():
            with self.subTest(path=path):
                ranked, _, _ = affected.pick([path], selection, all_tests, native)
                self.assertCountEqual(ranked, expected)

    def test_paymenter_pin_change_selects_the_installed_and_upgrade_tests(self):
        printed = subprocess.run([sys.executable, str(ROOT/'scripts/affected.py'), '--files', 'paymenter.version'],
                                 check=True, capture_output=True, text=True).stdout
        selected = {test for line in printed.splitlines() if line.startswith('shard ')
                    for test in line.split(': ', 1)[1].split()}
        upgrade = {'tests/native-identity-inventory-test.php', 'tests/paymenter-upgrade-tripwire-test.php'}
        installed = {test for test in affected.load_runner().manifest()['native']
                     if test.startswith(('tests/test_installed_package', 'tests/test_installed_namesilo_enrollment'))}
        # Every change outside docs also runs the class reference check.
        self.assertEqual(selected, upgrade | installed | {'tests/test_class_references.py'})


def run_git(root, *args):
    return subprocess.run(['git', '-C', str(root), '-c', 'user.name=t', '-c', 'user.email=t@example.com', *args],
                          check=True, capture_output=True, text=True).stdout.strip()


def commit(root, path, text):
    (root/path).parent.mkdir(parents=True, exist_ok=True)
    (root/path).write_text(text)
    run_git(root, 'add', path)
    run_git(root, 'commit', '-q', '-m', path)
    return run_git(root, 'rev-parse', 'HEAD')


class PushChanges(unittest.TestCase):
    """The workflow passes a push's `before`; the selection must see every path the push changed."""

    def setUp(self):
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        self.temp = Path(temp.name)
        self.root = self.temp/'repo'
        subprocess.run(['git', 'init', '-q', '-b', 'main', str(self.root)], check=True)
        self.base = commit(self.root, 'scripts/test.py', 'print("runner")\n')
        patch = mock.patch.object(affected, 'ROOT', self.root)
        patch.start()
        self.addCleanup(patch.stop)

    def test_rollback_push_sees_the_changes_it_removes(self):
        fixed = commit(self.root, 'scripts/test.py', 'print("fixed runner")\n')
        run_git(self.root, 'reset', '-q', '--hard', self.base)
        self.assertEqual(affected.changed_files(fixed), [])  # HEAD is the merge base: a merge base hides it
        self.assertEqual(affected.push_changes(fixed), ['scripts/test.py'])

    def test_force_push_to_another_history_compares_trees(self):
        run_git(self.root, 'checkout', '-q', '-b', 'old')
        old = commit(self.root, 'Domains/Old.php', '<?php\n')
        run_git(self.root, 'checkout', '-q', 'main')
        commit(self.root, 'Domains/New.php', '<?php\n')
        self.assertEqual(affected.push_changes(old), ['Domains/New.php', 'Domains/Old.php'])

    def test_force_push_fetches_the_commit_it_dropped(self):
        upstream = self.root
        dropped = commit(upstream, 'Domains/Dropped.php', '<?php\n')
        run_git(upstream, 'reset', '-q', '--hard', self.base)
        run_git(upstream, 'config', 'uploadpack.allowAnySHA1InWant', 'true')
        run_git(upstream, 'config', 'uploadpack.allowFilter', 'true')
        clone = self.temp/'clone'
        subprocess.run(['git', 'clone', '-q', upstream.as_uri(), str(clone)], check=True)
        with mock.patch.object(affected, 'ROOT', clone):
            self.assertFalse(affected.has_commit(dropped))
            self.assertEqual(affected.push_changes(dropped), ['Domains/Dropped.php'])

    def test_unknown_pushed_over_commit_fails_closed(self):
        with self.assertRaisesRegex(SystemExit, 'cannot fetch the pushed-over commit'):
            affected.push_changes('1'*40)


class StatusCheck(unittest.TestCase):
    """`Native / Status` is the one check a branch rule can require, whatever the shard count."""

    def test_verdict_passes_only_a_good_plan_with_passing_or_no_tests(self):
        self.assertEqual(affected.verdict('success', '8', 'success')[0], True)
        self.assertEqual(affected.verdict('success', '0', 'skipped')[0], True)
        for plan, count, tests in [('success', '8', 'failure'), ('success', '8', 'cancelled'),
                                   ('success', '8', 'skipped'), ('failure', '', 'skipped'),
                                   ('cancelled', '', 'skipped'), ('success', '', 'skipped'),
                                   ('success', '0', 'failure'), ('skipped', '0', 'skipped')]:
            with self.subTest(plan=plan, count=count, tests=tests):
                self.assertEqual(affected.verdict(plan, count, tests)[0], False)

    def test_verdict_command_exit_status(self):
        script = str(ROOT/'scripts/affected.py')
        run = lambda *a: subprocess.run([sys.executable, script, '--verdict', *a], capture_output=True, text=True)
        self.assertEqual(run('success', '0', 'skipped').returncode, 0)
        failed = run('success', '3', 'failure')
        self.assertEqual(failed.returncode, 1)
        self.assertIn('fail: 3 native test(s): failure', failed.stdout)

    def test_workflow_runs_status_after_every_outcome_and_fails_pipelines(self):
        workflow = (ROOT/'.github/workflows/native.yml').read_text()
        job = workflow.split('\n  status:\n', 1)[1]
        self.assertIn('name: Status', job)
        self.assertIn('needs: [plan, test]', job)
        self.assertIn('if: always()', job)
        self.assertIn('scripts/affected.py --verdict "$PLAN" "$COUNT" "$TESTS"', job)
        self.assertIn('PLAN: ${{ needs.plan.result }}', job)
        self.assertIn('TESTS: ${{ needs.test.result }}', job)
        self.assertIn('defaults:\n  run:\n    shell: bash\n', workflow)
        self.assertIn('args=(--push "$BEFORE")', workflow)
        self.assertNotIn('args=(--base "$BEFORE")', workflow)


if __name__ == '__main__':
    unittest.main()
