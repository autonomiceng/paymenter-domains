{{-- MIT, Copyright (c) 2026 Autonomic Engineering. One check per open, using the same owner page and controls as a direct visit. --}}
<script>
(async () => {
    const check = document.querySelector('[data-dns-check]');
    const page = check.closest('[data-dns-page]');
    const status = check.closest('[data-dns-read]');
    const show = selector => {
        check.remove();
        status.querySelector(selector).hidden = false;
    };
    const fail = () => {
        show('[data-dns-failure]');
        const editor = page.querySelector('[data-dns-record]');
        if (!editor) return;
        editor.querySelector('.domains-dns-delete')?.remove();
        const button = editor.querySelector('button[type=submit]');
        if (button) {
            button.name = 'do';
            button.value = 'check';
            button.textContent = 'Check records';
        }
    };
    // The editor stays mounted. Only the surrounding rows and the comparison with the original change.
    const update = (editor, next) => {
        const table = page.querySelector('[role=table]');
        const anchor = editor.closest('[role=row]');
        const {key, set} = editor.querySelector('form').elements;
        const rows = [...next.querySelectorAll('[data-dns-set]')];
        const exact = rows.find(row => row.dataset.domainsKey === key.value);
        const matches = rows.filter(row => row.dataset.dnsSet === set.value);
        const current = exact || (matches.length === 1 ? matches[0] : null);
        if (key.value && !exact) {
            const comparison = editor.querySelector('[data-dns-comparison]');
            comparison.hidden = false;
            comparison.textContent = !set.value ? 'This record changed. Copy your edit and reload the page.' :
                current ? 'Current value: ' + [...current.children[2].childNodes].map(node => node.textContent).join(' · ') :
                matches.length ? 'Several records match. Copy your edit and choose a record again.' : 'This record is gone. Copy your edit and add a new record.';
            editor.querySelector('.domains-dns-delete')?.remove();
            if (!current) editor.querySelector('button[type=submit]')?.remove();
        }
        table.querySelectorAll('[data-domains-key]').forEach(row => row.remove());
        let before = anchor && current;
        for (const row of rows) {
            if (row === current) { before = false; continue; }
            row.querySelector('a')?.remove();
            table.insertBefore(row, before ? anchor : null);
        }
        const time = next.querySelector('[data-dns-time]');
        if (time) status.querySelector('[data-dns-time]')?.replaceWith(time);
    };
    try {
        const response = await fetch(check.dataset.dnsCheck, {credentials: 'same-origin', cache: 'no-store', redirect: 'error',
            signal: window.AbortSignal?.timeout?.(35000)});
        if (!response.ok) return fail();
        const next = new DOMParser().parseFromString(await response.text(), 'text/html').querySelector('[data-dns-page]');
        const read = next?.querySelector('[data-dns-read]');
        if (!read) return fail();
        const editor = page.querySelector('[data-dns-record]');
        if (editor || page.querySelector('details[open]')) {
            if (read.hasAttribute('data-dns-partial') || read.querySelector('[data-dns-failure]')) return fail();
            if (page.dataset.dnsPage !== next.dataset.dnsPage) {
                if (editor) update(editor, next);
                return show('[data-dns-changed]');
            }
        }
        if (page.dataset.dnsPage === next.dataset.dnsPage && !read.hasAttribute('data-dns-partial') && (editor || !next.querySelector('[data-dns-record], [role=alert]'))) status.replaceWith(read);
        else {
            page.replaceWith(next);
            if (document.activeElement === document.body) next.querySelector('[data-dns-record] [autofocus]')?.focus();
        }
    } catch {
        fail();
    }
})();
</script>
