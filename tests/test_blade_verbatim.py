"""Keep server-side Blade expressions out of browser-literal blocks, and links out of a page head's actions."""
# MIT, Copyright (c) 2026 Autonomic Engineering.
from pathlib import Path
import re
import unittest

ROOT = Path(__file__).resolve().parents[1]
BLOCK = re.compile(r'@verbatim\b(.*?)@endverbatim\b', re.DOTALL)
EXPRESSION = re.compile(r'(?<![\w@])@[A-Za-z_]\w*|\{\{|\{!!')


def expressions(source):
    return [(source.count('\n', 0, block.start(1) + match.start()) + 1, match.group())
            for block in BLOCK.finditer(source)
            for match in EXPRESSION.finditer(block.group(1))]
HEAD = re.compile(r'<x-domains::customer\.head\b.*?</x-domains::customer\.head>', re.DOTALL)
ACTIONS = re.compile(r'<x-slot:actions>(.*?)</x-slot:actions>', re.DOTALL)
CONTROL = re.compile(r'<(?:a|button)\b[^>]*')
CLASSES = re.compile(r'''\sclass=["']([^"']*)["']''')


def head_links(source):
    """The controls in a customer page head's actions that are not drawn as buttons."""
    return [control for head in HEAD.findall(source) for actions in ACTIONS.findall(head)
            for control in CONTROL.findall(actions) if not (classes := CLASSES.search(control)) or 'domains-btn' not in classes[1].split()]


class BladeVerbatimTests(unittest.TestCase):
    def test_all_domains_views_have_literal_verbatim_blocks(self):
        views = sorted((ROOT/'Domains/resources/views').rglob('*.blade.php'))
        self.assertTrue(views)
        hits = [f'{path.relative_to(ROOT)}:{line}: {token}' for path in views
                for line, token in expressions(path.read_text())]
        self.assertEqual([], hits, '\n'.join(hits))

    def test_guard_detects_directives_and_both_echo_forms(self):
        for token in ['@js($label)', '@if($ready)', '@custom($label)', '{{ $label }}', '{!! $label !!}']:
            with self.subTest(token=token):
                self.assertTrue(expressions('@verbatim\n' + token + '\n@endverbatim'))
        self.assertEqual([], expressions('@js($label)\n@verbatim\nconst value = {ready: true};\n@endverbatim'))

    def test_page_head_actions_are_buttons(self):
        views = {path: path.read_text() for path in (ROOT/'Domains/resources/views').rglob('*.blade.php')}
        self.assertTrue(any(ACTIONS.search(head) for source in views.values() for head in HEAD.findall(source)))
        hits = [f'{path.relative_to(ROOT)}: {control}' for path, source in views.items() for control in head_links(source)]
        self.assertEqual([], hits, 'Give each the domains-btn class:\n' + '\n'.join(hits))


if __name__ == '__main__':
    unittest.main()
