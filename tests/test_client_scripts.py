"""Syntax-check actual inline scripts after Laravel renders every shared-script consumer."""
# MIT, Copyright (c) 2026 Autonomic Engineering.
from html.parser import HTMLParser
import os
import json
from pathlib import Path
import re
import shutil
import subprocess
import tempfile

ROOT = Path(__file__).resolve().parents[1]


class InlineScripts(HTMLParser):
    def __init__(self):
        super().__init__()
        self.scripts = []
        self.live = None
        self.current = None

    def handle_starttag(self, tag, attrs):
        attrs = dict(attrs)
        if attrs.get('id') == 'domains-live':
            self.live = attrs
        if tag == 'script' and 'src' not in attrs:
            self.current = []

    def handle_data(self, data):
        if self.current is not None:
            self.current.append(data)

    def handle_endtag(self, tag):
        if tag == 'script' and self.current is not None:
            self.scripts.append(''.join(self.current))
            self.current = None


def bare_secret_fields():
    """Secret fields that can't show what is typed, or that a browser would offer to save as a login."""
    bare = []
    for path in (ROOT/'Domains').rglob('*.php'):
        source = path.read_text()
        fields = re.findall(r'->password\(\).{0,60}', source) + re.findall(r'<input\b[^>]*type="password".*', source)
        bare += [f'{path.name}: {field[:90]}' for field in fields
                 if 'one-time-code' not in field or not re.search(r'->revealable\(\)|x-bind:type=', field)]
    return bare


def main():
    assert not bare_secret_fields(), bare_secret_fields()
    node = shutil.which('node')
    assert node, 'Node.js is required to syntax-check rendered client scripts'
    fixture = Path(os.environ['PAYMENTER_TEST_FIXTURE'])
    with tempfile.TemporaryDirectory(prefix='domains-client-scripts-', dir=fixture.parent) as temporary:
        result = subprocess.run([str(ROOT/'scripts/php-test'), 'tests/client-script-render.php', temporary],
                                cwd=ROOT, capture_output=True, text=True, timeout=60)
        assert result.returncode == 0, result.stdout + result.stderr
        paths = sorted(Path(temporary).glob('*.html'))
        # Discover consumers so adding a new include requires adding a render case too.
        consumers = {str(path.relative_to(ROOT/'Domains/resources/views'))[:-10]
                     for path in (ROOT/'Domains/resources/views').rglob('*.blade.php')
                     if re.search(r"@include\s*\(\s*['\"]domains::partials\.client-script['\"]", path.read_text())}
        expected = consumers | {'partials.client-script', 'replace', 'taken', 'show-records', 'show-management-pending', 'show-privacy-unknown', 'show-forwarding-unknown', 'show-order-pending'}
        assert {path.stem for path in paths} == expected, 'Render cases must cover every client-script consumer'
        count = 0
        for path in paths:
            parser = InlineScripts()
            parser.feed(path.read_text())
            assert parser.live is not None and parser.scripts, f'{path.name}: shared script must render'
            for index, script in enumerate(parser.scripts):
                checked = subprocess.run([node, '--check', '-'], input=script, capture_output=True, text=True, timeout=10)
                assert checked.returncode == 0, f'{path.name} inline script {index}: {checked.stderr}'
                count += 1
        pending = InlineScripts()
        pending.feed((Path(temporary)/'show-management-pending.html').read_text())
        for setting in ('privacy', 'forwarding'):
            unknown = InlineScripts()
            rendered = (Path(temporary)/f'show-{setting}-unknown.html').read_text()
            unknown.feed(rendered)
            assert f'data-management-pending="{setting}" data-operation="42" data-unknown' in rendered, f'Unknown {setting} keeps its polling hooks'
            assert pending.scripts[-1] == unknown.scripts[-1], f'Unknown {setting} keeps polling'
        checked = subprocess.run([node, str(ROOT/'tests/Support/management-poll.js')],
                                 input=pending.scripts[-1], capture_output=True, text=True, timeout=10)
        assert checked.returncode == 0, checked.stdout + checked.stderr
        pending = InlineScripts()
        pending.feed((Path(temporary)/'show-order-pending.html').read_text())
        order = [script for script in pending.scripts if '/order-status' in script]
        assert len(order) == 1, 'A pending order renders one status script'
        checked = subprocess.run([node, str(ROOT/'tests/Support/order-poll.js')],
                                 input=order[0], capture_output=True, text=True, timeout=10)
        assert checked.returncode == 0, checked.stdout + checked.stderr
        print(checked.stdout.strip())
        scripts = InlineScripts()
        scripts.feed((Path(temporary)/'show-records.html').read_text())
        checked = subprocess.run([node, str(ROOT/'tests/Support/nameserver-submit.js')],
                                 input=json.dumps({'form': json.loads((Path(temporary)/'nameserver-form.json').read_text()),
                                                   'script': scripts.scripts[0]}),
                                 capture_output=True, text=True, timeout=10)
        assert checked.returncode == 0, checked.stdout + checked.stderr
        print(checked.stdout.strip())
        scripts = InlineScripts()
        scripts.feed((Path(temporary)/'search.html').read_text())
        checked = subprocess.run([node, str(ROOT/'tests/Support/search-summary.js')],
                                 input=json.dumps({'script': scripts.scripts[0]}), capture_output=True, text=True, timeout=10)
        assert checked.returncode == 0, checked.stdout + checked.stderr
        assert 'Search summary, failed fetches and alternative-name bodies: 20 cases passed.' in checked.stdout
        print(checked.stdout.strip())
        # Execute the actual rendered summary closure with transfer result rows.
        checked = subprocess.run([node, '-e', r'''
const assert = require('node:assert/strict');
const vm = require('node:vm');
const script = require('node:fs').readFileSync(0, 'utf8');
const start = script.indexOf('const summary = () => {');
const end = script.indexOf('const fail = (row, note) =>', start);
assert.ok(start >= 0 && end > start);
for (const [state, expected] of [['transferable', 'This name can be transferred. Choose Transfer to continue.'],
    ['in_cart', 'Already in your cart. Go to your cart to continue.'],
    ['error', 'Couldn’t check this transfer. Retry to check it.']]) {
    const live = {textContent: ''};
    const row = {dataset: {state}, querySelector: () => ({textContent: ''})};
    const list = {dataset: {mode: 'transfer'}, querySelectorAll: () => [row],
        querySelector: selector => selector === '[data-busy]' ? null : row};
    vm.runInNewContext(script.slice(start, end) + '; summary();', {live, list, none: null});
    assert.equal(live.textContent, expected, state + ' transfer announcement');
}
'''], input=scripts.scripts[0], capture_output=True, text=True, timeout=10)
        assert checked.returncode == 0, checked.stdout + checked.stderr
        scripts = InlineScripts()
        scripts.feed((Path(temporary)/'partials.client-script.html').read_text())
        checked = subprocess.run([node, str(ROOT/'tests/Support/contact-suggestions.js')],
                                 input=json.dumps({'contacts': json.loads((Path(temporary)/'contact-suggestions.json').read_text()),
                                                   'script': scripts.scripts[0]}),
                                 capture_output=True, text=True, timeout=10)
        assert checked.returncode == 0, checked.stdout + checked.stderr
        print(checked.stdout.strip())
        print(f'Syntax checked {count} inline scripts in {len(paths)} real Blade renders.')


if __name__ == '__main__':
    main()
