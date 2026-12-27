# MIT, Copyright (c) 2026 Autonomic Engineering.
"""Affected-test selection for pull request CI: reach and the status check."""
import contextlib
import importlib.util
import io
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
    'Domains/Admin/FixtureViewDomain.php': '<?php\nfinal class FixtureViewDomain {}\n',
    'tests/fixture-staff-domain-test.php': '<?php\nnew FixtureViewDomain();\n',
    'tests/Support/fixture-record-form.php': '<?php\n$page = new FixtureViewDomain();\n',
    'tests/fixture-record-editor-test.php': "<?php\nrequire __DIR__.'/Support/fixture-record-form.php';\n",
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
        self.tests = {name for name in FILES if name.endswith('-test.php')}

    def pick(self, *files, tests=None):
        return affected.pick(list(files), MAP, self.tests, tests or self.tests)

    def test_class_users_within_depth_and_explicit_tests_are_affected(self):
        self.assertEqual(self.pick('Domains/Support/Clock.php'), (['tests/billing-test.php', 'tests/clock-test.php'], 2, []))
        self.assertEqual(self.pick('Domains/Support/Billing.php'),
                         (['tests/other-0-test.php', 'tests/billing-test.php'], 2, []))

    def test_direct_fixture_import_brings_its_explicit_tests_before_the_cap(self):
        target = 'tests/other-1-test.php'
        spec = {**MAP, 'explicit': {'tests/Support/fixture-*.php': [target]}}
        picked, _, direct = affected.select(['Domains/Admin/FixtureViewDomain.php'], spec, self.tests, self.tests, 1)
        self.assertEqual(([target], [target]), (picked, direct))

    def test_view_domain_picks_the_record_editor_through_its_fixture_after_direct_tests(self):
        files = ['Domains/Admin/FixtureViewDomain.php']
        direct = 'tests/fixture-staff-domain-test.php'
        editor = 'tests/fixture-record-editor-test.php'
        self.assertEqual(affected.select(files, MAP, self.tests, self.tests, 2)[0], [editor, direct])
        self.assertEqual(affected.select(files, MAP, self.tests, self.tests, 1)[0], [direct])

    def test_direct_tests_are_named_and_an_unknown_suite_names_the_valid_ones(self):
        self.assertEqual(affected.select(['Domains/Support/Clock.php'], MAP, self.tests, self.tests, 120)[2],
                         ['tests/billing-test.php', 'tests/clock-test.php'])
        runner = mock.Mock(manifest=lambda: {'native': [], 'ui': []})
        with mock.patch.object(affected, 'load_runner', return_value=runner), \
                mock.patch.object(sys, 'argv', ['affected.py', '--all', '--suite', 'offline']), \
                contextlib.redirect_stderr(io.StringIO()) as err, self.assertRaises(SystemExit):
            affected.main()
        self.assertIn('unknown suite offline; use one of: native, ui', err.getvalue())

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

    def test_a_map_key_named_twice_is_refused_by_name(self):
        path = self.root/'map.json'
        path.write_text('{"explicit": {"Domains/Support/Clock.php": ["tests/clock-test.php"], "Domains/Support/Clock.php": ["tests/other-0-test.php"]}}')
        with self.assertRaisesRegex(SystemExit, '"Domains/Support/Clock.php" is named twice'):
            affected.read_map(path)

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
