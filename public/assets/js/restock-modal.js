'use strict';
document.addEventListener('DOMContentLoaded', () => {
    const dialog = document.getElementById('restock-dialog');
    if (!dialog) return;
    const form = dialog.querySelector('form');
    const message = dialog.querySelector('[data-restock-message]');
    const notice = document.querySelector('[data-restock-notice]');
    const submit = form.querySelector('[type="submit"]');
    const drafts = new Map();
    let busy = false;
    let loaded = false;
    let opener;
    const headers = { 'X-Gabols-Restock-Modal': '1', Accept: 'application/json' };
    const setBusy = value => {
        busy = value;
        submit.disabled = value || !loaded;
        dialog.querySelectorAll('[data-restock-close]').forEach(button => { button.disabled = value; });
        form.setAttribute('aria-busy', String(value));
    };
    const showMessage = text => { message.textContent = text; message.hidden = !text; };
    const clearErrors = () => {
        showMessage('');
        form.querySelectorAll('[data-restock-error]').forEach(node => { node.textContent = ''; });
        form.querySelectorAll('[aria-invalid]').forEach(node => node.removeAttribute('aria-invalid'));
    };
    const fieldError = (field, text) => {
        const output = form.querySelector('[data-restock-error="' + field + '"]');
        if (output) { output.textContent = text; form.elements[field].setAttribute('aria-invalid', 'true'); }
    };
    const remember = () => {
        if (!loaded) return;
        drafts.set(form.elements.ingredient_id.value, Object.fromEntries(new FormData(form)));
    };
    const close = () => {
        if (busy) return;
        remember();
        dialog.close();
        if (opener?.isConnected) opener.focus();
    };
    dialog.querySelectorAll('[data-restock-close]').forEach(button => button.addEventListener('click', close));
    dialog.addEventListener('cancel', event => { event.preventDefault(); close(); });

    async function open(id, trigger) {
        if (busy) return;
        opener = trigger;
        remember();
        form.reset();
        clearErrors();
        loaded = false;
        setBusy(true);
        dialog.showModal();
        showMessage('Loading ingredient...');
        try {
            const url = new URL(location.href);
            url.search = new URLSearchParams({ restock: id });
            url.hash = '';
            const response = await fetch(url, { headers, cache: 'no-store' });
            const data = await response.json();
            if (!response.ok || !data.ok) throw Error(data.message || 'The ingredient could not be loaded.');
            const ingredient = data.ingredient;
            form.elements.ingredient_id.value = String(ingredient.id);
            dialog.querySelector('[data-restock-name]').value = ingredient.name;
            dialog.querySelector('[data-restock-stock]').value = Number(ingredient.current_quantity).toLocaleString('en-US', { minimumFractionDigits: 3, maximumFractionDigits: 3 }) + ' ' + ingredient.unit;
            const draft = drafts.get(String(ingredient.id));
            // Keep the original request identity on validation errors and uncertain network outcomes.
            form.elements.restock_request_token.value = draft?.restock_request_token || data.restock_request_token;
            for (const name of ['quantity', 'purchase_cost', 'notes']) form.elements[name].value = draft?.[name] || '';
            loaded = true;
            showMessage('');
        } catch (error) {
            showMessage(error.message === 'Failed to fetch' ? 'Could not load the ingredient. Close and try again.' : 'The ingredient is unavailable or your session has expired. Close and refresh Inventory.');
        } finally {
            setBusy(false);
            if (loaded) form.elements.quantity.focus();
        }
    }
    document.addEventListener('click', event => {
        const trigger = event.target.closest('[data-restock-ingredient]');
        if (!trigger) return;
        event.preventDefault();
        open(trigger.dataset.restockIngredient, trigger);
    });

    async function refreshInventory() {
        const url = new URL(location.href);
        for (const key of ['restock', 'ingredient', 'edit', 'add']) url.searchParams.delete(key);
        const response = await fetch(url, { cache: 'no-store' });
        if (!response.ok) throw Error('Inventory refresh failed.');
        const page = new DOMParser().parseFromString(await response.text(), 'text/html');
        if (!page.querySelector('.raw-materials-table')) throw Error('Inventory refresh failed.');
        // Keep the Add Ingredient and recipe dialogs/listeners intact.
        for (const selector of ['.inventory-summary', '[data-ingredient-count]', '.raw-materials-table tbody', '#restock-history']) {
            const current = document.querySelector(selector);
            const fresh = page.querySelector(selector);
            if (current && fresh) current.replaceChildren(...Array.from(fresh.childNodes));
        }
        document.dispatchEvent(new CustomEvent('inventory:refreshed', { detail: { page } }));
    }

    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (busy || !loaded) return;
        clearErrors();
        let invalid = false;
        for (const [name, label] of [['quantity', 'Quantity to Add'], ['purchase_cost', 'Purchase Cost'], ['notes', 'Notes']]) {
            const input = form.elements[name];
            if (!input.validity.valid) {
                invalid = true;
                fieldError(name, input.validity.valueMissing ? label + ' is required.' : input.validationMessage);
            }
        }
        if (invalid) { form.querySelector('[aria-invalid="true"]').focus(); return; }
        remember();
        setBusy(true);
        submit.textContent = 'Recording...';
        let saved = false;
        try {
            const response = await fetch(form.action, { method: 'POST', headers, body: new FormData(form) });
            const data = await response.json();
            if (!response.ok || !data.ok) {
                const text = data.message || 'Restock could not be recorded.';
                const field = /[Pp]urchase cost/.test(text) ? 'purchase_cost' : /Restock quantity/.test(text) ? 'quantity' : /Restock notes/.test(text) ? 'notes' : null;
                if (field) { fieldError(field, text); form.elements[field].focus(); } else showMessage(text);
                return;
            }
            saved = true;
            drafts.delete(form.elements.ingredient_id.value);
            loaded = false;
            dialog.close();
            notice.textContent = data.message;
            notice.hidden = false;
            notice.dataset.error = 'false';
            await refreshInventory();
        } catch {
            if (saved) {
                notice.textContent = 'Restock recorded. Refresh Inventory to see updated quantities; do not record it again.';
                notice.dataset.error = 'true';
            } else {
                showMessage('The result could not be confirmed. Check Restocking History before retrying. Your values and request token have been kept.');
            }
        } finally {
            setBusy(false);
            submit.textContent = 'Record Restock';
            if (saved) {
                const row = document.querySelector('[data-restock-ingredient="' + form.elements.ingredient_id.value + '"]');
                if (row) row.focus();
            }
        }
    });
    if (Number(dialog.dataset.initialIngredient) > 0) open(dialog.dataset.initialIngredient);
});
