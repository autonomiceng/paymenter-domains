{{-- Poll only local operation state; completion reloads the confirmed values and available controls. --}}
@if (array_filter($domain->management, fn ($section) => $section['progress']['pending'] ?? false))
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
                    const setting = control.dataset.managementPending === 'srv' ? 'dns' : control.dataset.managementPending;
                    const row = rows[setting];
                    if (!row || !row.pending || row.id !== Number(control.dataset.operation)) { window.location.reload(); return; }
                    control.textContent = row.text;
                    const dsState = control.closest('.domains-row').querySelector('[data-ds-state]');
                    if (dsState) dsState.textContent = row.state || '';
                    control.classList.toggle('domains-tone-text-warn', row.tone === 'warning');
                    control.classList.toggle('domains-checking', row.tone !== 'warning');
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
