<script>
(() => {
    const rows = document.querySelectorAll('#domains-price-rows tr');
    // In a narrow list a row shows the first year and the renewal, and opens for the rest.
    document.getElementById('domains-pricelist').classList.add('is-folded');
    rows.forEach(row => {
        const more = document.createElement('button');
        more.type = 'button';
        more.className = 'domains-price-more';
        more.setAttribute('aria-label', `All .${row.dataset.tld} prices`);
        more.setAttribute('aria-expanded', 'false');
        more.addEventListener('click', () => more.setAttribute('aria-expanded', row.classList.toggle('is-open')));
        row.querySelector('th').append(more);
    });
    if (rows.length <= 4) return;
    const part = name => document.getElementById('domains-price-' + name);
    const input = part('filter'), empty = part('empty'), all = part('all');
    let limit = 25;
    function update() {
        const query = input.value.trim().toLowerCase().replace(/^\./, '');
        let shown = 0;
        rows.forEach((row, index) => {
            row.hidden = query ? !row.dataset.tld.toLowerCase().includes(query) : index >= limit;
            if (!row.hidden) shown++;
        });
        part('foot').hidden = !shown;
        part('count').textContent = shown === rows.length ? `${shown} TLDs` : `${shown} of ${rows.length} TLDs`;
        empty.hidden = shown > 0;
        all.hidden = Boolean(query) || rows.length <= limit;
    }
    input.addEventListener('input', update);
    all.addEventListener('click', () => { limit = rows.length; update(); });
    empty.querySelector('button').addEventListener('click', () => { input.value = ''; update(); input.focus(); });
    part('tld').className = 'domains-sr';
    part('tools').hidden = false;
    update();
})();
</script>
