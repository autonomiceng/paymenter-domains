"""Drive native domain order controls with rendered Blade and offline responses."""
# MIT, Copyright (c) 2026 Autonomic Engineering.
import os
from pathlib import Path
import subprocess
import tempfile


ROOT = Path(__file__).resolve().parents[1]


def main():
    fixture = Path(os.environ['PAYMENTER_TEST_FIXTURE'])
    with tempfile.TemporaryDirectory(prefix='domains-registration-', dir=fixture.parent) as temporary:
        for fixture_script in ('client-script-render.php', 'storefront-unsold-ending-test.php', 'order-contact-form-test.php', 'transfer-entry-test.php'):
            subprocess.run([str(ROOT/'scripts/php-test'), f'tests/{fixture_script}', temporary],
                           cwd=ROOT, check=True, timeout=30)
        subprocess.run(['node', '-e', r'''
const assert = require('node:assert/strict');
const {existsSync, readFileSync} = require('node:fs');
const {join} = require('node:path');
const {chromium} = require('playwright');
(async () => {
    const browser = await chromium.launch({executablePath: process.env.CHROME_BIN || undefined});
    const checkViewport = async (width) => {
        const context = await browser.newContext({viewport: {width, height: 900}, permissions: ['clipboard-read', 'clipboard-write']});
        const page = await context.newPage();
        page.setDefaultTimeout(5000);
        const checkUrl = '/check';
        const fixture = process.argv[1];
        const answers = JSON.parse(readFileSync(join(fixture, 'registration-results.json')));
        const supportFile = join(fixture, 'transfer-support.json');
        const support = existsSync(supportFile) ? JSON.parse(readFileSync(supportFile)) : null;
        let retryCount = 0;
        await page.route('**/*', async route => {
            const request = route.request();
            if (request.method() === 'GET') {
                const url = new URL(request.url());
                if (url.pathname === '/livewire.js') {
                    return route.fulfill({contentType: 'text/javascript', path: join(process.argv[2], 'vendor/livewire/livewire/dist/livewire.esm.js')});
                }
                if (url.href === support) {
                    return route.fulfill({body: 'Support'});
                }
                const result = {'/': 'search', '/checkout': 'checkout',
                    '/transfer-quote': 'transfer-quote', '/transfer-refused': 'transfer-refused', '/domains/register?name=example.invalid&tld=com': 'refused',
                    '/domains/register?name=example&tld=net': 'changed'}[url.pathname + url.search];
                return result ? route.fulfill({contentType: 'text/html; charset=utf-8', body: readFileSync(join(fixture, result + '.html'))})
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

        await page.goto('http://localhost/checkout');
        const errors = [];
        page.on('pageerror', error => errors.push(error.message));
        await page.addScriptTag({type: 'module', content: `
            import {Alpine} from '/livewire.js';
            window.contactCalls = [];
            Alpine.magic('wire', () => ({checkout: payload => window.contactCalls.push(payload)}));
            Alpine.start();
        `});
        const change = page.getByRole('button', {name: 'Change domain contact details'});
        await change.click({timeout: 4000});
        const country = page.getByLabel('Country', {exact: true});
        const state = page.getByLabel('State or province');
        const street = page.getByLabel('Street address');
        const apply = page.getByRole('button', {name: 'Apply domain contact details'});
        const cancel = page.getByRole('button', {name: 'Cancel changes to domain contact details'});
        const save = page.getByRole('checkbox', {name: /save this address and phone/});
        const submit = () => page.locator('#domains-checkout-contact').evaluate(form => form.requestSubmit());
        const calls = () => page.evaluate(() => window.contactCalls);
        await country.selectOption('CA');
        assert.equal(await state.evaluate(el => el.required), true, 'Canada requires a province for Enom');
        await state.fill('');
        await apply.click();
        assert.equal(await state.isVisible(), true, 'A required field must be provided before Apply');
        await country.selectOption('GB');
        assert.equal(await state.evaluate(el => el.required), false, 'The United Kingdom has an optional state for Enom');
        await street.fill('42 Order Street');
        await submit();
        assert.equal((await calls()).length, 0, 'Checkout cannot submit an unapplied contact');
        await apply.click();
        await change.click();
        await street.fill('15 Discarded Street');
        await save.check();
        await cancel.click();
        await page.waitForFunction(() => document.activeElement?.matches('#domains-checkout-contact [x-ref="change"]'));
        assert.equal(await change.evaluate(el => el === document.activeElement), true, 'Cancel returns focus to Change');
        assert.equal((await calls()).length, 0, 'Apply and Cancel never place an order');
        await submit();
        let [order] = await calls();
        assert.deepEqual([order.contact.address1, order.contact.country, order.save_account],
            ['42 Order Street', 'GB', false], 'Native checkout gets the last applied address and opt-in');
        await change.click();
        await save.check();
        await apply.click();
        await submit();
        [, order] = await calls();
        assert.deepEqual([order.contact.address1, order.save_account], ['42 Order Street', true], 'Applied account consent rides on native checkout');
        assert.deepEqual(errors, []);
        console.log('Order contact requirements, Apply, Cancel and checkout payload passed.');

        await page.goto('http://localhost/transfer-quote');
        const ticket = page.getByRole('link', {name: 'Open a transfer ticket'});
        assert.equal(await ticket.getAttribute('href'), support, 'Quote uses the existing native support route');
        assert.ok(support, 'The native ticket fixture supplies its URL');
        await Promise.all([page.waitForURL(support, {timeout: 5000}), ticket.click()]);
        await page.goto('http://localhost/transfer-refused');
        await page.getByRole('status').filter({hasText: 'We don’t offer transfers for .net domains.'}).waitFor();
        assert.equal(await page.locator('[data-domains-results], form input[name=action]').count(), 0);
        console.log('Transfer quote reaches support and a refused ending preserves its reason.');
        await context.close();
    };
    try {
        for (const width of [390, 1440]) await checkViewport(width);
    } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exit(1); });
''', temporary, str(fixture)], cwd=ROOT, check=True, timeout=60)


if __name__ == '__main__':
    main()
