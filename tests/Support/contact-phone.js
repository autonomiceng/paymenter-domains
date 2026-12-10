// MIT, Copyright (c) 2026 Autonomic Engineering.
// The rendered contact phone script accepts and refuses each typed phone exactly as the server does.
const assert = require('node:assert/strict');
const vm = require('node:vm');
const {script, cases} = JSON.parse(require('node:fs').readFileSync(0, 'utf8'));
const window = {};
vm.runInNewContext(script, {window, document: {addEventListener() {}}});
assert.equal(typeof window.domainsPhone?.normalize, 'function', 'The contact form renders the phone script');
for (const [typed, country, saved] of cases) {
    assert.equal(window.domainsPhone.normalize(typed, country), saved, `${typed} in ${country || 'no country'}`);
}
console.log(`Contact phone: the form and the server agree on ${cases.length} typed phones.`);
