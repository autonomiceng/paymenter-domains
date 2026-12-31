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
    try {
        const response = await fetch(check.dataset.dnsCheck, {credentials: 'same-origin', cache: 'no-store', redirect: 'error',
            signal: window.AbortSignal?.timeout?.(35000)});
        if (!response.ok) return show('[data-dns-failure]');
        const next = new DOMParser().parseFromString(await response.text(), 'text/html').querySelector('[data-dns-page]');
        const read = next?.querySelector('[data-dns-read]');
        if (!read) return show('[data-dns-failure]');
        // An editor or an open removal confirmation keeps its fields, focus and original digest.
        if (page.querySelector('[data-dns-record], details[open]')) {
            if (read.hasAttribute('data-dns-partial') || read.querySelector('[data-dns-failure]')) return show('[data-dns-failure]');
            if (page.dataset.dnsPage !== next.dataset.dnsPage) return show('[data-dns-changed]');
        }
        if (page.dataset.dnsPage === next.dataset.dnsPage && !read.hasAttribute('data-dns-partial')) status.replaceWith(read);
        else page.replaceWith(next);
    } catch {
        show('[data-dns-failure]');
    }
})();
</script>
