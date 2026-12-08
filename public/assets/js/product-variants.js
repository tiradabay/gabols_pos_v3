(() => {
    'use strict';
    const drafts = new Map();
    let busy = false;
    const rows = panel => [...panel.querySelectorAll('[data-variant-product]')];
    const remember = row => {
        const form = row.querySelector('.variant-row-form');
        drafts.set(form.elements.variant_id.value, {flavor:form.elements.flavor.value, price:form.elements.price.value});
    };
    const choose = (row, id) => {
        const variant = JSON.parse(row.dataset.configuredVariants).find(item => String(item.id) === String(id));
        if (!variant || String(variant.product_id) !== row.dataset.variantProduct) return;
        const form = row.querySelector('.variant-row-form'), draft = drafts.get(String(variant.id));
        row.querySelector('[data-variant-picker]').value = String(variant.id);
        form.elements.variant_id.value = String(variant.id);
        form.elements.size.value = variant.size;
        form.elements.flavor.value = draft?.flavor ?? variant.flavor;
        form.elements.price.value = draft?.price ?? variant.price;
        const active = Number(variant.is_active) === 1, badge = row.querySelector('[data-variant-status]');
        badge.textContent = active ? 'Active' : 'Inactive';
        badge.className = 'status-badge ' + (active ? 'status-active' : 'status-inactive');
        const status = row.querySelector('[data-variant-status-form]');
        status.elements.variant_id.value = String(variant.id);
        status.elements.active.value = active ? '0' : '1';
        status.querySelector('button').textContent = active ? 'Deactivate' : 'Activate';
        row.querySelectorAll('[aria-invalid]').forEach(field => field.removeAttribute('aria-invalid'));
    };
    document.addEventListener('change', event => {
        const picker = event.target.closest('[data-variant-picker]');
        if (!picker || busy) return;
        const row = picker.closest('[data-variant-product]');
        remember(row); choose(row, picker.value);
    });
    const notify = (panel, text, error = false) => {
        const message = panel.querySelector('[data-variant-message]');
        message.textContent = text; message.hidden = false;
        message.classList.toggle('is-error', error);
        message.setAttribute('role', error ? 'alert' : 'status');
    };
    document.addEventListener('submit', async event => {
        const form = event.target;
        if (!form.matches('.variant-create-form, .variant-row-form, [data-variant-status-form]')) return;
        let panel = form.closest('[data-product-variants-panel]');
        if (!panel) return;
        event.preventDefault(); if (busy) return;
        const data = new FormData(form), creating = form.matches('.variant-create-form'), statusOnly = form.matches('[data-variant-status-form]');
        const selections = new Map(rows(panel).map(row => [row.dataset.variantProduct, row.querySelector('.variant-row-form').elements.variant_id.value]));
        rows(panel).forEach(remember);
        const createDraft = new FormData(panel.querySelector('.variant-create-form'));
        busy = true; panel.setAttribute('aria-busy', 'true');
        panel.querySelectorAll('[aria-invalid]').forEach(field => field.removeAttribute('aria-invalid'));
        const controls = [...panel.querySelectorAll('input:not([type="hidden"]), select, button')];
        controls.forEach(control => { control.disabled = true; });
        try {
            const response = await fetch(form.action, {method:'POST', body:data, credentials:'same-origin', cache:'no-store', headers:{Accept:'application/json', 'X-Gabols-Variant-Table':'1'}});
            if (response.redirected || !response.headers.get('Content-Type')?.includes('application/json')) throw new Error('Unconfirmed save');
            const result = await response.json();
            if (!response.ok || result.ok !== true) {
                notify(panel, result.message || 'The variant could not be saved.', true);
                for (const field of Object.keys(result.errors || {})) {
                    const input = form.elements.namedItem(field === 'base_price' ? 'price' : field);
                    if (input && input.type !== 'hidden') input.setAttribute('aria-invalid', 'true');
                }
                return;
            }
            if (!creating && !statusOnly) drafts.delete(String(data.get('variant_id')));
            // Refresh only existing server-rendered controls; saving remains in
            // the original authenticated, CSRF-protected variant endpoints.
            try {
                const refresh = await fetch(location.href, {credentials:'same-origin', cache:'no-store'});
                const doc = new DOMParser().parseFromString(await refresh.text(), 'text/html');
                const replacement = doc.querySelector('[data-product-variants-panel]');
                if (!refresh.ok || refresh.redirected || !replacement) throw new Error('List unavailable');
                panel.replaceChildren(...[...replacement.childNodes].map(node => document.importNode(node, true)));
                const productId = String(data.get('product_id') || ''), variantId = String(data.get('variant_id') || '');
                for (const row of rows(panel)) {
                    const variants = JSON.parse(row.dataset.configuredVariants);
                    let selected = selections.get(row.dataset.variantProduct);
                    if (creating && row.dataset.variantProduct === productId) {
                        selected = String(variants.find(item => item.size === data.get('size') && item.flavor === String(data.get('flavor')).trim())?.id || '');
                    } else if (!creating && variants.some(item => String(item.id) === variantId)) selected = variantId;
                    choose(row, selected || variants[0].id);
                }
                if (!creating) {
                    const create = panel.querySelector('.variant-create-form');
                    for (const [name, value] of createDraft) {
                        if (name !== 'csrf_token' && create.elements.namedItem(name)) create.elements.namedItem(name).value = value;
                    }
                }
                // Keep the Product List variant count in step with Add Variant.
                const currentList = document.querySelector('.products-overview-grid .management-list');
                const updatedList = doc.querySelector('.products-overview-grid .management-list');
                if (currentList && updatedList) currentList.replaceChildren(...[...updatedList.childNodes].map(node => document.importNode(node, true)));
                notify(panel, result.message);
            } catch (_) {
                notify(panel, 'Variant saved. Refresh Product Variants to see the update.');
            }
        } catch (_) {
            notify(panel, 'Could not confirm the variant change. Check Product Variants before submitting again.', true);
        } finally {
            busy = false; panel.removeAttribute('aria-busy');
            controls.forEach(control => { control.disabled = false; });
        }
    });
})();
