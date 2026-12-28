// MIT, Copyright (c) 2026 Autonomic Engineering.
// Run the rendered search script over result rows and read what the live region announces.
const assert = require('node:assert/strict');
const vm = require('node:vm');
const {readFileSync} = require('node:fs');
const {script} = JSON.parse(readFileSync(0, 'utf8'));
const element = tag => ({tag, children: [], dataset: {},
    get textContent() { return this.children.map(child => typeof child === 'string' ? child : child.textContent).join(''); },
    set textContent(text) { this.replaceChildren(String(text)); },
    replaceChildren(...children) { this.children = children; },
    append(...children) { this.children.push(...children); }});
// Text assignment removes old nodes; replacement and appended strings contribute to the same text.
const today = 'Synthetic limit message';
const probe = element('p'); const anchor = element('a'); anchor.textContent = 'link';
probe.textContent = 'Start'; probe.append(' ', anchor); assert.equal(probe.textContent, 'Start link');
probe.replaceChildren(anchor, '!'); assert.equal(probe.textContent, 'link!');
probe.textContent = 'Reset'; assert.deepEqual(probe.children, ['Reset']);
const makeRow = state => {
    const parts = new Map();
    // As the server draws it, a name without an answer has a Retry.
    if (['busy', 'error'].includes(state)) { const action = element(); action.append(element('button')); parts.set('.domains-result__action', action); }
    return {
        dataset: {state, domain: 'example.com'},
        classList: {contains: () => false, toggle() {}},
        setAttribute() {}, removeAttribute() {},
        querySelector(selector) { if (!parts.has(selector)) parts.set(selector, element()); return parts.get(selector); },
    };
};
// $answers: what each request returns for its rows, one list a request. Without it every request gets the states.
async function run(states, {failure, instead = false, answers = [states]} = {}) {
    const live = {dataset: {}, textContent: ''};
    const waits = [], said = [];
    const rows = states.map(() => makeRow('idle'));
    rows.forEach((row, index) => { row.replaceWith = next => { rows[index] = next; }; });
    const list = {
        dataset: {domainsResults: '/check', requestKey: 'key', supportUrl: 'https://support.example.test/help', ...(instead ? {instead: '1'} : {})},
        parentElement: {querySelector: () => ({dataset: {registerNone: 'example isn’t available in .com.'}})},
        addEventListener() {},
        querySelector: () => rows.find(row => row.dataset.busy) ?? null,
        querySelectorAll: selector => selector === '[data-domains-result]' ? rows
            : selector === '[data-state="idle"]' ? rows.filter(row => row.dataset.state === 'idle') : [],
    };
    const document = {
        addEventListener() {},
        getElementById: id => id === 'domains-live' ? live : null,
        querySelector: () => null,
        querySelectorAll: selector => selector === '[data-domains-results]' ? [list] : [],
        createElement: tag => tag === 'template' ? ({content: {}, set innerHTML(state) { this.content.firstElementChild = makeRow(state); }}) : element(tag),
    };
    const bodies = [];
    const fetch = async (url, options) => {
        assert.equal(url, '/check'); assert.equal(options.method, 'POST');
        bodies.push(JSON.parse(options.body));
        if (failure === 'rejected') throw new Error('Synthetic request failure');
        return {ok: ![503, 429, 419].includes(failure), status: typeof failure === 'number' ? failure : 200,
            json: async () => {
                if (failure === 'malformed') throw new SyntaxError('Synthetic JSON failure');
                if (failure === 429) return {status: 'busy', message: 'Too many searches. Wait a minute, then retry.'};
                if (failure === 'day') return {rows: [{status: 'busy', html: 'busy', ended: true, message: today}]};
                // One registrar account is out of calls, the other is only busy.
                if (failure === 'one account') return {rows: bodies.length === 1 ? [{status: 'busy', html: 'busy', ended: true, message: today}, {status: 'busy', html: 'busy'}] : [{status: 'available', html: 'available'}]};
                // One name fails, a second stays busy; the visitor's own checks are used up when the second is asked again.
                if (failure === 'visitor later' && bodies.length < 3) return {rows: [{status: 'error', html: 'error'}, {status: 'busy', html: 'busy'}]};
                if (failure === 'visitor in a batch') return {rows: [{status: 'busy', html: 'busy'}, {status: 'error', ended: true, message: today}]};
                if (failure === 'visitor' || failure === 'visitor later') return {rows: [{status: 'error', ended: true, message: today}]};
                return {rows: failure === 'missing html' ? [{}] : answers[Math.min(bodies.length, answers.length) - 1].map(html => ({html, status: html}))};
            }};
    };
    const timers = [];
    vm.runInNewContext(script, {document, addEventListener() {}, fetch, window: {}, navigator: {}, console,
        setTimeout: (work, wait) => { waits.push(wait / 1000); timers.push(work); }});
    await new Promise(resolve => setImmediate(resolve));
    // The page's own waits pass at once; what it says while it waits is kept.
    while (timers.length) { said.push(live.textContent); timers.shift()(); await new Promise(resolve => setImmediate(resolve)); }
    return {text: live.textContent, rows, bodies, waits, said};
}
async function announce(states) { return (await run(states)).text; }
(async () => {
    const none = 'example isn’t available in .com.';
    for (const states of [['in_cart'], ['in_cart', 'taken']]) {
        const text = await announce(states);
        assert.ok(!text.includes(none), `${states}: a name in the cart reads as unavailable: ${text}`);
        assert.match(text, /cart/i, `${states}: says the name is in the cart`);
    }
    assert.match(await announce(['taken']), new RegExp(none), 'Taken names still read as unavailable');
    assert.match(await announce(['available', 'in_cart']), /^1 of 2 names are available/, 'Available names still count');
    for (const failure of ['rejected', 503, 'malformed', 'missing html', 429, 419]) {
        const {rows} = await run(['idle'], {failure}); const row = rows[0];
        assert.equal(row.dataset.state, 'error');
        assert.equal(row.dataset.busy, undefined, 'Failure releases the busy marker');
        const note = row.querySelector('.domains-result__note');
        const expected = failure === 429 ? 'Too many searches. Wait a minute, then retry.'
            : failure === 419 ? 'This page expired. Reload to try again.'
            : 'We couldn’t check this name right now. Retry in a minute.';
        assert.equal(note.textContent, expected + ([429, 419].includes(failure) ? '' : ' Contact support'));
        const support = note.children.filter(child => typeof child !== 'string' && child.tag === 'a');
        assert.equal(support.length, [429, 419].includes(failure) ? 0 : 1, 'Support is suppressed only for pacing and expired sessions');
        if (support.length) assert.equal(support[0].href, 'https://support.example.test/help');
        const retry = row.querySelector('.domains-result__action').children[0];
        if (failure === 419) { assert.equal(retry, undefined, 'Only a reload helps an expired page'); continue; }
        assert.equal(retry.textContent, 'Retry'); assert.equal(retry.type, 'button');
        assert.ok(Object.hasOwn(retry.dataset, 'domainsRetry'));
    }
    // A visitor first sees that the page is still checking. It asks again only for the names without an answer.
    const busy = await run(['available', 'busy', 'busy'], {answers: [['available', 'busy', 'busy'], ['busy', 'taken'], ['available']]});
    assert.deepEqual(busy.waits, [3, 10]); assert.deepEqual(busy.bodies.map(body => body.names.length), [3, 2, 1]);
    assert.deepEqual(busy.said.map(text => text.match(/\d+/)?.[0]), ['2', '1'], 'It says how many names are left');
    assert.deepEqual(busy.rows.map(row => row.dataset.state), ['available', 'available', 'taken'], 'Every name has its answer in the end');
    const full = await run(['available', 'busy'], {answers: [['available', 'busy'], ['busy']]});
    assert.deepEqual(full.waits, [3, 10, 30], 'A busy account is asked for most of a minute');
    assert.deepEqual(full.rows.map(row => row.dataset.state), ['available', 'busy'], 'Only then it gives up');
    assert.deepEqual((await run(['error'])).waits, [3], 'A failed answer is asked once more');
    assert.deepEqual((await run(['idle'], {failure: 429})).waits, [3, 10, 30], 'A visitor’s own minute passes the same way');
    const ended = await run(['idle'], {failure: 'day'});
    assert.deepEqual(ended.waits, [], 'Nothing is asked again today'); assert.equal(ended.text, today);
    const mixed = await run(['idle', 'idle'], {failure: 'one account'});
    assert.deepEqual([mixed.waits, mixed.bodies.map(body => body.names.length), mixed.rows.map(row => row.dataset.state)], [[3], [2, 1], ['busy', 'available']],
        'An account out of calls ends its own name only');
    assert.ok(mixed.text.endsWith(today), 'Then its limit is all that is left to say');
    const visitor = await run(['idle'], {failure: 'visitor'});
    assert.deepEqual([visitor.waits, visitor.text], [[], today], 'A visitor out of checks ends the page');
    for (const [failure, waits] of [['visitor in a batch', []], ['visitor later', [3, 10]]]) {
        const page = await run(['idle', 'idle'], {failure});
        assert.deepEqual([page.waits, page.text], [waits, today], failure + ': asks no more');
        assert.deepEqual(page.rows.map(row => row.querySelector('.domains-result__action').children.length), [0, 0], failure + ': no Retry is left');
    }
    const search = await run(['available', 'taken', 'available']);
    assert.equal(search.bodies.length, 1, 'One request checks every name of a search');
    assert.deepEqual(search.bodies[0].names.map(row => row.domain), ['example.com', 'example.com', 'example.com']);
    for (const instead of [false, true]) {
        const {bodies} = await run(['available'], {instead});
        assert.equal(bodies.length, 1);
        assert.equal(bodies[0].names[0].domain, 'example.com'); assert.equal(bodies[0]._request_key, 'key');
        assert.equal(Object.hasOwn(bodies[0], 'instead'), instead, 'Only alternative-name mode sends instead');
        if (instead) assert.equal(bodies[0].instead, 1);
    }
    console.log('Search summary, failed fetches and alternative-name bodies: 20 cases passed.');
})().catch(error => { console.error(error.message); process.exit(1); });
