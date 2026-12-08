(() => {
    'use strict';
    const dialog = document.getElementById('restock-history-confirm');
    if (!dialog) return;
    const confirm = dialog.querySelector('[data-restock-history-confirm]');
    const error = dialog.querySelector('[data-restock-confirm-error]');
    const panel = () => document.getElementById('restock-history');
    const boxes = () => [...panel().querySelectorAll('[data-restock-select]')];
    let busy = false;
    let pending;
    const update = () => {
        const all = boxes(), selected = all.filter(box => box.checked);
        const master = panel().querySelector('[data-restock-select-all]');
        master.checked = all.length > 0 && selected.length === all.length;
        master.indeterminate = selected.length > 0 && selected.length < all.length;
        panel().querySelector('[data-restock-selection-count]').textContent = selected.length + ' selected';
        panel().querySelector('[data-restock-delete-selected]').disabled = selected.length === 0 || busy;
    };
    const reset = () => {
        boxes().forEach(box => { box.checked = false; });
        pending = null;
        if (dialog.open && !busy) dialog.close();
        update();
    };
    const close = () => {
        if (busy) return;
        pending = null;
        dialog.close();
        panel().querySelector('[data-restock-delete-selected]').focus();
    };
    dialog.querySelectorAll('[data-restock-history-close]').forEach(button => button.addEventListener('click', close));
    dialog.addEventListener('cancel', event => { event.preventDefault(); close(); });
    document.addEventListener('change', event => {
        if (event.target.matches('[data-restock-select-all]')) {
            boxes().forEach(box => { box.checked = event.target.checked; });
            update();
        } else if (event.target.matches('[data-restock-select]')) update();
    });
    document.addEventListener('input', event => {
        if (event.target.closest('.ingredient-search-form')) reset();
    });
    document.addEventListener('inventory:refreshed', reset);
    window.addEventListener('pageshow', reset);
    document.addEventListener('submit', event => {
        if (!event.target.matches('[data-restock-history-form]')) return;
        event.preventDefault();
        if (busy || !boxes().some(box => box.checked)) return;
        pending = { action: event.target.action, data: new FormData(event.target) };
        dialog.querySelector('[data-restock-confirm-count]').textContent = pending.data.getAll('movement_ids[]').length;
        error.hidden = true;
        dialog.showModal();
        dialog.querySelector('[data-restock-history-close]').focus();
    });
    confirm.addEventListener('click', async () => {
        if (busy || !pending) return;
        busy = true;
        dialog.querySelectorAll('button').forEach(button => { button.disabled = true; });
        error.hidden = true;
        let saved = false;
        try {
            const response = await fetch(pending.action, {
                method: 'POST', body: pending.data,
                headers: { Accept: 'application/json', 'X-Gabols-Restock-History': '1' },
            });
            const result = await response.json();
            if (!response.ok || !result.ok) throw Error(result.message || result.error || 'The selected records could not be hidden.');
            saved = true;
            dialog.close();
            pending = null;
            const refresh = await fetch(location.href, { cache: 'no-store' });
            const page = new DOMParser().parseFromString(await refresh.text(), 'text/html');
            const fresh = page.getElementById('restock-history');
            if (!refresh.ok || !fresh) throw Error('Refresh failed.');
            panel().replaceChildren(...Array.from(fresh.childNodes));
            const message = panel().querySelector('[data-restock-history-message]');
            message.textContent = result.message;
            message.hidden = false;
        } catch (exception) {
            if (saved) {
                const message = panel().querySelector('[data-restock-history-message]');
                message.textContent = 'History visibility saved. Refresh Inventory to see the updated list. All ledger records are preserved.';
                message.hidden = false;
                reset();
            } else {
                error.textContent = exception.message === 'Failed to fetch'
                    ? 'The result could not be confirmed. Refresh history before retrying; all inventory ledger records are preserved.'
                    : exception.message;
                error.hidden = false;
            }
        } finally {
            busy = false;
            dialog.querySelectorAll('button').forEach(button => { button.disabled = false; });
            if (saved) reset(); else update();
        }
    });
})();
