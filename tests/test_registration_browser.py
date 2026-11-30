"""Drive native registration controls with the rendered Blade and offline responses."""
# MIT, Copyright (c) 2026 Autonomic Engineering.
import os
from pathlib import Path
import subprocess
import tempfile


ROOT = Path(__file__).resolve().parents[1]


def main():
    fixture = Path(os.environ['PAYMENTER_TEST_FIXTURE'])
    with tempfile.TemporaryDirectory(prefix='domains-registration-', dir=fixture.parent) as temporary:
        for fixture_script in ('client-script-render.php', 'storefront-unsold-ending-test.php'):
            subprocess.run([str(ROOT/'scripts/php-test'), f'tests/{fixture_script}', temporary],
                           cwd=ROOT, check=True, timeout=30)
        for width in (390, 1440):
            subprocess.run(['node', '-e', r'''
const assert = require('node:assert/strict');
const {readFileSync} = require('node:fs');
const {join} = require('node:path');
const {chromium} = require('playwright');
(async () => {
    const browser = await chromium.launch({executablePath: process.env.CHROME_BIN || undefined});
    try {
        const context = await browser.newContext({permissions: ['clipboard-read', 'clipboard-write']});
        const page = await context.newPage();
        await page.setViewportSize({width: Number(process.argv[2]), height: 900});
        const checkUrl = '/check';
        const fixture = process.argv[1];
        const answers = JSON.parse(readFileSync(join(fixture, 'registration-results.json')));
        let retryCount = 0;
        await page.route('**/*', async route => {
            const request = route.request();
            if (request.method() === 'GET') {
                const url = new URL(request.url());
                const result = {'/': 'search', '/domains/register?name=example.invalid&tld=com': 'refused',
                    '/domains/register?name=example&tld=net': 'changed'}[url.pathname + url.search];
                return result ? route.fulfill({contentType: 'text/html', body: readFileSync(join(fixture, result + '.html'))})
                    : route.fulfill({status: 400});
            }
            if (!new URL(request.url()).pathname.endsWith(checkUrl)) return route.fulfill({status: 204});
            const {domain} = request.postDataJSON();
            if (domain === 'late-placeholder.com' && retryCount++ === 0) return route.fulfill({status: 503});
            assert.ok(answers[domain], 'Lookup asks for a rendered name: ' + domain);
            return route.fulfill({json: {status: 'available', html: answers[domain]}});
        });
        await page.goto('http://localhost/');
        const search = page.getByRole('search');
        const name = search.getByRole('textbox');
        const ending = search.getByRole('combobox');
        await name.fill('');
        await page.evaluate(() => navigator.clipboard.writeText('www.test'));
        await name.press('Control+v');
        assert.deepEqual([await name.inputValue(), await ending.inputValue()], ['www', 'test'],
            'Pasting a sold full name selects its ending while the input still has focus');
        await name.fill('https://www.example.org/path');
        await name.press('Tab');
        assert.deepEqual([await name.inputValue(), await ending.inputValue()], ['example', 'org'],
            'Leaving a full name selects its sold ending');
        await ending.selectOption('com');
        await name.fill('example.invalid');
        await name.press('Tab');
        assert.equal(await name.inputValue(), 'example.invalid', 'An unsold ending stays in the search');

        const first = page.getByRole('listitem').filter({has: page.getByRole('combobox')}).first();
        const second = page.getByRole('listitem').filter({has: page.getByRole('combobox')}).nth(1);
        await first.getByRole('combobox').selectOption('1');
        await second.getByRole('combobox').selectOption('3');
        assert.match(await second.innerText(), /\$12\.00.*\$14\.00/);
        const fixed = page.getByRole('listitem').filter({hasText: 'example.org'});
        assert.equal(await fixed.getByRole('combobox').count(), 0, 'One sold term uses a fixed value');
        const retry = page.getByRole('button', {name: 'Retry late-placeholder.com'});
        const retried = page.waitForRequest(request => request.method() === 'POST'
            && new URL(request.url()).pathname.endsWith(checkUrl));
        await retry.click();
        assert.equal((await retried).postDataJSON().domain, 'late-placeholder.com', 'Retry checks the same exact name');
        await page.getByRole('button', {name: 'Add to cart, late-placeholder.com'}).waitFor();

        const shown = await second.innerText();
        const submitted = page.waitForRequest(request => new URL(request.url()).pathname.endsWith('/order'));
        await second.getByRole('button', {name: /Add to cart/}).click();
        const fields = new URLSearchParams((await submitted).postData());
        assert.deepEqual([fields.get('domain'), fields.get('term'), fields.get('quoted_total'), shown.match(/\$[\d,.]+/)?.[0]],
            ['example.net', '3', '4000', '$40.00']);

        await search.getByRole('button', {name: 'Search'}).click();
        await page.getByRole('status').filter({hasText: '.invalid'}).waitFor();
        assert.equal(await name.inputValue(), 'example.invalid');
        await ending.selectOption('net');
        const resolved = page.waitForRequest(request => request.method() === 'POST'
            && new URL(request.url()).pathname.endsWith(checkUrl) && request.postDataJSON().domain === 'example.net');
        await search.getByRole('button', {name: 'Search'}).click();
        await resolved;
        assert.equal(await name.inputValue(), 'example');
        assert.equal(await page.getByRole('status').filter({hasText: '.invalid'}).count(), 0);
        console.log('Registration paste, blur, offered terms, native form submission and retry passed.');
    } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exit(1); });
''', temporary, str(width)], cwd=ROOT, check=True, timeout=30)


if __name__ == '__main__':
    main()
