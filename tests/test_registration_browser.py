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
const {readFileSync} = require('node:fs');
const {join} = require('node:path');
const {chromium} = require('playwright');
const localOrigin = 'http://localhost';
const nativeOrigin = 'http://domains-tests.invalid';
const unexpectedUrl = 'http://unexpected.invalid/transfer-refused';
const localUrl = path => new URL(path, localOrigin).href;
(async () => {
    const browser = await chromium.launch({executablePath: process.env.CHROME_BIN || undefined});
    const checkViewport = async (width) => {
        const context = await browser.newContext({
            viewport: {width, height: 900}, permissions: ['clipboard-read', 'clipboard-write'], serviceWorkers: 'block',
        });
        const page = await context.newPage();
        page.setDefaultTimeout(5000);
        const fixture = process.argv[1];
        const answers = JSON.parse(readFileSync(join(fixture, 'registration-results.json')));
        const support = JSON.parse(readFileSync(join(fixture, 'transfer-support.json')));
        const rendered = await page.evaluate(({searchHtml, orderHtml}) => {
            const template = document.createElement('template');
            template.innerHTML = searchHtml;
            const search = template.content.querySelector('form[data-register-search][method="get" i]')?.getAttribute('action');
            const check = template.content.querySelector('[data-domains-results]')?.getAttribute('data-domains-results');
            template.innerHTML = orderHtml;
            const order = template.content.querySelector('form[method="post" i]')?.getAttribute('action');
            return {search, check, order};
        }, {searchHtml: readFileSync(join(fixture, 'search.html'), 'utf8'), orderHtml: answers['example.net']});
        const nativeUrl = (destination, route) => {
            assert.ok(destination, 'Missing rendered ' + route + ' destination');
            const url = new URL(destination);
            assert.equal(url.origin, nativeOrigin, 'Unexpected origin for the rendered ' + route + ' destination');
            return url.href;
        };
        const searchUrl = nativeUrl(rendered.search, 'search');
        const checkUrl = nativeUrl(rendered.check, 'check');
        const orderUrl = nativeUrl(rendered.order, 'order');
        const supportUrl = nativeUrl(support, 'support');
        const searchSubmission = (name, tld) => {
            const url = new URL(searchUrl);
            url.search = new URLSearchParams({name, tld}).toString();
            return url.href;
        };
        const pages = new Map([
            [localUrl('/'), 'search'],
            [localUrl('/checkout'), 'checkout'],
            [localUrl('/transfer-quote'), 'transfer-quote'],
            [localUrl('/transfer-refused'), 'transfer-refused'],
            [searchSubmission('example.invalid', 'com'), 'refused'],
            [searchSubmission('example', 'net'), 'changed'],
        ]);
        const refusals = [];
        let retryCount = 0;
        await context.route('**/*', async route => {
            const request = route.request();
            const method = request.method();
            const url = new URL(request.url());
            const refuse = reason => {
                const message = `${reason}: ${method} ${url.origin}${url.pathname}`;
                refusals.push(message);
                console.log(message);
                return route.abort('blockedbyclient');
            };
            if (url.origin !== localOrigin && url.origin !== nativeOrigin) return refuse('Unexpected origin');
            if (method === 'GET') {
                if (url.href === localUrl('/livewire.js')) {
                    return route.fulfill({contentType: 'text/javascript', path: join(process.argv[2], 'vendor/livewire/livewire/dist/livewire.esm.js')});
                }
                if (url.href === supportUrl) {
                    return route.fulfill({body: 'Support'});
                }
                const result = pages.get(url.href);
                if (result) return route.fulfill({contentType: 'text/html; charset=utf-8', body: readFileSync(join(fixture, result + '.html'))});
            }
            if (method === 'POST' && url.href === orderUrl) return route.fulfill({status: 204});
            if (method !== 'POST' || url.href !== checkUrl) return refuse('Unexpected method or destination');
            const {domain} = request.postDataJSON();
            if (domain === 'late-placeholder.com' && retryCount++ === 0) return route.fulfill({status: 503});
            assert.ok(answers[domain], 'Lookup asks for a rendered name: ' + domain);
            return route.fulfill({json: {status: 'available', html: answers[domain]}});
        });
        await page.goto(localUrl('/'));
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
            && request.url() === checkUrl);
        await retry.click();
        assert.equal((await retried).postDataJSON().domain, 'late-placeholder.com', 'Retry checks the same exact name');
        await page.getByRole('button', {name: 'Add to cart, late-placeholder.com'}).waitFor();

        const shown = await second.innerText();
        const submitted = page.waitForRequest(request => request.method() === 'POST' && request.url() === orderUrl);
        await second.getByRole('button', {name: /Add to cart/}).click();
        const fields = new URLSearchParams((await submitted).postData());
        assert.deepEqual([fields.get('domain'), fields.get('term'), fields.get('quoted_total'), shown.match(/\$[\d,.]+/)?.[0]],
            ['example.net', '3', '4000', '$40.00']);

        await search.getByRole('button', {name: 'Search'}).click();
        await page.getByRole('status').filter({hasText: '.invalid'}).waitFor();
        assert.equal(await name.inputValue(), 'example.invalid');
        await ending.selectOption('net');
        const resolved = page.waitForRequest(request => request.method() === 'POST'
            && request.url() === checkUrl && request.postDataJSON().domain === 'example.net');
        await search.getByRole('button', {name: 'Search'}).click();
        await resolved;
        assert.equal(await name.inputValue(), 'example');
        assert.equal(await page.getByRole('status').filter({hasText: '.invalid'}).count(), 0);
        console.log('Registration paste, blur, offered terms, native form submission and retry passed.');

        await page.goto(localUrl('/checkout'));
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

        await page.goto(localUrl('/transfer-quote'));
        const ticket = page.getByRole('link', {name: 'Open a transfer ticket'});
        assert.equal(await ticket.getAttribute('href'), support, 'Quote uses the existing native support route');
        assert.ok(support, 'The native ticket fixture supplies its URL');
        await Promise.all([page.waitForURL(support, {timeout: 5000}), ticket.click()]);
        await page.goto(localUrl('/transfer-refused'));
        await page.getByRole('status').filter({hasText: 'We don’t offer transfers for .net domains.'}).waitFor();
        assert.equal(await page.locator('[data-domains-results], form input[name=action]').count(), 0);
        console.log('Transfer quote reaches support and a refused ending preserves its reason.');
        if (width === 390) {
            try {
                await assert.rejects(page.goto(unexpectedUrl), /net::ERR_BLOCKED_BY_CLIENT/,
                    'The known transfer-refused path must be blocked on the unexpected origin');
            } catch (error) {
                console.error('Origin probe URL:', page.url());
                console.error('Origin probe DOM:', await page.getByRole('status').evaluateAll(nodes => nodes.map(node => node.outerHTML)));
                console.error('Origin probe screenshot (PNG base64):', (await page.screenshot()).toString('base64'));
                throw error;
            }
        }
        assert.deepEqual(refusals, width === 390 ? ['Unexpected origin: GET ' + unexpectedUrl] : []);
        await context.close();
    };
    try {
        for (const width of [390, 1440]) await checkViewport(width);
    } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exit(1); });
''', temporary, str(fixture)], cwd=ROOT, check=True, timeout=60)


if __name__ == '__main__':
    main()
