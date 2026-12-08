(() => {
    'use strict';
    const dialog = document.querySelector('[data-add-product-dialog]');
    const region = document.querySelector('[data-product-page-content]');
    if (!dialog || !region) return;
    const form = dialog.querySelector('form');
    const message = form.querySelector('[data-product-form-message]');
    const controls = [...form.querySelectorAll('[name]:not([type="hidden"])')];
    const listUrl = new URL(form.action); listUrl.pathname = listUrl.pathname.replace(/\/save$/, ''); listUrl.search = '';
    let saving = false, loading = false, mode = 'add', addDraft = null, productTrigger = null, loadController = null;
    const fields = form.querySelector('[data-product-fields]');
    const productTitle = dialog.querySelector('h2');
    const productSubmit = form.querySelector('button[type="submit"]');
    const currentImage = form.querySelector('[data-product-current-image]');
    const savedDetails = form.querySelector('[data-product-saved-details]');
    const setProductMode = next => {
        mode = next; productTitle.textContent = next === 'edit' ? 'Edit Product' : 'Add Product';
        productSubmit.textContent = next === 'edit' ? 'Save Changes' : 'Add Product';
        dialog.querySelector('[data-close-add-product]').setAttribute('aria-label', next === 'edit' ? 'Close Edit Product' : 'Close Add Product');
    };
    const captureDraft = () => controls.map(field => ({name:field.name, value:field.value, files:field.type === 'file' ? field.files : null, label:field.selectedOptions?.[0]?.textContent}));
    const restoreDraft = () => {
        form.reset(); form.elements.product_id.value = '0';
        for (const draft of addDraft || []) {
            const field = form.elements.namedItem(draft.name);
            if (field.type === 'file') field.files = draft.files;
            else {
                if (field.tagName === 'SELECT' && draft.value && ![...field.options].some(option => option.value === draft.value)) field.add(new Option(draft.label, draft.value));
                field.value = draft.value;
            }
        }
    };
    const money = value => new Intl.NumberFormat('en-PH', {style:'currency', currency:'PHP'}).format(Number(value));
    const categoryDialog = document.querySelector('[data-add-category-dialog]');
    const categoryForm = categoryDialog.querySelector('form');
    const categoryMessage = categoryForm.querySelector('[data-category-form-message]');
    const categoryName = categoryForm.elements.name;
    const categorySelect = form.elements.category_id;
    let categorySaving = false;
    const clearErrors = () => {
        form.querySelectorAll('[data-product-field-error]').forEach(node => node.remove());
        controls.forEach(field => { field.removeAttribute('aria-invalid'); field.removeAttribute('aria-describedby'); });
        message.hidden = true; message.textContent = '';
    };
    const showError = (name, text) => {
        const field = controls.find(control => control.name === name);
        if (!field) { message.textContent = text; message.hidden = false; return; }
        const error = document.createElement('span');
        error.className = 'product-field-error'; error.dataset.productFieldError = name; error.id = 'product-error-' + name;
        error.textContent = text; field.closest('label').append(error);
        field.setAttribute('aria-invalid', 'true'); field.setAttribute('aria-describedby', error.id);
    };
    const close = () => { if (!saving) { loadController?.abort(); dialog.close(); } };
    document.addEventListener('click', async event => {
        const trigger = event.target.closest('[data-open-add-product], [data-edit-product]');
        if (!trigger) return;
        event.preventDefault();
        if (saving || loading || categorySaving) return;
        productTrigger = trigger;
        if (trigger.matches('[data-open-add-product]')) {
            if (mode === 'edit') { restoreDraft(); clearErrors(); }
            setProductMode('add'); currentImage.hidden = true; savedDetails.hidden = true;
            fields.disabled = false; productSubmit.disabled = false;
            dialog.showModal(); document.documentElement.classList.add('product-modal-open'); form.elements.name.focus(); return;
        }
        if (mode === 'add') addDraft = captureDraft();
        form.reset(); clearErrors(); setProductMode('edit');
        form.elements.product_id.value = trigger.dataset.editProduct;
        currentImage.hidden = true; currentImage.removeAttribute('src'); savedDetails.hidden = true;
        fields.disabled = true; productSubmit.disabled = true;
        message.textContent = 'Loading product?'; message.hidden = false;
        loading = true; form.setAttribute('aria-busy', 'true');
        dialog.showModal(); document.documentElement.classList.add('product-modal-open');
        const controller = new AbortController(); loadController = controller;
        try {
            const response = await fetch(trigger.href, {credentials:'same-origin', cache:'no-store', signal:controller.signal, headers:{Accept:'application/json', 'X-Gabols-Product-Modal':'1'}});
            if (response.redirected || !response.headers.get('Content-Type')?.includes('application/json')) throw new Error('Product unavailable');
            const result = await response.json();
            if (!response.ok || result.ok !== true || String(result.product?.id) !== trigger.dataset.editProduct || !Array.isArray(result.categories) || !Array.isArray(result.variants)) throw new Error(result.message || 'Product unavailable');
            if (!dialog.open || controller.signal.aborted) return;
            const product = result.product;
            for (const name of ['name', 'description']) form.elements.namedItem(name).value = product[name] ?? '';
            categorySelect.replaceChildren(new Option('Uncategorized', ''), ...result.categories.filter(category => Number(category.is_active) === 1 || String(category.id) === String(product.category_id)).map(category => new Option(category.name + (Number(category.is_active) === 1 ? '' : ' (Inactive)'), String(category.id))));
            categorySelect.value = product.category_id == null ? '' : String(product.category_id);
            if (result.image_url) { currentImage.src = result.image_url; currentImage.alt = product.name + ' ? current image'; currentImage.hidden = false; }
            const badge = savedDetails.querySelector('[data-product-current-status]'), active = Number(product.is_active) === 1;
            badge.textContent = active ? 'Active' : 'Inactive'; badge.className = 'status-badge ' + (active ? 'status-active' : 'status-inactive');
            const rows = result.variants.map(variant => {
                const row = document.createElement('tr');
                for (const text of [[variant.size, variant.flavor].filter(Boolean).join(' / ') || 'Default', money(variant.price), Number(variant.is_active) === 1 ? 'Active' : 'Inactive']) { const cell = document.createElement('td'); cell.textContent = text; row.append(cell); }
                return row;
            });
            if (!rows.length) { const row = document.createElement('tr'), cell = document.createElement('td'); cell.colSpan = 3; cell.textContent = 'No variants configured.'; row.append(cell); rows.push(row); }
            savedDetails.querySelector('[data-product-current-variants]').replaceChildren(...rows);
            savedDetails.hidden = false; fields.disabled = false; productSubmit.disabled = false;
            message.hidden = true; form.elements.name.focus();
        } catch (error) {
            if (!controller.signal.aborted) { message.textContent = 'Could not load this product. Close and try again.'; message.hidden = false; }
        } finally { loading = false; form.removeAttribute('aria-busy'); if (loadController === controller) loadController = null; }
    });
    currentImage.addEventListener('error', () => { currentImage.hidden = true; });
    dialog.querySelectorAll('[data-close-add-product]').forEach(button => button.addEventListener('click', close));
    dialog.addEventListener('cancel', event => { if (saving) event.preventDefault(); else loadController?.abort(); });
    dialog.addEventListener('close', () => {
        document.documentElement.classList.remove('product-modal-open');
        (productTrigger?.isConnected ? productTrigger : document.querySelector('[data-open-add-product]'))?.focus({preventScroll:true});
    });
    const deleteDialog = document.querySelector('[data-delete-category-dialog]');
    const deleteForm = deleteDialog.querySelector('form');
    const deleteMessage = deleteForm.querySelector('[data-delete-category-message]');
    let categoryTrigger = null;
    const clearCategoryErrors = () => {
        categoryMessage.hidden = true;
        categoryForm.querySelectorAll('[aria-invalid]').forEach(field => field.removeAttribute('aria-invalid'));
    };
    document.addEventListener('click', event => {
        const trigger = event.target.closest('[data-open-add-category], [data-edit-category], [data-delete-category]');
        if (!trigger || saving || categorySaving || dialog.open) return;
        categoryTrigger = trigger;
        const row = trigger.closest('[data-category-row]');
        if (trigger.matches('[data-delete-category]')) {
            deleteForm.elements.category_id.value = row.dataset.categoryRow;
            deleteForm.querySelector('[data-delete-category-name]').textContent = row.querySelector('[data-category-name]').textContent;
            deleteForm.querySelector('[data-delete-category-count]').textContent = row.querySelector('[data-category-count]').textContent;
            deleteMessage.hidden = true;
            deleteDialog.showModal();
        } else {
            categoryForm.reset(); clearCategoryErrors();
            const editing = !!row;
            categoryForm.elements.category_id.value = editing ? row.dataset.categoryRow : '0';
            categoryName.value = editing ? row.querySelector('[data-category-name]').textContent : '';
            categoryForm.elements.active.value = editing ? row.querySelector('[data-category-status]').dataset.categoryStatus : '1';
            categoryDialog.querySelector('h2').textContent = editing ? 'Edit Category' : 'Add Category';
            categoryForm.querySelector('button[type="submit"]').textContent = editing ? 'Save Changes' : 'Add Category';
            categoryDialog.querySelector('[data-close-add-category]').setAttribute('aria-label', editing ? 'Close Edit Category' : 'Close Add Category');
            categoryDialog.showModal(); categoryName.focus();
        }
        document.documentElement.classList.add('product-modal-open');
    });
    for (const [popup, selector] of [[categoryDialog, '[data-close-add-category]'], [deleteDialog, '[data-close-delete-category]']]) {
        popup.querySelectorAll(selector).forEach(button => button.addEventListener('click', () => { if (!categorySaving) popup.close(); }));
        popup.addEventListener('cancel', event => { if (categorySaving) event.preventDefault(); });
        popup.addEventListener('close', () => {
            document.documentElement.classList.remove('product-modal-open');
            (categoryTrigger?.isConnected ? categoryTrigger : region.querySelector('[data-open-add-category]'))?.focus();
        });
    }
    const refreshCategories = result => {
        if (!Array.isArray(result.categories) || !Array.isArray(result.category_rows)) throw new Error('Category list unavailable');
        // Keep product draft fields and FileLists intact, including a selected
        // category that became inactive (the server still rejects inactive use).
        document.querySelectorAll('select[name="category_id"]').forEach(select => {
            const previous = select.value, previousText = select.selectedOptions[0]?.textContent || '';
            const active = result.categories.map(category => new Option(category.name, String(category.id)));
            if (previous && !result.categories.some(category => String(category.id) === previous)) {
                active.push(new Option(previousText, previous));
            }
            select.replaceChildren(new Option('Uncategorized', ''), ...active); select.value = previous;
        });
        const selectedId = String(result.created_category_id || '');
        if (categoryForm.elements.category_id.value === '0' && result.categories.some(category => String(category.id) === selectedId)) categorySelect.value = selectedId;
        const cell = (text, attr, value = '') => {
            const node = document.createElement('td'); node.textContent = text;
            if (attr) node.setAttribute(attr, value); return node;
        };
        const rows = result.category_rows.map(category => {
            const row = document.createElement('tr'); row.dataset.categoryRow = String(category.id);
            row.append(cell(category.name, 'data-category-name'));
            const statusCell = cell(''), badge = document.createElement('span');
            const active = Number(category.is_active) === 1;
            badge.className = 'status-badge ' + (active ? 'status-active' : 'status-inactive');
            badge.dataset.categoryStatus = active ? '1' : '0'; badge.textContent = active ? 'Active' : 'Inactive';
            statusCell.append(badge); row.append(statusCell);
            const count = Number(category.product_count);
            row.append(cell(count + (count === 1 ? ' Product' : ' Products'), 'data-category-count', String(count)));
            const actions = cell(''), wrap = document.createElement('div'); wrap.className = 'category-row-actions';
            for (const [label, attr] of [['Edit', 'data-edit-category'], ['Delete', 'data-delete-category']]) {
                const button = document.createElement('button'); button.type = 'button'; button.className = 'text-button';
                button.textContent = label; button.setAttribute(attr, ''); wrap.append(button);
            }
            actions.append(wrap); row.append(actions); return row;
        });
        if (!rows.length) { const row = document.createElement('tr'), empty = cell('No categories yet.'); empty.colSpan = 4; row.append(empty); rows.push(row); }
        region.querySelector('[data-product-category-list]')?.replaceChildren(...rows);
    };
    const submitCategory = async (event, activeForm, popup, errorNode) => {
        event.preventDefault(); if (categorySaving) return;
        if (activeForm === categoryForm) clearCategoryErrors();
        errorNode.hidden = true;
        const error = (text, field) => {
            errorNode.textContent = text; errorNode.hidden = false;
            const control = activeForm.elements.namedItem(field);
            if (control && control.type !== 'hidden') { control.setAttribute('aria-invalid', 'true'); control.focus(); }
        };
        if (activeForm === categoryForm) {
            categoryName.value = categoryName.value.trim();
            if (!categoryName.checkValidity()) { error('Category Name is required (maximum 100 characters).', 'name'); return; }
        }
        const body = new FormData(activeForm);
        categorySaving = true; activeForm.setAttribute('aria-busy', 'true');
        const buttons = [...activeForm.querySelectorAll('button')]; buttons.forEach(button => { button.disabled = true; });
        try {
            const response = await fetch(activeForm.action, {method:'POST', body, credentials:'same-origin', cache:'no-store', headers:{Accept:'application/json', 'X-Gabols-Category-Modal':'1'}});
            if (response.redirected || !response.headers.get('Content-Type')?.includes('application/json')) throw new Error('Unconfirmed category');
            const result = await response.json();
            if (!response.ok || result.ok !== true) {
                const [field, text] = Object.entries(result.errors || {form:result.message})[0] || ['form', 'The category could not be saved.'];
                error(text || result.message, field); return;
            }
            refreshCategories(result); popup.close(); notice(result.message);
        } catch (_) { error('Could not confirm the category change. Check the category list before submitting again.'); }
        finally { categorySaving = false; activeForm.removeAttribute('aria-busy'); buttons.forEach(button => { button.disabled = false; }); }
    };
    categoryForm.addEventListener('submit', event => submitCategory(event, categoryForm, categoryDialog, categoryMessage));
    deleteForm.addEventListener('submit', event => submitCategory(event, deleteForm, deleteDialog, deleteMessage));
    const notice = text => {
        let node = region.querySelector('[data-product-save-notice]');
        if (!node) { node = document.createElement('div'); node.className = 'flash-message success'; node.dataset.productSaveNotice = ''; node.setAttribute('role', 'status'); region.prepend(node); }
        node.textContent = text;
    };
    form.addEventListener('submit', async event => {
        event.preventDefault(); if (saving || loading || fields.disabled) return;
        clearErrors();
        controls.forEach(field => { if (!field.checkValidity()) showError(field.name, field.validationMessage); });
        const invalid = form.querySelector('[aria-invalid="true"]');
        if (invalid) { invalid.focus(); return; }
        const body = new FormData(form);
        saving = true; form.setAttribute('aria-busy', 'true');
        const buttons = [...form.querySelectorAll('button')]; buttons.forEach(button => { button.disabled = true; });
        try {
            const response = await fetch(form.action, {method:'POST', body, credentials:'same-origin', cache:'no-store', headers:{Accept:'application/json', 'X-Gabols-Product-Modal':'1'}});
            if (response.redirected || !response.headers.get('Content-Type')?.includes('application/json')) throw new Error('Unconfirmed save');
            const result = await response.json();
            if (!response.ok || result.ok !== true) {
                Object.entries(result.errors || {form:result.message || 'The product could not be saved.'}).forEach(([field, text]) => showError(field, text));
                message.textContent = result.message || 'The product could not be saved.';
                message.hidden = false;
                (form.querySelector('[aria-invalid="true"]') || message).focus(); return;
            }
            const editing = mode === 'edit', savedId = form.elements.product_id.value;
            const refreshUrl = editing ? new URL(location.href) : new URL(listUrl);
            refreshUrl.searchParams.delete('edit');
            form.reset(); if (!editing) addDraft = null; dialog.close(); notice(result.message);
            // Refresh the existing server-rendered product/category/variant controls,
            // never recreate catalog rows or retry the completed save.
            try {
                const refreshed = await fetch(refreshUrl, {credentials:'same-origin', cache:'no-store'});
                const doc = new DOMParser().parseFromString(await refreshed.text(), 'text/html');
                const content = doc.querySelector('[data-product-page-content]');
                if (!refreshed.ok || refreshed.redirected || !content) throw new Error('List unavailable');
                region.replaceChildren(...[...content.childNodes].map(node => document.importNode(node, true)));
                history.replaceState(history.state, '', refreshUrl.href); notice(result.message);
                (editing ? [...region.querySelectorAll('[data-edit-product]')].find(button => button.dataset.editProduct === savedId) : region.querySelector('[data-open-add-product]'))?.focus({preventScroll:true});
            } catch (_) { notice('Product saved. Refresh Product List to see the updated list.'); }
        } catch (_) {
            showError('form', 'Could not confirm whether the product was saved. Check Product List before submitting again.');
        } finally {
            saving = false; form.removeAttribute('aria-busy'); buttons.forEach(button => { button.disabled = false; });
        }
    });
})();
