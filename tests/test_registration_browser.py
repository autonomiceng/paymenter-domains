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
        for fixture_script in ('client-script-render.php', 'storefront-unsold-ending-test.php', 'order-contact-form-test.php',
                               'registration-namesilo-nexus-test.php', 'transfer-entry-test.php'):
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
        const searchSubmission = name => {
            const url = new URL(searchUrl);
            url.search = new URLSearchParams({name}).toString();
            return url.href;
        };
        const pages = new Map([
            [localUrl('/'), 'search'],
            [localUrl('/replace'), 'replace'],
            [localUrl('/checkout'), 'checkout'],
            [localUrl('/checkout-us'), 'checkout-us'],
            [localUrl('/transfer-quote'), 'transfer-quote'],
            [localUrl('/transfer-refused'), 'transfer-refused'],
            [searchSubmission('example.invalid'), 'refused'],
            [searchSubmission('example.net'), 'changed'],
        ]);
        const refusals = [];
        let retryCount = 0, suggestionFailures = 0, expired = false;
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
            // One request answers every row of a search; an expired session refuses the whole request.
            const {names, replace} = request.postDataJSON();
            if (expired && names.some(row => row.domain === 'retry.test')) return route.fulfill({status: 419});
            return route.fulfill({json: {rows: names.map(({domain, tile}) => {
                if (domain === 'example.net' && !tile && retryCount++ === 0) return {status: 'error', message: 'Couldn’t check this name.'};
                if (domain === 'retry.test' && suggestionFailures++ === 0) return {status: 'error', message: 'Couldn’t check this name.'};
                const answer = answers[(replace === '41' ? 'replace:' : tile ? 'tile:' : '') + domain];
                assert.ok(answer, 'Lookup asks for a rendered name: ' + domain);
                return typeof answer === 'string' ? {status: 'available', html: answer} : answer;
            })}});
        });
        await page.goto(localUrl('/'));
        const search = page.getByRole('search');
        const name = search.getByRole('textbox');
        const asks = (request, domain, tile) => request.method() === 'POST' && request.url() === checkUrl
            && request.postDataJSON().names.some(row => row.domain === domain && Boolean(row.tile) === tile);
        const fields = async submitted => {
            const posted = new URLSearchParams((await submitted).postData());
            return [posted.get('domain'), posted.get('term'), posted.get('quoted_total')];
        };
        const retried = page.waitForRequest(request => asks(request, 'example.net', false));
        await page.getByRole('button', {name: 'Retry example.net'}).click();
        await retried;
        const typed = page.getByRole('listitem').filter({has: page.getByRole('combobox')});
        const money = async node => ((await node.innerText()).match(/[+−]?\$[\d,.]+/g) ?? []).sort();
        const option = years => typed.locator('option[value="' + years + '"]');
        assert.deepEqual(await money(option(1)), ['$12.00', '$2'], 'Only the first term shows the introductory saving');
        assert.deepEqual(await money(option(3)), ['$40.00']);
        await typed.getByRole('combobox').selectOption('3');
        const quoteId = await typed.getByRole('combobox').getAttribute('aria-describedby');
        assert.deepEqual(await money(typed.locator('[id="' + quoteId + '"]')), ['$2', '$40.00'], 'The selected total retains one saving');
        let submitted = page.waitForRequest(request => request.method() === 'POST' && request.url() === orderUrl);
        await typed.getByRole('button', {name: 'Add to cart, example.net'}).click();
        assert.deepEqual(await fields(submitted), ['example.net', '3', '4000'], 'The chosen term and its total are posted');

        // Suggestions show available names only: a taken name and a failed check leave the grid.
        const tiles = page.getByRole('list', {name: 'Other endings'});
        const shownTiles = () => tiles.locator('[data-register-tile]:not([hidden])').evaluateAll(rows => rows.map(row => row.dataset.domain));
        await page.waitForFunction(() => !document.querySelector('[data-register-tile][data-state="idle"]'));
        assert.deepEqual(await shownTiles(), ['example.org'], 'Only the available suggestion stays');
        // A failed check is not a taken name: the page offers Retry, which checks the same name again.
        const recheck = page.waitForRequest(request => asks(request, 'retry.test', true));
        await page.locator('[data-register-failed]').getByRole('button', {name: 'Retry', exact: true}).click();
        await recheck;
        await tiles.getByRole('button', {name: 'Add to cart, retry.test'}).waitFor();
        assert.deepEqual(await shownTiles(), ['example.org', 'retry.test'], 'A retried suggestion takes its place once available');
        submitted = page.waitForRequest(request => request.method() === 'POST' && request.url() === orderUrl);
        await tiles.getByRole('button', {name: 'Add to cart, example.org'}).click();
        assert.deepEqual(await fields(submitted), ['example.org', '1', '1200'], 'A suggestion adds its shortest term at its shown total');

        await name.fill('example.invalid');
        await search.getByRole('button', {name: 'Search'}).click();
        await page.getByRole('status').filter({hasText: '.invalid'}).waitFor();
        assert.equal(await name.inputValue(), 'example.invalid');
        await name.fill('example.net');
        const resolved = page.waitForRequest(request => asks(request, 'example.net', false));
        await search.getByRole('button', {name: 'Search'}).click();
        await resolved;
        assert.equal(await name.inputValue(), 'example.net', 'A sold ending other than the first stays in the field');
        assert.equal(await page.getByRole('status').filter({hasText: '.invalid'}).count(), 0);
        console.log('Registration retry, chosen term, available-only suggestions, suggestion retry and native form submission passed.');

        await page.goto(localUrl('/replace'));
        const term = page.getByRole('combobox', {name: 'Registration term'});
        const replaceNet = page.getByRole('button', {name: 'Replace example.com with example.net'});
        const replaceOrg = page.getByRole('button', {name: 'Replace example.com with example.org'});
        const net = page.getByRole('listitem').filter({has: replaceNet});
        await replaceNet.waitFor();
        assert.deepEqual(await money(net), ['$1.99', '$9', '−$9.00']);
        await term.selectOption('2');
        assert.equal(await replaceOrg.isDisabled(), true, 'A name without the selected term cannot be ordered');
        assert.deepEqual(await money(net), ['$12.98', '$9', '+$1.99']);
        await term.selectOption('1');
        assert.equal(await replaceOrg.isEnabled(), true);
        await term.selectOption('3');
        submitted = page.waitForRequest(request => request.method() === 'POST' && request.url() === orderUrl);
        await replaceNet.click();
        assert.deepEqual(await fields(submitted), ['example.net', '3', '2397'], 'The new registration uses the displayed quote');
        assert.equal(new URLSearchParams((await submitted).postData()).get('replace'), '41', 'Replacement retains its cart line');

        expired = true;
        await page.goto(localUrl('/'));
        const failedSuggestions = page.locator('[data-register-failed]');
        await failedSuggestions.waitFor();
        assert.match(await failedSuggestions.innerText(), /expired.*Reload/);
        assert.equal(await failedSuggestions.getByRole('button', {name: 'Retry'}).count(), 0);
        await page.goto(localUrl('/checkout'));
        const errors = [];
        page.on('pageerror', error => errors.push(error.message));
        const startContact = () => page.addScriptTag({type: 'module', content: `
            import {Alpine} from '/livewire.js';
            window.contactCalls = [];
            // Apply's server check answers window.refusal's field refusals, yes at once, or waits for releaseCheck while holdCheck is set.
            Alpine.magic('wire', () => ({checkout: payload => window.contactCalls.push(payload),
                call: () => window.refusal ? Promise.resolve(window.refusal)
                    : window.holdCheck ? new Promise(resolve => { window.releaseCheck = resolve; }) : Promise.resolve(true)}));
            Alpine.start();
        `});
        await startContact();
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
        // An edit made while Apply's check runs is never applied unchecked.
        await change.click();
        await street.fill('7 Checked Street');
        await page.evaluate(() => { window.holdCheck = true; });
        await apply.click();
        await page.waitForFunction(() => window.releaseCheck);
        const busy = await street.isDisabled();
        await street.evaluate(el => { el.value = ''; el.dispatchEvent(new Event('input', {bubbles: true})); });
        // The answer lands between frames, before x-show reveals Change.
        await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => {
            window.holdCheck = false; window.releaseCheck(true); resolve();
        })));
        await page.waitForFunction(() => document.activeElement?.matches('#domains-checkout-contact [x-ref="change"]'));
        await submit();
        [, , order] = await calls();
        assert.equal(order.contact.address1, '7 Checked Street', 'Apply accepts only the details it checked');
        assert.equal(busy, true, 'The fields wait while Apply checks them');
        // A field the server refuses shows on that field and belongs to the draft: Cancel drops it, typing clears it.
        const applied = await state.inputValue();
        const refusal = state => state.evaluate(el => [el.getAttribute('aria-invalid'), el.validity.customError,
            !!document.getElementById(el.id + '-client-error')]);
        const answered = () => page.waitForFunction(() => document.activeElement?.matches('#order-contact-state_province, [x-ref="change"]'));
        await page.evaluate(() => { window.refusal = {'contact.state_province': 'Enter your state or province.'}; });
        await change.click();
        await state.fill('Washington');
        await apply.click();
        await answered();
        assert.deepEqual(await refusal(state), ['true', true, true], 'Apply shows the server refusal on its field');
        await cancel.click();
        await change.click();
        assert.deepEqual([await state.inputValue(), ...await refusal(state)], [applied, null, false, false], 'Change after Cancel shows no refusal');
        await state.fill('Washington');
        await apply.click();
        await answered();
        await state.fill('WA');
        assert.deepEqual(await refusal(state), [null, false, false], 'Typing in a refused field clears its refusal');
        await page.evaluate(() => { window.refusal = null; });
        await cancel.click();
        // A checkout refusal marks the .us choice outside the contact editor.
        await page.goto(localUrl('/checkout-us'));
        await startContact();
        const category = page.locator('[data-us] select').first();
        await category.evaluate(el => el.setAttribute('aria-invalid', 'true'));
        await change.click();
        await page.waitForFunction(() => document.activeElement?.matches('[data-us] select, [x-ref="editor"] input'));
        const focused = await page.evaluate(() => document.activeElement.name);
        if (focused !== 'contact[first_name]') {
            console.error('Contact focus:', page.url(), await page.evaluate(() => document.activeElement.outerHTML));
            console.error('Contact screenshot (PNG base64):', (await page.screenshot()).toString('base64'));
        }
        assert.equal(focused, 'contact[first_name]', 'Change focuses the first contact field after a refused .us choice');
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
