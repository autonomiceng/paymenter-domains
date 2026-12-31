"""Drive native domain order controls with rendered Blade and offline responses."""
# MIT, Copyright (c) 2026 Autonomic Engineering.
from concurrent.futures import ThreadPoolExecutor
import os
from pathlib import Path
import subprocess
import tempfile


ROOT = Path(__file__).resolve().parents[1]


def main():
    fixture = Path(os.environ['PAYMENTER_TEST_FIXTURE'])
    with tempfile.TemporaryDirectory(prefix='domains-registration-', dir=fixture.parent) as temporary:
        def render(fixture_script):
            # Scripts running at once must not read each other's half-written compiled views.
            with tempfile.TemporaryDirectory(prefix='domains-views-', dir=fixture.parent) as views:
                subprocess.run([str(ROOT/'scripts/php-test'), f'tests/{fixture_script}', temporary],
                               cwd=ROOT, env=dict(os.environ, VIEW_COMPILED_PATH=views), check=True, timeout=30)

        # The first script also writes the layout the others share. The slowest of the rest starts first.
        render('client-script-render.php')
        with ThreadPoolExecutor(max_workers=2) as pool:
            list(pool.map(render, ('registration-namesilo-nexus-test.php', 'order-contact-form-test.php',
                                   'transfer-entry-test.php', 'storefront-unsold-ending-test.php')))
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
        const phones = JSON.parse(readFileSync('tests/fixtures/phones.json'));
        const support = JSON.parse(readFileSync(join(fixture, 'transfer-support.json')));
        const rendered = await page.evaluate(({searchHtml, orderHtml, cartHtml}) => {
            const template = document.createElement('template');
            template.innerHTML = searchHtml;
            const search = template.content.querySelector('form[data-register-search][method="get" i]')?.getAttribute('action');
            const check = template.content.querySelector('[data-domains-results]')?.getAttribute('data-domains-results');
            template.innerHTML = orderHtml;
            const order = template.content.querySelector('form[method="post" i]')?.getAttribute('action');
            template.innerHTML = cartHtml;
            const remove = template.content.querySelector('form[method="post" i]')?.getAttribute('action');
            return {search, check, order, remove};
        }, {searchHtml: readFileSync(join(fixture, 'search.html'), 'utf8'), orderHtml: answers['example.net'], cartHtml: answers['cart:example.org'].html});
        const nativeUrl = (destination, route) => {
            assert.ok(destination, 'Missing rendered ' + route + ' destination');
            const url = new URL(destination);
            assert.equal(url.origin, nativeOrigin, 'Unexpected origin for the rendered ' + route + ' destination');
            return url.href;
        };
        const searchUrl = nativeUrl(rendered.search, 'search');
        const checkUrl = nativeUrl(rendered.check, 'check');
        const orderUrl = nativeUrl(rendered.order, 'order');
        const removeUrl = nativeUrl(rendered.remove, 'remove');
        const supportUrl = nativeUrl(support, 'support');
        const searchSubmission = name => {
            const url = new URL(searchUrl);
            url.search = new URLSearchParams({name}).toString();
            return url.href;
        };
        const pages = new Map([
            [localUrl('/'), 'search'],
            [localUrl('/domains?status=inactive'), 'index'],
            [localUrl('/replace'), 'replace'],
            [localUrl('/taken'), 'taken'],
            [localUrl('/checkout'), 'checkout'],
            [localUrl('/checkout-us'), 'checkout-us'],
            [localUrl('/transfer'), 'transfer'],
            [localUrl('/dns'), 'dns'],
            [localUrl('/transfer-quote'), 'transfer-quote'],
            [localUrl('/transfer-refused'), 'transfer-refused'],
            [searchSubmission('example.invalid'), 'refused'],
            [searchSubmission('example.net'), 'changed'],
        ]);
        const refusals = [];
        let retryCount = 0, suggestionFailures = 0, expired = false, unsure = false;
        const failures = {}, inCart = new Set(), adds = [];
        let answerAdd = null, nothingLeft = false, transfersOwn = false, oneLeft = false;
        const dnsTypes = JSON.parse(readFileSync(join(fixture, 'dns-types.json'))), dnsPosts = [];
        const dnsForm = {...JSON.parse(readFileSync(join(fixture, 'dns-form.json'))), ...dnsTypes};
        let finishRead, reads = 0;
        let failDns = false, answerDns, dnsAnswer = new Promise(resolve => { answerDns = resolve; });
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
                if (url.href === localUrl('/domains/1/dns?check=1')) {
                    reads++;
                    const result = await new Promise(resolve => { finishRead = resolve; });
                    if (result === 'failure') return route.abort();
                    return route.fulfill({contentType: 'text/html; charset=utf-8', body: dnsForm.updated});
                }
                if (url.pathname.startsWith('/dns-form/')) return route.fulfill({contentType: 'text/html; charset=utf-8', body: dnsForm[url.pathname.slice(10)]});
                const result = pages.get(url.href);
                if (url.href === localUrl('/cart')) return route.fulfill({contentType: 'text/html', body: 'Cart'});
                if (result) return route.fulfill({contentType: 'text/html; charset=utf-8', body: readFileSync(join(fixture, result + '.html'))});
            }
            if (method === 'POST' && url.href === removeUrl) {
                inCart.delete(new URLSearchParams(request.postData()).get('domain'));
                return route.fulfill({json: {removed: true}});
            }
            if (method === 'POST' && url.href === orderUrl) {
                if (request.headers().accept !== 'application/json') return route.fulfill({status: 204});
                const domain = new URLSearchParams(request.postData()).get('domain'), refused = domain === 'retry.test';
                adds.push(await fields(request));
                if (answerAdd) await answerAdd;
                if (!refused) inCart.add(domain);
                return route.fulfill({json: {added: !refused, to: refused ? searchSubmission('example.invalid') : localUrl('/cart')}});
            }
            if (method === 'POST' && url.href === localUrl('/domains/1/dns')) {
                const posted = new URLSearchParams(request.postData());
                dnsPosts.push([posted.get('shown'), posted.get('record[type]')]);
                // The page can finish loading while the request is on its way.
                if (failDns) { failDns = false; await page.evaluate(() => dispatchEvent(new Event('pageshow'))); return route.abort(); }
                await dnsAnswer;
                return route.fulfill({contentType: 'text/html; charset=utf-8', body: dnsTypes[posted.get('record[type]')]});
            }
            if (method !== 'POST' || url.href !== checkUrl) return refuse('Unexpected method or destination');
            // One request answers every row of a search; an expired session refuses the whole request.
            const {names, replace, mode} = request.postDataJSON();
            if (expired && names.some(row => row.domain === 'retry.test')) return route.fulfill({status: 419});
            return route.fulfill({json: {rows: names.map(({domain, tile}) => {
                if (failures[domain] > 0 && failures[domain]--) return {status: 'error', message: 'Couldn’t check this name.'};
                if (domain === 'example.net' && !tile && retryCount++ < 2) return {status: 'error', message: 'Couldn’t check this name.'};
                if (domain === 'retry.test' && suggestionFailures++ < 4) return {status: 'error', message: 'Couldn’t check this name.'};
                if (mode === 'transfer' && unsure) { unsure = false; return answers['transfer-unsure:' + domain]; }
                if (inCart.has(domain)) return answers['cart:' + domain];
                if (transfersOwn && domain === 'example.net') return answers['own:' + domain];
                if (oneLeft && domain === 'example.org') return answers['tile:' + domain];
                if (nothingLeft && domain !== 'taken.test') return answers['gone:' + domain];
                if (names.some(row => row.domain === 'taken.test')) return answers['taken:' + domain];
                const answer = answers[(mode === 'transfer' ? 'transfer:' : replace === '41' ? 'replace:' : tile ? 'tile:' : '') + domain];
                assert.ok(answer, 'Lookup asks for a rendered name: ' + domain);
                return typeof answer === 'string' ? {status: 'available', html: answer} : answer;
            })}});
        });
        await page.goto(localUrl('/domains?status=inactive'));
        await page.evaluate(async () => { await document.fonts.ready; });
        const visible = await page.locator('nav a[aria-current="true"][href*="status=inactive"]').evaluate(tab => {
            const strip = tab.parentElement.getBoundingClientRect(), selected = tab.getBoundingClientRect();
            return selected.left >= strip.left - 1 && selected.right <= strip.right + 1 && window.scrollX === 0 && window.scrollY === 0;
        });
        assert.ok(visible, 'The whole selected tab is visible on direct entry without scrolling the page');
        await page.goto(localUrl('/'));
        const search = page.getByRole('search');
        const name = search.getByRole('textbox');
        const asks = (request, domain, tile) => request.method() === 'POST' && request.url() === checkUrl
            && request.postDataJSON().names.some(row => row.domain === domain && Boolean(row.tile) === tile);
        const fields = async submitted => {
            const posted = new URLSearchParams((await submitted).postData());
            return [posted.get('domain'), posted.get('term'), posted.get('quoted_total')];
        };
        // The page asks once more by itself before it offers Retry, which then asks for every name without an answer.
        await page.locator('[data-register-failed]').waitFor();
        assert.equal(await page.locator('[data-register-results]').getByRole('button', {name: 'Retry'}).count(), 0, 'No Retry while the page asks by itself');
        await page.getByRole('button', {name: 'Retry example.net'}).waitFor();
        const retried = page.waitForRequest(request => asks(request, 'example.net', false));
        await page.getByRole('button', {name: 'Retry example.net'}).click();
        await retried;
        const typed = page.locator('[data-register-found]').getByRole('listitem');
        const money = async node => ((await node.innerText()).match(/[+−]?\$[\d,.]+|\d+%/g) ?? []).sort();
        const option = years => typed.locator('option[value="' + years + '"]');
        assert.deepEqual(await money(option(1)), ['$12.00', '14%'], 'The first year shows its saving in the menu');
        assert.deepEqual(await money(option(3)), ['$40.00'], 'Only the first year is on sale');
        await typed.getByRole('combobox').selectOption('3');
        const quoteId = await typed.getByRole('combobox').getAttribute('aria-describedby');
        assert.deepEqual(await money(typed.locator('[id="' + quoteId + '"]')), ['$14.00', '$40.00'], 'The total shows with the renewal price, and the saving on 1 year only');
        let submitted = page.waitForRequest(request => request.method() === 'POST' && request.url() === orderUrl);
        await typed.getByRole('button', {name: 'Add to cart, example.net'}).click();
        assert.deepEqual(await fields(submitted), ['example.net', '3', '4000'], 'The chosen term and its total are posted');
        // The search stays open: the card has the focus, says it is in the cart, and keeps what three years cost.
        await typed.and(page.locator(':focus')).getByRole('link', {name: 'Go to cart'}).waitFor();
        assert.deepEqual(await money(typed), ['$14.00', '$40.00'], 'The name in the cart keeps its price');
        assert.match(await page.locator('#domains-live').innerText(), /example\.net.*cart/, 'The change is announced');

        // A suggestion that is available has a card. A registered one can't be added and links to its transfer. A failed check leaves the grid.
        const tiles = page.getByRole('list', {name: 'Other TLDs'});
        const shownTiles = () => tiles.locator('[data-register-tile]:not([hidden])').evaluateAll(rows => rows.map(row => row.dataset.domain));
        await page.waitForFunction(() => !document.querySelector('[data-register-tile][data-state="idle"]'));
        assert.deepEqual(await shownTiles(), ['example.org'], 'Only a name to buy has a card');
        assert.equal(await page.getByRole('button', {name: 'example.example'}).count(), 0, 'A registered name can’t be added');
        assert.ok(await page.locator('[data-registered]').isHidden(), 'The transfer line waits until every name has its answer');
        // A failed check is not a taken name: the page offers Retry, which checks the same name again.
        const recheck = page.waitForRequest(request => asks(request, 'retry.test', true));
        await page.locator('[data-register-failed]').getByRole('button', {name: 'Retry', exact: true}).click();
        await recheck;
        await tiles.getByRole('button', {name: 'Add to cart, retry.test'}).waitFor();
        assert.deepEqual(await shownTiles(), ['example.org', 'retry.test'], 'A retried suggestion takes its place once available');
        const transferLink = new URL(await page.locator('[data-registered]').getByRole('link').getAttribute('href'));
        assert.deepEqual([transferLink.pathname, ...transferLink.searchParams.values()], ['/domains/transfer', 'example', 'example'], 'A registered name leads to its transfer');
        await tiles.getByRole('combobox', {name: 'Years for example.org'}).selectOption('3');
        submitted = page.waitForRequest(request => request.method() === 'POST' && request.url() === orderUrl);
        await tiles.getByRole('button', {name: 'Add to cart, example.org'}).click();
        assert.deepEqual(await fields(submitted), ['example.org', '3', '4000'], 'shop.other-years: A suggestion adds the chosen term at its shown total');

        await tiles.locator('[data-domain="example.org"][data-state="in_cart"]:focus').waitFor();
        assert.deepEqual(await shownTiles(), ['example.org', 'retry.test'], 'An added suggestion keeps its place');
        // Remove takes that name out again and leaves the other one in the cart.
        await tiles.getByRole('button', {name: 'Remove example.org from the cart'}).click();
        await tiles.getByRole('button', {name: 'Add to cart, example.org'}).waitFor();
        assert.deepEqual([[...inCart], await typed.getAttribute('data-state')], [['example.net'], 'in_cart'], 'Only the removed name left the cart');
        await typed.getByRole('button', {name: 'Remove example.net from the cart'}).click();
        await typed.getByRole('button', {name: 'Add to cart, example.net'}).waitFor();
        assert.deepEqual([...inCart], [], 'shop.remove: The large card takes its name out too');
        // A refused name opens the page that says why.
        const refusedPage = page.waitForURL(searchSubmission('example.invalid'));
        await tiles.getByRole('button', {name: 'Add to cart, retry.test'}).click();
        await refusedPage;
        inCart.clear();
        await page.goto(localUrl('/'));
        // Two names pressed at once go one after the other: a new guest has no cart to share before the first answer.
        let release;
        answerAdd = new Promise(resolve => { release = resolve; });
        adds.length = 0;
        await tiles.getByRole('button', {name: 'Add to cart, example.org'}).click();
        await typed.getByRole('button', {name: 'Add to cart, example.net'}).click();
        await typed.locator('[aria-disabled="true"]').waitFor();
        await typed.getByRole('combobox').selectOption('3');
        assert.deepEqual(adds, [['example.org', '1', '1200']], 'The second add waits for the first answer');
        release(); answerAdd = null;
        await typed.and(page.locator('[data-state="in_cart"]')).waitFor();
        assert.deepEqual(adds[1], ['example.net', '1', '1200'], 'A waiting add keeps the years and price it was pressed with');
        assert.equal(await tiles.locator('[data-domain="example.org"]').getAttribute('data-state'), 'in_cart', 'shop.keep-searching: Both names are in the cart');
        // The name went in but its row can't be read: the cart says so, not the search.
        inCart.clear();
        await page.goto(localUrl('/'));
        await tiles.getByRole('button', {name: 'Add to cart, example.org'}).waitFor();
        failures['example.org'] = 1;
        const cartPage = page.waitForURL(localUrl('/cart'));
        await tiles.getByRole('button', {name: 'Add to cart, example.org'}).click();
        await cartPage;
        inCart.clear();
        await page.goto(localUrl('/'));

        // One message under the field replaces both the browser's bubble and an error the server left there.
        const explained = async (field, text) => {
            await field.evaluate(el => {
                const left = document.createElement('p'); left.id = 'left-error'; left.textContent = 'Left by the server'; el.after(left);
                el.setAttribute('aria-describedby', left.id);
                el.addEventListener('invalid', event => setTimeout(() => { el.dataset.bubble = String(!event.defaultPrevented); }), {once: true});
            });
            for (let press = 0; press < 2; press++) await search.getByRole('button', {name: 'Search'}).click();
            await search.locator('[data-bubble="false"]').waitFor();
            assert.deepEqual(await field.evaluate(el => [document.activeElement === el, el.getAttribute('aria-invalid')]), [true, 'true']);
            assert.equal(await page.getByText('Left by the server').count(), 0);
            const error = page.locator('[id="' + await field.getAttribute('aria-describedby') + '"]');
            assert.equal(await error.count(), 1);
            assert.equal(await error.isVisible(), true);
            assert.match(await error.innerText(), text);
            await field.evaluate(el => { delete el.dataset.bubble; });
        };
        await name.fill('');
        await explained(name, /^Enter a domain name\.$/);
        await name.fill('example.net');
        await search.evaluate(form => form.insertAdjacentHTML('afterbegin', '<input id="key-tag" type="number" min="0" max="65535">'));
        for (const [value, text] of [['65536', /65535/], ['1.5', /1 and 2/], ['1e', /number/]]) {
            await page.locator('#key-tag').fill('');
            await page.locator('#key-tag').pressSequentially(value);
            await explained(page.locator('#key-tag'), text);
        }
        await page.locator('#key-tag').evaluate(el => { document.getElementById(el.getAttribute('aria-describedby')).remove(); el.remove(); });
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
        const term = page.getByRole('combobox', {name: 'Years for example.net'});
        const replaceNet = page.getByRole('button', {name: 'Replace example.com with example.net'});
        const replaceOrg = page.getByRole('button', {name: 'Replace example.com with example.org'});
        await replaceNet.waitFor();
        const price = page.locator('[id="' + await term.getAttribute('aria-describedby') + '"]');
        assert.deepEqual(await money(price), ['$1.99', '$14.00', '82%']);
        await term.selectOption('3');
        assert.deepEqual(await money(price), ['$14.00', '$23.97']);
        submitted = page.waitForRequest(request => request.method() === 'POST' && request.url() === orderUrl);
        await replaceNet.click();
        assert.deepEqual(await fields(submitted), ['example.net', '3', '2397'], 'shop.replace-other-years: The new registration uses the displayed quote');
        assert.equal(new URLSearchParams((await submitted).postData()).get('replace'), '41', 'Replacement retains its cart line');
        submitted = page.waitForRequest(request => request.method() === 'POST' && request.url() === orderUrl);
        await replaceOrg.click();
        assert.deepEqual(await fields(submitted), ['example.org', '1', '1200'], 'A suggested name replaces at its shown total');
        assert.equal(new URLSearchParams((await submitted).postData()).get('replace'), '41', 'A suggestion retains the cart line too');
        // Back shows this page as it was left, with the old line's name on every button.
        const redrawn = page.waitForRequest(request => request.isNavigationRequest() && request.url() === localUrl('/replace'));
        await page.evaluate(() => dispatchEvent(new PageTransitionEvent('pageshow', {persisted: true})));
        await redrawn;
        await page.waitForLoadState();
        await replaceNet.waitFor();

        // A taken name gives its card to the name offered for it.
        await page.goto(localUrl('/taken'));
        const card = page.locator('[data-register-found]');
        await card.getByRole('button', {name: 'Add example.org'}).waitFor();
        assert.deepEqual(await card.getByRole('listitem').evaluateAll(rows => rows.map(row => row.dataset.domain)), ['example.net', 'example.org']);
        assert.equal(await tiles.getByRole('button').count(), 0, 'The offered name leaves the suggestions');
        // With nothing to buy, the typed name's card leads back to the field, where typing replaces the name.
        nothingLeft = true;
        const alsoTaken = card.locator('[data-register-other]').filter({hasText: '.org'}).filter({hasText: '.test'});
        await page.goto(localUrl('/taken'));
        await alsoTaken.waitFor();
        assert.equal(await tiles.count(), 0, 'Nothing is offered under other TLDs');
        // The typed name's TLD takes no transfers here, so the other registered name keeps its link.
        const transfers = () => page.getByRole('link', {name: /^Transfer it/}).evaluateAll(links => links.filter(link => link.checkVisibility()).map(link => new URL(link.href).searchParams.get('tld')));
        // A card that is redrawn while it is read counts as empty, so read again before giving up.
        const transfersAre = async (expected, reason) => {
            let seen = await transfers();
            for (let end = Date.now() + 5000; String(seen) !== String(expected) && Date.now() < end; seen = await transfers()) await page.waitForTimeout(50);
            assert.deepEqual(seen, expected, reason);
        };
        await transfersAre(['test'], 'transfer.from-taken: A registered name lost the only transfer link');
        // A card that offers its own transfer stands alone, until there is something to buy.
        transfersOwn = true;
        await page.goto(localUrl('/taken'));
        await alsoTaken.waitFor();
        await transfersAre(['net'], 'The card holds the one transfer that was asked for');
        oneLeft = true;
        await page.goto(localUrl('/taken'));
        await tiles.getByRole('button', {name: 'Add to cart, example.org'}).waitFor();
        await transfersAre(['net', 'test'], 'transfer.from-taken: Something to buy took the other transfer link away');
        transfersOwn = oneLeft = false;
        await page.goto(localUrl('/taken'));
        await alsoTaken.waitFor();
        await name.fill('example');
        await card.getByRole('link', {name: 'Try another name'}).click();
        await page.keyboard.type('next');
        assert.equal(await name.inputValue(), 'next', 'shop.another-name: The next name replaces the last one');
        nothingLeft = false;

        expired = true;
        await page.goto(localUrl('/'));
        await page.locator('[data-register-found] [data-state="error"]').waitFor();
        assert.equal(await page.locator('[data-register-results]').getByRole('button', {name: 'Retry'}).count(), 0);
        assert.ok(await page.locator('[data-register-failed]').isHidden(), 'The page says it once');
        unsure = true;
        const transferChecks = [];
        page.on('request', request => { if (request.method() === 'POST' && request.postData()?.includes('"mode":"transfer"')) transferChecks.push(request.postDataJSON().kept ?? 0); });
        await page.goto(localUrl('/transfer'));
        const transfer = page.getByRole('button', {name: 'Transfer example.com to us'});
        // A transfer nobody could confirm is asked again by its own Retry.
        await page.getByRole('button', {name: 'Retry example.com'}).click();
        await transfer.waitFor();
        await page.reload();
        await transfer.waitFor();
        assert.deepEqual(transferChecks, [1, 0, 0], 'Only the page a search opened uses the kept answer; Retry and a reload ask live');
        await name.fill('example.net');
        assert.equal(await transfer.isVisible(), false, 'An edited name cannot submit the previous transfer');
        await name.fill('example.com');
        assert.deepEqual(await money(page.locator('body')), ['$11.00'], 'The checked transfer has one price');
        submitted = page.waitForRequest(request => request.method() === 'POST' && request.url() === orderUrl);
        await transfer.click();
        assert.deepEqual(await fields(submitted), ['example.com', '1', '1100'], 'Returning to a checked name keeps its original term and price');
        await page.goto(localUrl('/checkout'));
        const errors = [];
        page.on('pageerror', error => errors.push(error.message));
        const startContact = async () => {
            await page.addScriptTag({type: 'module', content: `
                import {Alpine} from '/livewire.js';
                window.contactCalls = [];
                Alpine.magic('wire', () => ({checkout: payload => {
                    window.contactCalls.push(payload);
                    if (window.refusePhone) {
                        const field = document.getElementById('order-contact-phone');
                        const message = document.createElement('p');
                        message.id = field.id + '-error';
                        message.textContent = 'Check the area code.';
                        field.after(message);
                        field.setAttribute('aria-invalid', 'true');
                        field.setAttribute('aria-describedby', field.id + '-code ' + message.id);
                    }
                    if (window.holdCheckout) return new Promise(resolve => { window.releaseCheckout = resolve; });
                }}));
                Alpine.start();
            `});
            await page.waitForFunction(() => Array.isArray(window.contactCalls));
        };
        await startContact();
        const change = page.getByRole('button', {name: 'Change domain contact details'});
        const cancel = page.getByRole('button', {name: 'Cancel changes to domain contact details'});
        const country = page.getByLabel('Country', {exact: true});
        const state = page.getByLabel('State or province');
        const street = page.getByLabel('Street address');
        const phone = page.getByLabel('Phone', {exact: true});
        const save = page.getByRole('checkbox', {name: /save this address and phone/});
        const submit = () => page.locator('#domains-checkout-contact').evaluate(form => form.requestSubmit());
        const calls = () => page.evaluate(() => window.contactCalls);
        const focused = field => field.evaluate(el => el === document.activeElement);
        const hasError = field => field.evaluate(el => el.getAttribute('aria-invalid') === 'true'
            && (el.getAttribute('aria-describedby') || '').split(' ').some(id => id.endsWith('-error') && document.getElementById(id)?.textContent));
        await change.click();
        await street.fill('42 Order Street');
        const phoneCode = page.locator('#order-contact-phone-code');
        await phone.fill('12065550100');
        assert.deepEqual([await phoneCode.isVisible(), await phone.inputValue()], [false, '1 206 555 0100'],
            'A pasted calling code appears once and stays outside the area code');
        await phone.fill('');
        await phone.pressSequentially('12065550100');
        assert.deepEqual([await phoneCode.isVisible(), await phone.inputValue()], [false, '1 206 555 0100'],
            'Typing the same digits groups them like paste');
        await phone.press('9');
        await phone.blur();
        assert.equal(await hasError(phone), true, 'An extra digit gets guidance without submitting');
        assert.equal((await phone.inputValue()).replace(/\D/g, ''), '120655501009', 'No digit is silently discarded');
        // The browser's own check says what the server says about the text. Only the server knows other countries' numbers.
        const notNumber = await page.evaluate(() => window.domainsPhone.hint('call me', 'GB'));
        for (const {typed, country, number, text} of phones) {
            const hint = await page.evaluate(([typed, country]) => window.domainsPhone.hint(typed, country), [typed, country]);
            if (number !== null) assert.equal(hint, undefined, typed);
            else assert(hint, typed);
            if (number === null) assert.equal(hint === notNumber, text, typed);
        }
        await phone.fill('00442079460958');
        await phone.blur();
        assert.deepEqual([await phoneCode.isVisible(), await hasError(phone)], [false, false], 'An international prefix replaces the inferred one');
        await phone.fill('\u00a0+44 20 7946 0958');
        assert.equal(await phoneCode.isVisible(), false, 'A copied space before the plus sign keeps the inferred prefix hidden');
        await phone.fill('206 555');
        assert.equal(await phoneCode.textContent(), '+1', 'Local input gets the calling code back');
        await phone.blur();
        assert.equal(await hasError(phone), true, 'A short local phone gets inline guidance before checkout');
        await phone.fill('200 555 0192');
        await page.evaluate(() => { window.refusePhone = true; });
        assert.equal((await calls()).length, 0, 'Editing alone places no order');
        await submit();
        let [order] = await calls();
        assert.ok(order, 'Place order submits the edited contact directly');
        assert.deepEqual([order.contact.address1, order.contact.phone, order.save_account],
            ['42 Order Street', '200 555 0192', false], 'Checkout receives the current address and phone without changing the account');
        await page.waitForFunction(() => document.activeElement?.matches('#order-contact-phone'));
        assert.deepEqual([await street.inputValue(), await phone.inputValue(), await hasError(phone)],
            [order.contact.address1, order.contact.phone, true], 'A refusal keeps the order edits and explains the phone error');
        await page.evaluate(() => { window.refusePhone = false; });
        await save.check();
        await country.selectOption('BB');
        await phone.fill('4300100');
        await phone.blur();
        assert.equal(await hasError(phone), false, 'Barbados also uses +1 and accepts a seven-digit local number');
        await country.selectOption('CA');
        assert.equal(await state.evaluate(el => el.required), true, 'Canada requires a province for Enom');
        await state.fill('');
        await state.blur();
        assert.equal(await hasError(state), true, 'A missing province gets inline guidance on blur');
        await submit();
        await page.waitForFunction(() => document.activeElement?.matches('#order-contact-state_province'));
        assert.equal(await focused(state), true, 'Place order focuses the first invalid field');
        assert.equal((await calls()).length, 1, 'A required field blocks checkout');
        await country.selectOption('GB');
        assert.equal(await state.evaluate(el => el.required), false, 'The United Kingdom has an optional state for Enom');
        assert.equal(await hasError(state), false, 'Changing country clears the old province error');
        await cancel.click();
        await page.waitForFunction(() => document.activeElement?.matches('#domains-checkout-contact [x-ref="change"]'));
        await submit();
        [, order] = await calls();
        assert.deepEqual([order.contact.address1, order.contact.phone, order.save_account],
            ['1 Synthetic Street', '+1 206-555-0100', false], 'Cancel restores the saved contact and drops account consent');
        // A refusal during checkout must reveal the affected field, even from the compact account summary.
        await page.evaluate(() => { window.refusePhone = true; });
        await submit();
        await page.waitForFunction(() => document.activeElement?.matches('#order-contact-phone'));
        assert.equal(await hasError(phone), true);
        await phone.fill('206 555 0101');
        assert.equal(await hasError(phone), false, 'Editing clears the checkout refusal');
        assert.equal(await phone.getAttribute('aria-describedby'), 'order-contact-phone-code', 'Calling code stays associated');
        await save.check();
        await page.evaluate(() => { window.refusePhone = false; window.holdCheckout = true; });
        await submit();
        await page.waitForFunction(() => window.releaseCheckout);
        await submit();
        assert.equal((await calls()).length, 4, 'An order in progress cannot be sent twice');
        assert.equal(await street.isDisabled(), true, 'Contact stays fixed during checkout');
        order = (await calls()).at(-1);
        assert.deepEqual([order.contact.phone, order.save_account], ['206 555 0101', true], 'Explicit account consent goes with the corrected order');
        await page.evaluate(() => window.releaseCheckout());
        await page.goto(localUrl('/checkout-us'));
        await startContact();
        const category = page.locator('[data-us] select[name$="[category]"]');
        const purpose = page.locator('[data-us] select[name$="[purpose]"]');
        const foreign = page.locator('[data-us] [data-country]');
        await submit();
        assert.ok(await focused(category) && await hasError(category), 'A missing .us connection is focused and explained');
        await change.click();
        await page.waitForFunction(() => document.activeElement?.matches('#order-contact-first_name'));
        await cancel.click();
        await page.waitForFunction(() => document.activeElement?.matches('#domains-checkout-contact [x-ref="change"]'));
        await category.selectOption('C32');
        await foreign.waitFor();
        await purpose.selectOption('P1');
        await submit();
        assert.equal(await hasError(foreign), true, 'A foreign organization needs its country');
        assert.equal(await focused(foreign), true, 'The registration country gets focus');
        assert.equal((await calls()).length, 0, 'Registry requirements block checkout');
        await foreign.selectOption('GB');
        await submit();
        await category.selectOption('C11');
        await submit();
        assert.deepEqual((await calls()).map(payload => Object.values(payload.us)[0]), [
            {category: 'C32', purpose: 'P1', country: 'GB'}, {category: 'C11', purpose: 'P1'},
        ], 'Only an active .us country goes in the order');
        assert.deepEqual(errors, []);
        console.log('Order contact guidance, Cancel, consent and checkout payload passed.');

        if (width === 390) {
            // The DNS records page puts the focus where the work is: the first field of an opened form, the first wrong field of a refused one, and the changed row after a save.
            const focused = () => page.evaluate(() => { const at = document.activeElement; return at.getAttribute('name') ?? [at.closest('[data-domains-key]')?.dataset.domainsKey, at.tagName]; });
            // The same background result refreshes a list but never replaces a draft or its original digest.
            for (const state of ['checking', 'editing', 'failure']) {
                const waiting = page.waitForRequest(localUrl('/domains/1/dns?check=1'));
                await page.goto(localUrl('/dns-form/' + (state === 'checking' ? 'checking' : 'editing')));
                await waiting;
                const field = page.locator('[name="record[value]"]');
                if (state === 'checking') await page.getByText('v=spf1 -all', {exact:true}).waitFor();
                else await field.fill('draft text');
                finishRead(state);
                if (state === 'checking') {
                    await page.getByText('v=spf1 mx -all', {exact:true}).waitFor();
                    continue;
                }
                if (state === 'failure') {
                    await page.locator('[data-dns-failure]').waitFor();
                    assert.equal(await page.locator('[data-dns-record] button[name=do]').getAttribute('value'), 'check');
                } else {
                    await page.locator('[data-dns-changed]').waitFor();
                    assert.ok((await page.locator('[data-dns-comparison]').innerText()).includes('v=spf1 mx -all'));
                }
                assert.equal(await page.locator('[data-dns-read] a').count(), 0);
                assert.equal(await focused(), 'record[value]');
                assert.equal(await field.inputValue(), 'draft text');
                assert.equal(await page.locator('[data-dns-record] input[name="key"]').first().inputValue(), 'made');
                assert.equal(await page.locator('[data-dns-record] input[name="digest"]').first().inputValue(), 'old');
            }
            assert.equal(reads, 3, 'One check for each page');
            await page.goto(localUrl('/dns-form/open#record'));
            assert.equal(await focused(), 'record[name]', 'An opened record form starts in its first field');
            // Someone who has moved on while the page was still loading keeps their place.
            await page.locator('[name="record[value]"]').focus();
            await page.evaluate(() => dispatchEvent(new Event('load')));
            assert.equal(await focused(), 'record[value]', 'A focus someone placed stays');
            await page.goto(localUrl('/dns-form/refused'));
            assert.equal(await focused(), 'record[value]', 'A refused record form starts in its first wrong field');
            await page.goto(localUrl('/dns-form/sent?sent=7'));
            assert.deepEqual(await focused(), ['made', 'DIV'], 'A saved record has the focus on its row');
            // The line under Name follows the typing, and reads it as the server does at the save.
            let shown;
            for (const [{type, ...typed}, name] of dnsForm.names) {
                if (type !== shown) await page.goto(localUrl('/dns-form/' + (shown = type)));
                for (const [field, text] of Object.entries(typed)) await page.locator(`[name="record[${field}]"]`).fill(text);
                assert.equal(await page.locator('[data-dns-name]').textContent(), name, 'The whole name for ' + JSON.stringify(typed));
            }
            console.log('The DNS record form moves the focus and shows the whole name.');
            // A new DNS record type is on its way: a second choice would save the form if its type is the shown one, so the form takes nothing.
            await page.goto(localUrl('/dns'));
            const type = page.locator('[name="record[type]"]');
            await type.focus();
            await Promise.all([page.waitForRequest(localUrl('/domains/1/dns')), page.keyboard.press('ArrowDown')]);
            await page.evaluate(() => new Promise(done => requestAnimationFrame(() => requestAnimationFrame(done))));
            await page.keyboard.press('ArrowUp');
            await page.keyboard.press('Enter');
            answerDns();
            await page.locator('[name="record[service]"]').waitFor();
            assert.deepEqual([await type.inputValue(), dnsPosts], ['SRV', [['A', 'SRV']]], 'Two quick type changes save nothing');
            await page.waitForFunction(() => document.activeElement?.matches('[name="record[type]"]'));
            await page.keyboard.press('ArrowUp');
            await page.locator('[name="record[service]"]').waitFor({state: 'detached'});
            assert.deepEqual([await type.inputValue(), dnsPosts.at(-1)], ['A', ['SRV', 'A']], 'The new form takes the next type');
            // A failed request submits the form instead. Back then shows the first fields, so choosing their type asks for nothing.
            failDns = true;
            await type.focus();
            await Promise.all([page.waitForURL(localUrl('/domains/1/dns')), page.keyboard.press('ArrowDown')]);
            assert.deepEqual(dnsPosts.slice(-2), [['A', 'SRV'], ['A', 'SRV']], 'The submitted form asks for the chosen type');
            await page.goBack();
            const sent = dnsPosts.length;
            const restored = await type.inputValue();
            await type.selectOption('A');
            await page.evaluate(() => new Promise(done => requestAnimationFrame(() => requestAnimationFrame(done))));
            assert.deepEqual([restored, dnsPosts.length], ['A', sent], 'Choosing the shown type after Back saves nothing');
            console.log('A DNS record type change waits for its fields.');
        }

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
        await Promise.all([390].map(checkViewport));
    } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exit(1); });
''', temporary, str(fixture)], cwd=ROOT, check=True, timeout=60)


if __name__ == '__main__':
    main()
