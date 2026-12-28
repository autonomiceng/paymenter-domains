{{-- Shared progressive enhancement adapted from Enom 444f31c; MIT, Copyright (c) 2026 Autonomic Engineering. --}}
@once
<p class="domains-sr" aria-live="polite" id="domains-live"></p>
@verbatim
<script>
(() => {
    const live = document.getElementById('domains-live');
    // A direct link can open a tab beyond the visible part of the strip.
    document.querySelectorAll('.domains-tab[aria-current="true"]').forEach(async tab => {
        await document.fonts.ready;
        const strip = tab.parentElement, bounds = strip.getBoundingClientRect(), selected = tab.getBoundingClientRect();
        if (selected.left < bounds.left) strip.scrollBy({left: Math.floor(selected.left - bounds.left), behavior: 'instant'});
        else if (selected.right > bounds.right) strip.scrollBy({left: Math.ceil(selected.right - bounds.right), behavior: 'instant'});
    });
    // The DNS records page puts the focus where the work is once it has loaded, unless someone has put it elsewhere by then: on the row this page was opened to
    // show saved, else in the form's field. The browser's own autofocus skips a link to #record, and inside the panel it does not land.
    addEventListener('load', () => {
        document.querySelectorAll('[data-grow]').forEach(grow); // The fonts are in by now, so a long text is measured again.
        if (document.activeElement === document.body) document.querySelector('[data-dns-saved], [data-dns-record] > form [autofocus]')?.focus();
        // A search's results take it without a scroll, so Back keeps the place on the page.
        if (document.activeElement === document.body) document.querySelector('[data-register-results]')?.focus({preventScroll: true});
    });
    // A long text shows whole in a box that grows with it, and Enter saves as in any other field.
    const grow = box => { box.style.height = 'auto'; box.style.height = box.scrollHeight + 2 + 'px'; };
    document.querySelectorAll('[data-grow]').forEach(grow);
    document.addEventListener('keydown', event => { if (event.key === 'Enter' && event.target.matches?.('[data-grow]')) { event.preventDefault(); event.target.form.querySelector('[type=submit]')?.click(); } });
    // The line under Name follows the typing. DnsRecord::typed() and owner() draw it first and read the name at the save, so this reads it their way.
    document.addEventListener('input', event => {
        if (event.target.matches?.('[data-grow]')) grow(event.target);
        const form = event.target.form, line = form?.querySelector('[data-dns-name]');
        if (!line) return;
        const domain = line.dataset.dnsName, typed = field => form.elements[`record[${field}]`]?.value.trim().toLowerCase();
        const short = whole => { const name = whole.replace(/\.+$/, ''); return name === '@' || name === domain ? '' : name.endsWith('.' + domain) ? name.slice(0, -domain.length - 1) : whole; };
        let name = short(typed('name')), service = typed('service');
        if (service !== undefined) {
            const whole = (service = short(service)).match(/^_?([^.]+)\._(tcp|udp)(?:\.(.+))?$/);
            service = (whole?.[1] ?? service).replace(/^_+/, '');
            name = `_${service}._${whole?.[2] ?? typed('protocol')}.${whole?.[3] ?? name}`.replace(/\.+$/, '');
        }
        [line.firstChild.textContent, line.lastChild.textContent] = service === '' ? ['', ''] : name === '' ? [domain, ''] : [name, '.' + domain];
    });
    // The DNS record form: a new type asks the server for its own fields. Without script, Save does the same.
    document.addEventListener('change', async event => {
        const box = event.target.closest('[data-dns-record]');
        if (!box || event.target.name !== 'record[type]') return;
        if (event.target.value === event.target.form.elements.shown.value) return;
        const form = event.target.form, body = new URLSearchParams(new FormData(form)), type = event.target.value;
        // Until the new fields are here, typing would be lost and a second choice could save.
        box.inert = true;
        try {
            const response = await fetch(form.getAttribute('action'), {method: 'POST', credentials: 'same-origin', body});
            const next = new DOMParser().parseFromString(await response.text(), 'text/html').querySelector('[data-dns-record]');
            next.querySelector('[autofocus]')?.removeAttribute('autofocus');
            box.replaceWith(next); next.querySelector('select').focus(); next.querySelectorAll('[data-grow]').forEach(grow);
        } catch { event.target.value = type; box.inert = false; form.submit(); }
    });
    // Back can restore a chosen type over the fields of another.
    addEventListener('pageshow', () => document.querySelectorAll('[data-dns-record] select[name="record[type]"]').forEach(select => { select.value = select.form.elements.shown.value; }));
    document.querySelectorAll('[data-contact-fields]').forEach(group => {
        const requiredCountries = JSON.parse(group.dataset.stateCountries);
        const country = group.querySelector('[name$="[country]"]');
        const state = group.querySelector('[name$="[state_province]"]');
        if (!country || !state) return;
        const codes = group.querySelector('datalist[data-state-codes]');
        const suggestions = codes ? JSON.parse(codes.dataset.stateCodes) : {};
        const update = () => {
            state.required = group.dataset.stateRequired === '1' || requiredCountries.includes(country.value);
            if (codes) codes.replaceChildren(...(suggestions[country.value] || []).map(code => {
                const option = document.createElement('option'); option.value = code; return option;
            }));
        };
        country.addEventListener('change', update); update();
    });
    // Try another name: the last one stands selected in the field, so typing replaces it.
    document.addEventListener('click', event => {
        const field = event.target.closest?.('a[href="#domains-name"]') && document.getElementById('domains-name');
        if (!field) return;
        event.preventDefault(); field.focus(); field.select();
    });
    document.querySelectorAll('.domains form').forEach(form => {
        form.addEventListener('invalid', event => {
            const field = event.target;
            if (!field.id) return;
            // Our message under the field replaces the browser's bubble, which also moved the focus.
            event.preventDefault();
            if (form.querySelector(':invalid:not(fieldset)') === field) field.focus();
            const id = field.id + '-client-error';
            let error = document.getElementById(id);
            if (!error) {
                error = document.createElement('p'); error.id = id; error.className = 'domains-error';
                error.setAttribute('aria-live', 'polite'); (field.closest('.domains-searchbar') || field).after(error);
            }
            // Nothing typed is ours to word. The browser words the rest best, such as a number's limit, but cannot explain a pattern.
            // A half-typed number has no value either; badInput tells it from an empty field.
            const { badInput, valueMissing, patternMismatch } = field.validity;
            const empty = !badInput && (valueMissing || !field.value.trim());
            error.textContent = empty ? field.dataset.missing || 'Required.' : patternMismatch ? 'Check this field.' : field.validationMessage;
            field.setAttribute('aria-invalid', 'true');
            const refs = new Set((field.getAttribute('aria-describedby') || '').split(' ').filter(Boolean));
            // This message replaces the one the server left under the field.
            for (const ref of refs) if (ref.endsWith('-error') && ref !== id) { document.getElementById(ref)?.remove(); refs.delete(ref); }
            refs.add(id); field.setAttribute('aria-describedby', [...refs].join(' '));
        }, true);
        form.addEventListener('input', event => {
            const field = event.target, id = field.id + '-client-error';
            const error = document.getElementById(id);
            if (!error || !field.validity.valid) return;
            error.remove();
            const refs = (field.getAttribute('aria-describedby') || '').split(' ').filter(ref => ref && ref !== id);
            if (refs.length) field.setAttribute('aria-describedby', refs.join(' ')); else field.removeAttribute('aria-describedby');
            if (!refs.some(ref => ref.endsWith('-error'))) field.removeAttribute('aria-invalid');
        });
    });
    // Risky owner actions: submit opens the confirm dialog; only its button sends the confirmation field.
    document.querySelectorAll('form[data-confirm]').forEach(form => {
        const dialog = form.querySelector('[data-confirm-dialog]');
        if (!dialog || typeof dialog.showModal !== 'function') return;
        const fill = (slot, lines) => {
            const dd = dialog.querySelector('[data-confirm-slot="' + slot + '"]');
            if (!dd) return;
            dd.replaceChildren(...lines.map(line => { const span = document.createElement('span'); span.className = 'domains-record-value'; span.textContent = line; return span; }));
            dd.closest('[data-confirm-row]').hidden = !lines.length;
        };
        const needed = () => {
            if (form.dataset.confirmWhen === 'lock-off') return form.elements.locked?.value === '0';
            return true;
        };
        const servers = form.elements.nameservers;
        // The Nameservers editor: a ready set sends its own hosts in place of the typed ones, and Save stays off while the set in use is unchanged.
        const sets = JSON.parse(form.dataset.sets || '{}'), inUse = form.dataset.inUse, save = form.querySelector('.domains-edit__buttons .domains-btn--primary');
        const same = () => Boolean(inUse) && form.elements.set.value === inUse && (inUse !== 'custom' || servers.value.trim() === servers.defaultValue.trim());
        if (inUse) { const mark = () => save.setAttribute('aria-disabled', same()); form.addEventListener('input', mark); mark(); }
        let typed = null;
        // The same rules the server applies to a nameserver list (OwnerNameservers::parse), so a list it would refuse
        // says why inside the editor and never reaches the warning.
        const nameserverProblem = () => {
            const max = Number(form.dataset.nameserversMax || 0);
            if (!servers || !max) return '';
            const lines = servers.value.split(/\r\n|\n|\r/).map(line => line.trim()).filter(Boolean);
            if (lines.length < 2) return 'Enter at least two nameservers.';
            if (lines.length > max) return 'Enter no more than ' + max + ' nameservers.';
            const seen = [];
            for (const line of lines) {
                const host = (line.endsWith('.') ? line.slice(0, -1) : line).toLowerCase(), labels = host.split('.');
                const valid = host.length <= 253 && labels.length > 1 && labels.every(label => /^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/.test(label))
                    && !/^[0-9]{1,3}(\.[0-9]{1,3}){3}$/.test(host) && !(form.dataset.nameserversLetterEnding && !/[a-z]/.test(labels[labels.length - 1]));
                if (!valid) return line.slice(0, 254) + " isn't a valid hostname. Use a name like ns1.example.com.";
                if (seen.includes(host)) return host + ' is listed more than once.';
                seen.push(host);
            }
            return '';
        };
        const showProblem = message => {
            const id = servers.id + '-client-error';
            let error = document.getElementById(id);
            if (!error) {
                error = document.createElement('p'); error.id = id; error.className = 'domains-error';
                error.setAttribute('aria-live', 'polite'); servers.after(error);
            }
            error.textContent = message; servers.setAttribute('aria-invalid', 'true');
            const refs = new Set((servers.getAttribute('aria-describedby') || '').split(' ').filter(Boolean));
            refs.add(id); servers.setAttribute('aria-describedby', [...refs].join(' ')); servers.focus();
        };
        // The warning takes the editor's place instead of opening on top of it. A close event from reopening an open
        // warning arrives after the warning is open again, so the editor stays hidden while it is.
        const editor = form.closest('dialog.domains-edit');
        dialog.addEventListener('close', () => { if (!dialog.open) editor?.classList.remove('domains-edit--behind'); if (typed !== null) { servers.value = typed; typed = null; } });
        form.addEventListener('submit', event => {
            if (event.submitter?.name === 'confirmed') return;
            if (same()) { event.preventDefault(); return; }
            const ready = sets[form.elements.set?.value];
            if (ready) { typed ??= servers.value; servers.value = ready.join('\n'); }
            const problem = nameserverProblem();
            if (problem) { event.preventDefault(); showProblem(problem); return; }
            if (!needed()) return;
            event.preventDefault();
            if (servers) fill('nameservers', servers.value.split(/\r?\n/).map(line => line.trim()).filter(Boolean));
            // A registrar that can't list every glue record says so before a nameserver under this domain is saved.
            const glue = dialog.querySelector('[data-glue-under]');
            if (glue) glue.hidden = !servers.value.toLowerCase().split(/\s+/).some(host => host.replace(/\.$/, '').endsWith('.' + glue.dataset.glueUnder));
            if (dialog.open) dialog.close();
            editor?.classList.add('domains-edit--behind');
            dialog.showModal();
        });
        dialog.querySelector('[data-confirm-cancel]')?.addEventListener('click', () => dialog.close());
    });
    // Page editors: the row link opens its dialog as a modal; without script the link reloads with the editor open.
    document.querySelectorAll('a[data-dialog-open]').forEach(link => {
        const dialog = document.getElementById(link.hash.slice(1));
        if (!dialog || typeof dialog.showModal !== 'function') return;
        // A link that names a nameserver set opens the editor with that set chosen.
        const set = dialog.querySelector('input[name="set"][value="' + new URLSearchParams(link.search).get('set') + '"]');
        link.addEventListener('click', event => {
            event.preventDefault(); link.closest('dialog')?.close(); if (dialog.open) dialog.close();
            if (set) { set.checked = true; set.dispatchEvent(new Event('input', { bubbles: true })); }
            dialog.showModal();
        });
    });
    document.querySelectorAll('[data-dialog-close]').forEach(button => button.addEventListener('click', () => button.closest('dialog')?.close()));
    document.querySelectorAll('dialog.domains-edit[open], [data-dns-switch] dialog[open]').forEach(dialog => {
        if (typeof dialog.showModal !== 'function' || dialog.querySelector('dialog[open]')) return;
        dialog.close(); dialog.showModal();
    });
    // List filters apply on change; the search box submits on Enter.
    document.querySelectorAll('form[data-domains-autosubmit]').forEach(form => {
        form.addEventListener('change', event => { if (event.target.matches('select')) form.requestSubmit(); });
    });
    // Help popovers: hover, focus, click or tap opens; Esc, a second click or leaving closes.
    const helps = [...document.querySelectorAll('[data-help]')];
    helps.forEach(help => {
        const button = help.querySelector('button'), pop = help.querySelector('.domains-help-pop');
        let pinned = false, refocus = false, timer;
        help.dataset.ready = '';
        help.close = () => show(false);
        const show = open => { clearTimeout(timer); help.toggleAttribute('data-open', open); button.setAttribute('aria-expanded', String(open)); if (!open) pinned = false;
            // The box may cover the page's own bar at the top, but never leave the screen.
            if (open) help.toggleAttribute('data-above', button.getBoundingClientRect().top - pop.offsetHeight > 72); };
        help.addEventListener('mouseenter', () => show(true));
        help.addEventListener('mouseleave', () => { if (!pinned && !help.contains(document.activeElement)) timer = setTimeout(() => show(false), 150); });
        button.addEventListener('focus', () => { if (!refocus) show(true); });
        help.addEventListener('focusout', event => { if (!help.contains(event.relatedTarget)) show(false); });
        button.addEventListener('click', () => { pinned = !pinned || !help.hasAttribute('data-open'); show(pinned); });
        help.addEventListener('keydown', event => {
            if (event.key !== 'Escape' || !help.hasAttribute('data-open')) return;
            event.preventDefault(); event.stopPropagation(); show(false); refocus = true; button.focus(); refocus = false;
        });
    });
    document.addEventListener('keydown', event => { if (event.key === 'Escape') helps.forEach(help => help.close()); });
    document.addEventListener('click', event => helps.forEach(help => { if (!help.contains(event.target)) help.close(); }));
    // The phone layout can shift after the browser follows the transfer link. Keep the whole row clear of the header.
    const authRow = document.getElementById('auth_code_email');
    if (authRow && location.hash === '#auth_code_email') {
        const reveal = async () => {
            await document.fonts.ready;
            requestAnimationFrame(() => {
                if (location.hash === '#auth_code_email') authRow.scrollIntoView({block: 'center', behavior: 'instant'});
            });
        };
        if (document.readyState === 'complete') reveal();
        else window.addEventListener('load', reveal, {once: true});
    }
    if (document.querySelectorAll('[data-record-disclosure]').length) {
        const revealRecord = () => {
            const row = document.getElementById(location.hash.slice(1));
            const disclosure = row?.closest('[data-record-disclosure]');
            if (disclosure && !disclosure.open) { disclosure.open = true; row.scrollIntoView(); }
        };
        window.addEventListener('hashchange', revealRecord);
        revealRecord();
    }
    document.querySelectorAll('[data-renewal-form]').forEach(form => {
        const select = form.querySelector('select[name="years"]');
        form.querySelectorAll('[data-renewal-summary]').forEach(row => { row.hidden = false; });
        const updateRenewal = () => {
            const option = select.selectedOptions[0];
            if (!option) return;
            form.querySelector('[data-renewal-expiry]').textContent = option.dataset.expiry;
            form.querySelector('[data-renewal-breakdown]').textContent = option.dataset.breakdown;
        };
        select.addEventListener('change', updateRenewal);
        const dialog = form.closest('dialog');
        // Native modal focus makes the page inert, but Tab can still reach browser chrome.
        dialog.addEventListener('keydown', event => {
            if (event.key !== 'Tab' || event.defaultPrevented || !dialog.matches(':modal')) return;
            const stops = [...dialog.querySelectorAll('a[href], button, input, select, textarea, [tabindex]')]
                .filter(control => control.tabIndex >= 0 && !control.matches(':disabled') && control.getClientRects().length);
            const first = stops[0], last = stops.at(-1);
            if (!first || document.activeElement !== (event.shiftKey ? first : last)) return;
            event.preventDefault();
            (event.shiftKey ? last : first).focus();
        });
        dialog.addEventListener('close', () => {
            if (dialog.open) return;
            select.selectedIndex = 0;
            updateRenewal();
        });
        updateRenewal();
    });
    // The button of an answered search is quiet. It is the main one again once the name differs from the one answered.
    document.querySelectorAll('.domains-searchbar').forEach(bar => {
        const button = bar.querySelector('[type="submit"].domains-btn--secondary'), name = bar.querySelector('input');
        if (!button) return;
        const update = () => {
            const changed = name.value.trim() !== name.defaultValue.trim();
            button.classList.toggle('domains-btn--primary', changed); button.classList.toggle('domains-btn--secondary', !changed);
        };
        name.addEventListener('input', update);
        window.addEventListener('pageshow', update);
    });
    document.querySelectorAll('[data-domains-results]').forEach(list => {
        const registration = list.dataset.registerResults !== undefined;
        const none = list.parentElement?.querySelector('[data-register-none]');
        const failed = list.querySelector('[data-register-failed]');
        // A hidden suggestion keeps its result, so a failed check is never counted as taken.
        const unchecked = () => [...list.querySelectorAll('[data-domains-result]')].filter(row => ['error', 'busy'].includes(row.dataset.state));
        const expiredNote = 'This page expired. Reload to try again.';
        let suggestionsExpired = false;
        // Set once the visitor's checks of the day are used up: asking again can't help, so nothing offers it.
        let ended = '';
        // One registrar account's used-up day ends its own names only (data-ended holds the message). The others can still be asked.
        const retryable = () => ended ? [] : unchecked().filter(row => !row.dataset.ended);
        // The cards under the large one: the first names to buy in the list's order, in full rows only. Registered ones share a line below.
        const grid = list.querySelector('[data-register-cards]');
        const others = list.parentElement?.querySelector('[data-register-others]');
        const fit = () => {
            if (!grid) return;
            const rows = [...grid.children];
            grid.hidden = false;
            const columns = getComputedStyle(grid).gridTemplateColumns.split(' ').length;
            const cards = rows.filter(row => ['idle', 'available', 'in_cart'].includes(row.dataset.state)).slice(0, grid.dataset.registerCards);
            const shown = cards.length < columns ? cards.length : cards.length - cards.length % columns;
            rows.forEach(row => { row.hidden = !cards.slice(0, shown).includes(row); });
            grid.hidden = !shown;
            // The line offers the transfer of registered names, once every name has its answer. With nothing to buy, a card that
            // offers its own name's transfer stands alone: a transfer of every other TLD would only bury the way on.
            const linked = rows.filter(row => row.querySelector('[data-registered-link]'));
            const line = list.querySelector('[data-registered]');
            line.hidden = !linked.length || (!shown && Boolean(list.querySelector('.domains-result[data-state="taken"] [data-yours]'))) || [...list.querySelectorAll('[data-domains-result]')].some(row => ['idle', 'busy', 'error'].includes(row.dataset.state));
            if (linked.length < 2) { line.replaceChildren(...(linked[0]?.querySelector('[data-registered-one]').cloneNode(true).childNodes ?? [])); return; }
            line.replaceChildren(list.querySelector('[data-registered-several]').content.cloneNode(true));
            linked.forEach((row, index) => {
                const name = document.createElement('span'), comma = document.createElement('span');
                name.className = 'domains-nowrap'; name.append(row.querySelector('[data-registered-link]').cloneNode(true));
                comma.className = 'domains-registered__comma'; comma.textContent = ',';
                if (index < linked.length - 2) name.append(comma);
                line.querySelector('.domains-registered__list').append(index === 0 ? '' : index === linked.length - 1 ? ' or ' : ' ', name);
            });
        };
        const summary = () => {
            const states = [...list.querySelectorAll('[data-domains-result]')].map(row => row.dataset.state);
            const gone = states.length > 0 && states.every(state => ['taken', 'premium', 'held'].includes(state));
            const card = gone && list.querySelector('.domains-result');
            if (none) none.hidden = !gone || Boolean(card);
            if (card) {
                const note = card.querySelector('.domains-result__note');
                if (others && !card.querySelector('[data-register-other]')) note[card.dataset.state === 'taken' ? 'before' : 'after'](others.content.cloneNode(true));
            }
            if (states.includes('idle') || list.querySelector('[data-busy]')) return;
            if (list.dataset.mode === 'transfer') {
                const row = list.querySelector('[data-domains-result]');
                if (live) live.textContent = row?.querySelector('.domains-result__note').textContent.trim()
                    || (states.includes('transferable') ? 'This name can be transferred. Choose Transfer to continue.'
                    : states.includes('in_cart') ? 'Already in your cart. Go to your cart to continue.'
                    : states.includes('in_account') ? 'Already in your account. Go to the domain to manage it.'
                    : 'Couldn’t check this transfer. Retry to check it.');
                return;
            }
            const available = states.filter(state => state === 'available').length;
            const pending = unchecked();
            const count = pending.length;
            const reason = pending[0]?.querySelector('.domains-result__note')?.textContent.trim() || 'Try again in a moment.';
            const left = retryable().length;
            const limit = ended || (left ? '' : pending[0]?.dataset.ended ?? '');
            const notice = suggestionsExpired ? expiredNote : limit ? limit : 'Couldn’t check ' + count + (count === 1 ? ' name.' : ' names.');
            const inCart = states.filter(state => state === 'in_cart').length;
            if (failed) {
                // The typed row says what is wrong and its Retry asks for every name. This line does when it can't.
                const typed = pending.find(row => row.dataset.registerTile === undefined);
                failed.hidden = !count || Boolean(typed && !(typed.dataset.ended && left));
                failed.querySelector('[data-register-failed-count]').textContent = failed.hidden ? '' : notice;
                failed.querySelector('[data-register-retry]').hidden = suggestionsExpired || !left;
            }
            if (live) live.textContent = (available ? available + ' of ' + (states.length - count) + ' names are available.'
                + (inCart ? ' ' + inCart + (inCart === 1 ? ' is' : ' are') + ' in your cart.' : '')
                : count ? '' : states.includes('in_cart') ? 'Already in your cart. Try a different name, or go to your cart.'
                : none.dataset.registerNone + ' Try a different name.')
                + (count && (!failed || failed.hidden) ? (available ? ' ' : '') + (limit || notice + ' ' + reason) : '');
        };
        // Said while the page asks again by itself.
        const still = rows => {
            const count = rows.length + (rows.length === 1 ? ' name' : ' names');
            if (failed) {
                failed.hidden = !rows.some(row => row.dataset.registerTile !== undefined);
                failed.querySelector('[data-register-failed-count]').textContent = failed.hidden ? '' : 'Still checking ' + count + '…';
                failed.querySelector('[data-register-retry]').hidden = true;
            }
            if (live && (!failed || failed.hidden)) live.textContent = 'Still checking ' + count + '.';
        };
        const fail = (row, note) => {
            row.dataset.state = 'error';
            if (row.dataset.registerTile !== undefined) return;
            const status = row.querySelector('.domains-result__status');
            status.replaceChildren(); const badge = document.createElement('span');
            badge.className = list.dataset.mode === 'transfer' ? 'domains-result-label' : 'domains-badge domains-status domains-tone-err'; badge.textContent = 'Couldn’t check'; status.append(badge);
            row.querySelector('.domains-result__price').replaceChildren();
            const message = row.querySelector('.domains-result__note'); message.textContent = note;
            if (list.dataset.supportUrl && !/expired|Too many|the limit/.test(note)) {
                const support = document.createElement('a'); support.className = 'domains-a';
                support.href = list.dataset.supportUrl; support.textContent = 'Contact support'; message.append(' ', support);
            }
            const actions = row.querySelector('.domains-result__action'); actions.replaceChildren();
            if (ended || note === expiredNote) return; // Asking again can't help.
            const retry = document.createElement('button'); retry.type = 'button'; retry.textContent = 'Retry'; retry.ariaLabel = 'Retry ' + row.dataset.domain;
            retry.className = 'domains-btn domains-btn--secondary'; retry.dataset.domainsRetry = ''; actions.append(retry);
        };
        const show = (row, data) => {
            const tile = row.dataset.registerTile !== undefined;
            if (tile && !['available', 'taken', 'in_cart'].includes(data.status)) {
                row.dataset.state = data.status;
                if (data.ended) row.dataset.ended = data.message;
                return;
            }
            const template = document.createElement('template'); template.innerHTML = data.html.trim();
            const next = template.content.firstElementChild;
            if (registration && !tile && data.status === 'in_cart') list.querySelector('.domains-asked')?.remove(); // The offer was taken, so what it stood in for no longer matters.
            if (registration && !tile && data.status === 'in_cart') next.querySelector('.domains-result__name').replaceWith(row.querySelector('.domains-result__name'));
            // The name offered for a registered one leaves the grid for the card, under the line that answers the typed name.
            if (data.offer) { row.remove(); list.querySelector('[data-register-found]').append(next); } else row.replaceWith(next);
            if (data.ended) next.dataset.ended = data.message;
        };
        // Seconds before the page asks again by itself. A name nobody was asked about gets every turn, together about a minute,
        // so a full minute's limit has passed. A failed answer gets one.
        const again = [3, 10, 30];
        // One request checks every given row; each row then shows its own answer.
        const check = async (rows, quiet = false, turn = 0, kept = false) => {
            rows = rows.filter(row => !row.dataset.busy);
            if (!rows.length) return;
            rows.forEach(row => {
                row.dataset.busy = '1'; row.setAttribute('aria-busy', 'true');
                row.dataset.state = 'idle';
                if (quiet || row.dataset.registerTile !== undefined) return;
                row.querySelector('.domains-result__status').innerHTML = '<span class="domains-checking">Checking</span>';
                row.querySelector('.domains-result__price').replaceChildren();
                row.querySelector('.domains-result__note').textContent = '';
                row.querySelector('.domains-result__action').replaceChildren();
            });
            let note = list.dataset.mode === 'transfer' ? 'We couldn’t check this transfer right now. Try again in a few minutes.'
                : 'We couldn’t check this name right now. Retry in a minute.';
            let answers = [], refused = null;
            try {
                const response = await fetch(list.dataset.domainsResults, {method: 'POST', credentials: 'same-origin',
                    headers: {'Content-Type': 'application/json', 'Accept': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || ''},
                    body: JSON.stringify({_request_key: list.dataset.requestKey,
                        ...(list.dataset.mode === 'transfer' ? {mode: 'transfer'} : {}), ...(list.dataset.replace ? {replace: list.dataset.replace} : {}),
                        ...(list.dataset.instead ? {instead: 1} : {}), ...(kept ? {kept: 1} : {}),
                        names: rows.map(row => ({domain: row.dataset.domain, ...(row.dataset.term ? {term: row.dataset.term} : {}),
                            ...(row.dataset.registerTile !== undefined ? {tile: 1} : {})}))})});
                if (response.status === 419) {
                    note = expiredNote;
                    if (rows.some(row => row.dataset.registerTile !== undefined)) suggestionsExpired = true;
                }
                if (response.ok) answers = (await response.json()).rows || []; else if (response.status === 429) refused = await response.json();
            } catch {}
            const waiting = [];
            // The visitor's own limit, not an account's. It counts for every row, so it is known before any is drawn.
            ended = [refused, ...answers].find(answer => answer?.ended && !answer.html)?.message ?? ended;
            rows.forEach((row, index) => {
                // A name past the search limit is refused on its own row; the names before it keep their answers.
                const answer = refused || answers[index];
                delete row.dataset.busy;
                if (!ended && !answer?.ended && note !== expiredNote && (!answer?.html || ['busy', 'error'].includes(answer.status)) && turn < (answer?.status === 'busy' ? again.length : 1)) { waiting.push(row); return; }
                if (answer?.html) show(row, answer); else fail(row, answer?.status === 'busy' || answer?.ended ? answer.message : note);
                row.removeAttribute('aria-busy');
            });
            if (ended) unchecked().forEach(row => fail(row, ended)); // A Retry drawn by now would do nothing.
            fit();
            summary();
            if (!waiting.length) return;
            still(waiting);
            setTimeout(() => check(waiting, true, turn + 1), again[turn] * 1000);
        };
        list.addEventListener('click', e => {
            // One Retry asks for every suggestion too. A transfer has one row, whatever its state.
            const retried = e.target.closest('[data-domains-retry]')?.closest('[data-domains-result]');
            if (retried) check(registration ? retryable() : [retried]);
            if (suggestionsExpired || !e.target.closest('[data-register-retry]')) return;
            failed.hidden = true;
            check(retryable());
        });
        // The cart can have changed since this page was drawn, so a page the browser kept starts over on Back, at the same place.
        if (registration) addEventListener('pageshow', event => { if (event.persisted) location.reload(); });
        // Add to cart keeps the search open: the same form goes to the same address, then the name's row is read again and
        // says it is in the cart. A refusal opens the page that explains it; without an answer the page starts over.
        const leave = to => {
            if (to) location.assign(to); else location.reload();
            return new Promise(() => {}); // The page is going, so no other add starts.
        };
        // Remove goes the same way, and its row offers the name again.
        const change = async (form, body) => {
            const row = form.closest('[data-domains-result]'), removing = form.dataset.registerRemove !== undefined;
            let answer = null;
            try {
                const response = await fetch(form.getAttribute('action'), {method: 'POST', credentials: 'same-origin', headers: {'Accept': 'application/json'}, body});
                if (response.ok) answer = await response.json();
            } catch {}
            if (!answer?.added && !answer?.removed) return leave(answer?.to);
            const domain = row.dataset.domain;
            window.Livewire?.dispatch('cartUpdated'); // the cart count of a Paymenter theme
            await check([row], true);
            const next = list.querySelector('[data-domain="' + CSS.escape(domain) + '"]');
            if ((next.dataset.state === 'in_cart') === removing) return leave(answer.to); // The cart itself says what the row can't.
            next.tabIndex = -1; if ([document.body, null].includes(document.activeElement)) next.focus({preventScroll: true}); // Its button went with the old row.
            if (live) live.textContent = domain + (removing ? ' removed.' : ' is in your cart.');
        };
        // One change at a time: a new guest's cart comes with the first answer, and two at once would start two carts.
        let changing = Promise.resolve();
        if (registration) {
            list.addEventListener('submit', event => {
                if (event.target.dataset.registerRemove === undefined && (list.dataset.replace || event.target.elements.namedItem('action')?.value !== 'register')) return;
                event.preventDefault();
                const form = event.target, button = form.querySelector('[type="submit"]');
                if (button.ariaDisabled) return;
                button.ariaDisabled = 'true';
                const body = new URLSearchParams(new FormData(form)); // What was chosen when it was pressed.
                changing = changing.then(() => change(form, body));
            });
            list.addEventListener('change', event => {
                const select = event.target;
                if (!select.matches('[data-register-term]')) return;
                const row = select.closest('[data-domains-result]');
                select.form.elements.namedItem('quoted_total').value = select.selectedOptions[0].dataset.cents;
                row.querySelectorAll('[data-term-line]').forEach(line => {
                    line.hidden = line.dataset.termLine !== select.value;
                    line.querySelector('strong').toggleAttribute('data-register-total', !line.hidden);
                });
            });
        }
        if (grid) { fit(); new ResizeObserver(fit).observe(grid); }
        // One request for the whole search. It asks again only for the names without an answer.
        // A transfer page opened from a search shows what that search learned. A reload asks live.
        const kept = list.dataset.kept !== undefined && performance.getEntriesByType('navigation')[0]?.type !== 'reload';
        check([...list.querySelectorAll('[data-state="idle"]')], false, 0, kept);
    });
})();
</script>
@endverbatim
@endonce
