{{-- Poll only local operation state; completion reloads the confirmed values and available controls. --}}
@if (($domain->management['privacy']['progress']['unknown'] ?? false) || array_filter($domain->management, fn ($section) => $section['progress']['pending'] ?? false))
<script>
(() => {
    const started = Date.now();
    const url = @json($domain->actions['show'].'/management-status');
    const poll = async () => {
        let slow = Date.now() - started >= 30000;
        try {
            const response = await fetch(url, {credentials: 'same-origin', headers: {'Accept': 'application/json'}, cache: 'no-store',
                signal: window.AbortSignal?.timeout?.(30000)}); // A read without an answer in time is retried like any failed read.
            // Lost access, a sign-in or verification redirect and other refused reads stop polling. 408 and 429 are retried later.
            if (response.redirected || (response.status >= 400 && response.status < 500 && ![408, 429].includes(response.status))) return;
            if (response.ok) {
                const rows = await response.json();
                for (const control of document.querySelectorAll('[data-management-pending]')) {
                    const setting = control.dataset.managementPending;
                    const row = rows[setting];
                    // The DNS records page: was the change sent, and is its result unknown. Either one changes more than these words.
                    const shown = control.dataset.managementShown;
                    const unknown = shown ? row?.plain == null : false;
                    const privacyUnknown = setting === 'privacy' && Boolean(row?.unknown);
                    if (!row || (setting === 'forwarding' && row.unknown) || row.id !== Number(control.dataset.operation) || (!row.pending && !privacyUnknown)
                        || privacyUnknown !== ('privacyUnknown' in control.dataset) || (shown && shown !== `${Number(Boolean(row.sent))}${Number(unknown)}`)) { window.location.reload(); return; }
                    if (privacyUnknown) { slow ||= row.slow; continue; }
                    if (!unknown) control.textContent = shown ? row.plain : row.text;
                    const warning = shown ? unknown : row.tone === 'warning';
                    const dsState = control.closest('.domains-row')?.querySelector('[data-ds-state]');
                    if (dsState) dsState.textContent = row.state || '';
                    control.classList.toggle('domains-tone-text-warn', warning);
                    control.classList.toggle('domains-checking', !warning);
                    slow ||= row.slow;
                }
            }
        } catch (_) { /* A failed status read grants no send authority. Try the stored state again. */ }
        window.setTimeout(poll, slow ? 10000 : 2000);
    };
    window.setTimeout(poll, 2000);
})();
</script>
@endif
