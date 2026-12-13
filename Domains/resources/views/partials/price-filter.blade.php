<script>
(() => {
    const rows = document.querySelectorAll('#domains-price-rows tr');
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
        part('count').hidden = !shown;
        part('count').textContent = shown === rows.length ? `${shown} TLDs` : `${shown} of ${rows.length} TLDs`;
        empty.hidden = shown > 0;
        all.hidden = Boolean(query) || rows.length <= limit;
    }
    input.addEventListener('input', update);
    all.addEventListener('click', () => { limit = rows.length; update(); });
    empty.querySelector('button').addEventListener('click', () => { input.value = ''; update(); input.focus(); });
    part('tools').hidden = false;
    update();
})();
</script>
