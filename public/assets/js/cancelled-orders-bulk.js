(() => {
    'use strict';
    const results = document.querySelector('[data-orders-results]');
    const dialog = document.querySelector('[data-bulk-delete-dialog]');
    const filters = document.querySelector('.orders-filter-toolbar');
    if (!results || !dialog || !filters) return;
    const form = dialog.querySelector('[data-bulk-delete-form]');
    let submitting = false;
    const rows = () => [...results.querySelectorAll('[data-select-cancelled-order]')];
    const selected = () => rows().filter(row => row.checked).map(row => ({id:Number(row.value), reference:row.dataset.orderReference}));
    const ready = () => results.getAttribute('aria-busy') !== 'true'
        && results.dataset.list === 'cancelled'
        && results.dataset.query === filters.querySelector('[name="q"]').value.trim()
        && results.dataset.pageSize === filters.querySelector('[name="page_size"]').value;
    const sync = () => {
        const visible = rows(), count = visible.filter(row => row.checked).length, enabled = ready();
        visible.forEach(row => { row.disabled = !enabled; });
        results.querySelectorAll('[data-select-visible]').forEach(control => {
            control.checked = visible.length > 0 && count === visible.length;
            control.indeterminate = count > 0 && count < visible.length;
            control.disabled = !enabled || visible.length === 0;
        });
        const counter = results.querySelector('[data-bulk-selection-count]');
        if (counter) counter.textContent = count + ' selected';
        const button = results.querySelector('[data-delete-selected]');
        if (button) button.disabled = !enabled || count === 0;
    };
    const reset = () => {
        rows().forEach(row => { row.checked = false; });
        if (!submitting) {
            form.querySelector('[name="orders_json"]').value = '';
            if (dialog.open) dialog.close();
        }
        sync();
    };
    results.addEventListener('change', event => {
        if (event.target.matches('[data-select-visible]')) {
            rows().forEach(row => { row.checked = ready() && event.target.checked; });
        }
        if (event.target.matches('[data-select-visible], [data-select-cancelled-order]')) sync();
    });
    results.addEventListener('click', event => {
        if (!event.target.closest('[data-delete-selected]') || !ready()) return;
        const selection = selected(); if (!selection.length || selection.length > 50) return;
        form.querySelector('[name="orders_json"]').value = JSON.stringify(selection);
        dialog.querySelector('[data-bulk-review-count]').textContent = selection.length + ' cancelled ' + (selection.length === 1 ? 'order selected.' : 'orders selected.');
        const list = dialog.querySelector('[data-bulk-review-references]'); list.replaceChildren();
        selection.forEach(order => { const li = document.createElement('li'); li.textContent = order.reference; list.append(li); });
        dialog.showModal(); dialog.querySelector('[data-close-bulk-delete]').focus();
    });
    dialog.querySelectorAll('[data-close-bulk-delete]').forEach(button => button.addEventListener('click', () => { if (!submitting) dialog.close(); }));
    dialog.addEventListener('cancel', event => { if (submitting) event.preventDefault(); });
    form.addEventListener('submit', event => {
        if (submitting || !ready() || !selected().length || form.querySelector('[name="orders_json"]').value !== JSON.stringify(selected())) {
            event.preventDefault(); return;
        }
        submitting = true;
        form.querySelectorAll('button').forEach(button => { button.disabled = true; });
    });
    filters.addEventListener('input', reset);
    filters.addEventListener('change', reset);
    filters.addEventListener('submit', reset);
    document.querySelectorAll('.orders-tabs a').forEach(link => link.addEventListener('click', reset));
    // Live results replace the visible rows; no selection is carried across that replacement.
    new MutationObserver(reset).observe(results, {childList:true, attributes:true,
        attributeFilter:['aria-busy','data-query','data-page','data-page-size']});
    window.addEventListener('pagehide', reset);
    window.addEventListener('pageshow', () => {
        submitting = false; form.querySelectorAll('button').forEach(button => { button.disabled = false; }); reset();
    });
    reset();
})();
