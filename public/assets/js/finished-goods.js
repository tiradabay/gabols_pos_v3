(() => {
    'use strict';
    const choose = row => {
        const picker = row.querySelector('[data-finished-picker]');
        const option = picker?.selectedOptions[0];
        if (!option) return;
        row.dataset.finishedVariant = option.value;
        row.querySelector('[data-finished-price]').textContent = option.dataset.price;
        row.querySelector('[data-finished-cost]').textContent = option.dataset.cost;
        row.querySelector('[data-finished-servings]').textContent = option.dataset.servings;
        const badge = row.querySelector('[data-finished-status]');
        badge.textContent = option.dataset.status;
        badge.className = 'status-badge ' + option.dataset.statusClass;
        row.querySelectorAll('[data-finished-action]').forEach(action => {
            action.hidden = action.dataset.finishedAction !== option.value;
        });
    };
    document.addEventListener('change', event => {
        if (event.target.matches('[data-finished-picker]')) choose(event.target.closest('[data-finished-product]'));
    });
    // Restock refreshes values from the server without rebuilding recipe dialogs/listeners.
    document.addEventListener('inventory:refreshed', event => {
        const page = event.detail.page;
        document.querySelectorAll('[data-finished-product]').forEach(row => {
            const fresh = page.querySelector('[data-finished-product="' + row.dataset.finishedProduct + '"]');
            if (!fresh) return;
            const picker = row.querySelector('[data-finished-picker]');
            const selected = picker.value;
            picker.replaceChildren(...Array.from(fresh.querySelector('[data-finished-picker]').children));
            if (Array.from(picker.options).some(option => option.value === selected)) picker.value = selected;
            choose(row);
        });
    });
})();
