# MIT, Copyright (c) 2026 Autonomic Engineering.
"""Affected-test selection for pull request CI: reach and the status check."""
import importlib.util
from pathlib import Path
import subprocess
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
