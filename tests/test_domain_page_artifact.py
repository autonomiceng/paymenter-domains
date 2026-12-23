"""Check the heading and invoice-only actions in the actual offline domain-page render artifacts."""
# MIT, Copyright (c) 2026 Autonomic Engineering.
from html.parser import HTMLParser
import os
from pathlib import Path
import subprocess
import tempfile

ROOT = Path(__file__).resolve().parents[1]


class Page(HTMLParser):
    def __init__(self):
        super().__init__()
        self.keys = []
        self.links = []
        self.headings = []
        self.heading = None

    def handle_starttag(self, tag, attrs):
        # Every h1 start counts, closed or not, as the browser builds one heading for each.
        if tag == 'h1':
            self.heading = []
            self.headings.append(self.heading)
        attrs = dict(attrs)
        self.keys.append(attrs.get('data-domains-key'))
        if tag == 'a':
            self.links.append(attrs.get('href'))

    def handle_data(self, data):
        if self.heading is not None:
            self.heading.append(data)

    def handle_endtag(self, tag):
        if tag == 'h1':
            self.heading = None


def main():
    fixture = Path(os.environ['PAYMENTER_TEST_FIXTURE'])
    with tempfile.TemporaryDirectory(prefix='domains-page-artifacts-', dir=fixture.parent) as temporary:
        result = subprocess.run([str(ROOT/'scripts/php-test'), 'tests/domain-page-render.php', temporary],
                                cwd=ROOT, capture_output=True, text=True, timeout=60)
        assert result.returncode == 0, result.stdout + result.stderr
        for mode in ('dark', 'light'):
            artifact = Path(temporary)/f'domain-page-invoice-due-{mode}.html'
            assert artifact.is_file(), f'{mode}: invoice-due artifact must be generated'
            parser = Page()
            parser.feed(artifact.read_text())
            assert 'invoice' in parser.keys and '/invoices/1043' in parser.links, f'{mode}: the invoice is its own link'
            assert 'renew' not in parser.keys, f'{mode}: no competing renewal request'
            headings = [' '.join(''.join(heading).split()) for heading in parser.headings]
            assert len(headings) == 1 and 'invoice-due.example' in headings[0], f'{mode}: one heading names the domain: {headings}'
        print('Invoice-due dark/light artifacts name the domain and link the invoice without Renew now.')


if __name__ == '__main__':
    main()
