"""Feature list: a feature or check that a branch loses is refused, with the fix, until its own approved entry is there."""
import io
from contextlib import redirect_stderr, redirect_stdout
from pathlib import Path
import subprocess
import sys
import tempfile
import unittest

sys.path.insert(0, str(Path(__file__).resolve().parents[1]/'scripts'))
import feature_list

LINES = {'cart.undo': 'Undo a removal.', 'cart.remove': 'Remove one item.', 'cart.move': 'Move a plan. (no test yet)'}
CHECKS = {'cart.undo': {'tests/undo.php'}, 'cart.remove': {'tests/remove.php'}}
REASON = 'Owner: "yes, drop it" Why: point 19 replaces it'


def listing(lines, *approved):
    return '\n'.join(['# Features', *(f'- {name}: {text}' for name, text in lines.items()), '', '## Approved changes', *approved])


def without(items, name):
    return {key: value for key, value in items.items() if key != name}


class FeatureListTests(unittest.TestCase):
    def refused(self, lines, checks, *approved, before=()):
        return feature_list.refusals(listing(LINES, *before), listing(lines, *approved), checks)

    def test_a_loss_needs_its_own_new_entry(self):
        unchecked = without(CHECKS, 'cart.undo')
        for lost, lines, checks in [('gone', without(LINES, 'cart.undo'), unchecked),
                                    ('reworded', LINES | {'cart.undo': 'Undo the last removal.'}, CHECKS),
                                    ('now without a test', LINES | {'cart.undo': 'Undo a removal. (no test yet)'}, unchecked)]:
            with self.subTest(lost):
                problem, = self.refused(lines, checks)
                self.assertIn(f'cart.undo is {lost}. Put back', problem)
                self.assertIn('add this line under Approved changes: - <date> cart.undo: ', problem)
                entry = f'- 2026-12-24 cart.undo: gone. {REASON}'
                self.assertEqual(self.refused(lines, checks, entry), [])
                for other in [entry.replace('undo', 'remove'), '- 2026-12-24 cart.undo: gone. Why: nobody used it']:
                    self.assertEqual(self.refused(lines, checks, other), [problem])
                self.assertEqual(self.refused(lines, checks, entry, before=[entry]), [problem], 'an earlier yes is spent')

    def test_an_entry_never_excuses_a_deleted_check_or_an_unknown_id(self):
        entry = f'- 2026-12-24 cart.undo: changed. {REASON}'
        for approved in [(), (entry,)]:
            problem, = self.refused(LINES, without(CHECKS, 'cart.undo'), *approved)
            self.assertIn('cart.undo has no check. Restore the assertion', problem)
            for unknown in ('cart.undone', 'card.undo'):
                problem, = self.refused(LINES, CHECKS | {unknown: {'tests/undo.php'}}, *approved)
                self.assertIn(f'tests/undo.php checks {unknown}, which is not listed. Correct the id', problem)

    def test_a_new_feature_and_a_new_check_need_no_entry(self):
        self.assertEqual(self.refused(LINES | {'cart.empty': 'Go to the shop. (no test yet)'}, CHECKS), [])
        checked = CHECKS | {'cart.move': {'tests/move.php'}}
        self.assertIn('cart.move has a check. Take "(no test yet)" off', self.refused(LINES, checked)[0])
        self.assertEqual(self.refused(LINES | {'cart.move': 'Move a plan.'}, checked), [])
        self.assertIn('is not in the form', self.refused(LINES | {'Cart.empty': 'Go to the shop.'}, CHECKS)[0])
        twice = listing(LINES) + '\n- cart.undo: Undo a removal.'
        self.assertIn('an id of its own', feature_list.refusals(listing(LINES), twice.replace('\n## Approved changes', ''), CHECKS)[0])

    def test_a_branch_is_compared_with_its_merge_base(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            git = lambda *args: subprocess.run(['git', *args], cwd=root, check=True, capture_output=True, text=True)
            features, check = root/feature_list.LIST, root/feature_list.TESTS/'undo.php'

            def run():
                with redirect_stderr(io.StringIO()) as err, redirect_stdout(io.StringIO()) as out:
                    return feature_list.main(['main'], root=root), err.getvalue(), out.getvalue()
            git('init', '-q', '-b', 'main')
            git('config', 'user.email', 'tests@example.invalid')
            git('config', 'user.name', 'Tests')
            for path in (features, check):
                path.parent.mkdir(parents=True)
            git('commit', '-q', '--allow-empty', '-m', 'Before the list')
            features.write_text(listing({'cart.undo': 'Undo a removal.'}))
            check.write_text("verify($back, 'cart.undo: The item did not come back.');\n")
            self.assertEqual(run()[0], 0, 'the branch that adds the list has nothing to compare with')
            git('add', '-A')
            git('commit', '-qm', 'Base')
            git('checkout', '-qb', 'topic')
            for comment in ('// {}', '# {}', '/* {} */', 'done();/* {} */', '/*\n{}\n*/', '/** Off for now.\n * {} */'):
                check.write_text(comment.format("verify($back, 'cart.undo: The item did not come back.');")+'\n')
                code, err, _ = run()
                self.assertEqual(code, 1, comment)
                self.assertIn('cart.undo has no check', err)
            check.write_text("Event::listen('eloquent.saved: '.Cart::class);\nverify(true, 'cart.undo: The item did not come back.');\n")
            code, _, out = run()
            self.assertEqual(code, 0)
            self.assertIn('undo.php, which checks cart.undo.', out)
            features.write_text(listing({}))
            check.unlink()
            code, err, _ = run()
            self.assertEqual(code, 1)
            self.assertIn('cart.undo is gone', err)


if __name__ == '__main__':
    unittest.main()
