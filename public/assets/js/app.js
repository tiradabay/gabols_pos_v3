document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('.nav-item').forEach((item) => {
        item.addEventListener('click', (event) => {
            if (item.getAttribute('href') === '#') {
                event.preventDefault();
            }
        });
    });

    const appShell = document.querySelector('.app-shell');
    const sidebar = appShell?.querySelector('.app-sidebar');
    const sidebarToggle = appShell?.querySelector('.sidebar-toggle');
    const sidebarBackdrop = appShell?.querySelector('.sidebar-backdrop');
    if (sidebar instanceof HTMLElement && sidebarToggle instanceof HTMLButtonElement
        && sidebarBackdrop instanceof HTMLButtonElement) {
        const setSidebarOpen = (open) => {
            sidebar.classList.toggle('is-open', open);
            sidebarToggle.setAttribute('aria-expanded', String(open));
            sidebarToggle.setAttribute('aria-label', open ? 'Close navigation' : 'Open navigation');
            sidebarBackdrop.hidden = !open;
            if (open) {
                sidebar.querySelector('.sidebar-nav a[href]:not([href="#"])')?.focus();
            } else {
                sidebarToggle.focus();
            }
        };

        sidebarToggle.addEventListener('click', () => {
            setSidebarOpen(sidebarToggle.getAttribute('aria-expanded') !== 'true');
        });
        sidebarBackdrop.addEventListener('click', () => setSidebarOpen(false));
        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && sidebar.classList.contains('is-open')) {
                setSidebarOpen(false);
            }
        });
        sidebar.querySelectorAll('.sidebar-nav a[href]:not([href="#"])').forEach((link) => {
            link.addEventListener('click', () => setSidebarOpen(false));
        });
    }

    document.querySelectorAll('[data-open-recipe]').forEach((openButton) => {
        const dialogId = openButton.getAttribute('data-open-recipe');
        const dialog = dialogId ? document.getElementById(dialogId) : null;
        if (!(dialog instanceof HTMLDialogElement)) {
            return;
        }

        const form = dialog.querySelector('[data-recipe-form]');
        const components = dialog.querySelector('[data-recipe-components]');
        const picker = dialog.querySelector('[data-recipe-picker]');
        const addButton = dialog.querySelector('[data-recipe-add]');
        const completeInput = dialog.querySelector('[data-recipe-complete]');
        const status = dialog.querySelector('[data-recipe-status]');
        const error = dialog.querySelector('[data-recipe-error]');
        if (!(form instanceof HTMLFormElement) || !(components instanceof HTMLTableSectionElement)
            || !(picker instanceof HTMLSelectElement) || !(addButton instanceof HTMLButtonElement)
            || !(completeInput instanceof HTMLInputElement) || !(status instanceof HTMLElement)
            || !(error instanceof HTMLElement)) {
            return;
        }

        const initialComponents = components.innerHTML;
        let opener = null;
        const recipeRows = () => [...components.querySelectorAll('[data-recipe-row]')];
        const showError = (message) => {
            error.textContent = message;
            error.hidden = false;
        };
        const clearError = () => {
            error.textContent = '';
            error.hidden = true;
        };
        const updateStatus = () => {
            const rows = recipeRows();
            const invalidRow = rows.some((row) =>
                row.dataset.ingredientActive === 'false'
                || !row.querySelector('input[type="number"]')?.checkValidity()
            );
            if (completeInput.checked && (rows.length === 0 || invalidRow)) {
                completeInput.checked = false;
                showError(rows.length === 0
                    ? 'Add at least one ingredient before marking this recipe complete.'
                    : 'Use active ingredients and positive quantities before marking this recipe complete.');
            }
            const complete = completeInput.checked && rows.length > 0;
            status.textContent = complete ? 'Complete' : 'Not Configured';
            status.classList.toggle('status-active', complete);
            status.classList.toggle('status-warning', !complete);
        };
        const updatePicker = () => {
            const selectedIds = new Set(recipeRows().map((row) => row.dataset.ingredientId));
            [...picker.options].forEach((option) => {
                if (option.value !== '') {
                    option.hidden = selectedIds.has(option.value);
                    option.disabled = selectedIds.has(option.value);
                }
            });
            if (picker.selectedOptions[0]?.disabled) {
                picker.value = '';
            }
        };
        const makeRecipeRow = (id, name, unit, quantity, active) => {
            const row = document.createElement('tr');
            row.dataset.recipeRow = '';
            row.dataset.ingredientId = id;
            row.dataset.ingredientActive = active ? 'true' : 'false';

            const ingredientCell = document.createElement('td');
            const ingredientName = document.createElement('strong');
            ingredientName.textContent = name;
            const ingredientUnit = document.createElement('small');
            ingredientUnit.textContent = active ? unit : `${unit} · Inactive`;
            ingredientCell.append(ingredientName, ingredientUnit);

            const quantityCell = document.createElement('td');
            const quantityInput = document.createElement('input');
            quantityInput.type = 'number';
            quantityInput.name = `ingredient_quantities[${id}]`;
            quantityInput.min = '0.001';
            quantityInput.max = '999999999.999';
            quantityInput.step = '0.001';
            quantityInput.required = true;
            quantityInput.value = quantity;
            quantityInput.setAttribute('aria-label', `Required quantity per serving for ${name}`);
            quantityCell.append(quantityInput);

            const actionCell = document.createElement('td');
            const removeButton = document.createElement('button');
            removeButton.type = 'button';
            removeButton.className = 'small-button recipe-remove-ingredient';
            removeButton.textContent = 'Remove';
            actionCell.append(removeButton);
            row.append(ingredientCell, quantityCell, actionCell);
            return row;
        };
        const syncEmptyMessage = () => {
            const emptyRow = components.querySelector('[data-recipe-empty]');
            if (recipeRows().length === 0 && !emptyRow) {
                const row = document.createElement('tr');
                row.dataset.recipeEmpty = '';
                const cell = document.createElement('td');
                cell.colSpan = 3;
                cell.textContent = 'No ingredients have been added to this recipe.';
                row.append(cell);
                components.append(row);
            } else if (recipeRows().length > 0) {
                emptyRow?.remove();
            }
        };

        openButton.addEventListener('click', () => {
            opener = openButton;
            dialog.dataset.dirty = 'false';
            clearError();
            dialog.showModal();
            dialog.querySelector('input[type="number"]')?.focus();
        });
        form.addEventListener('input', (event) => {
            dialog.dataset.dirty = 'true';
            clearError();
            if (event.target !== completeInput) {
                updateStatus();
            }
        });
        form.addEventListener('change', (event) => {
            dialog.dataset.dirty = 'true';
            clearError();
            if (event.target !== completeInput) {
                updateStatus();
            }
        });
        addButton.addEventListener('click', () => {
            const option = picker.selectedOptions[0];
            const id = Number(picker.value);
            if (!option || !Number.isInteger(id) || id < 1 || option.disabled) {
                showError('Select an active ingredient not already used in this variant.');
                return;
            }

            components.querySelector('[data-recipe-empty]')?.remove();
            components.append(makeRecipeRow(id.toString(), option.dataset.name ?? option.textContent.trim(), option.dataset.unit ?? '', '', true));
            picker.value = '';
            dialog.dataset.dirty = 'true';
            clearError();
            updatePicker();
            updateStatus();
            components.querySelector(`[data-ingredient-id="${id}"] input`)?.focus();
        });
        components.addEventListener('click', (event) => {
            if (!(event.target instanceof Element)) {
                return;
            }
            const removeButton = event.target.closest('.recipe-remove-ingredient');
            if (!removeButton) {
                return;
            }
            removeButton.closest('[data-recipe-row]')?.remove();
            dialog.dataset.dirty = 'true';
            clearError();
            syncEmptyMessage();
            updatePicker();
            updateStatus();
        });
        const completionError = () => {
            const rows = recipeRows();
            if (rows.length === 0) {
                return 'Add at least one ingredient before marking this recipe complete.';
            }
            if (rows.some((row) => row.dataset.ingredientActive === 'false')) {
                return 'Replace inactive ingredients before marking this recipe complete.';
            }
            if (rows.some((row) => !row.querySelector('input[type="number"]')?.checkValidity())) {
                return 'Enter a positive quantity for every ingredient before marking this recipe complete.';
            }
            return '';
        };
        completeInput.addEventListener('click', (event) => {
            if (!completeInput.checked) {
                return;
            }
            const message = completionError();
            if (message !== '') {
                event.preventDefault();
                completeInput.checked = false;
                showError(message);
                updateStatus();
            }
        });
        completeInput.addEventListener('change', () => {
            if (!completeInput.checked) {
                clearError();
                updateStatus();
                return;
            }
            const message = completionError();
            if (message !== '') {
                completeInput.checked = false;
                showError(message);
            } else {
                clearError();
            }
            updateStatus();
        });
        form.addEventListener('submit', (event) => {
            const rows = recipeRows();
            if (completeInput.checked
                && (rows.length === 0
                    || rows.some((row) => row.dataset.ingredientActive === 'false')
                    || rows.some((row) => !row.querySelector('input[type="number"]')?.checkValidity()))) {
                event.preventDefault();
                showError('A complete recipe needs active ingredients and a positive quantity for each ingredient.');
                return;
            }
            dialog.dataset.dirty = 'false';
        });
        dialog.querySelectorAll('[data-recipe-cancel], .recipe-dialog-close').forEach((button) => {
            button.addEventListener('click', () => {
                if (dialog.dataset.dirty === 'true' && !window.confirm('Discard your unsaved recipe changes?')) {
                    return;
                }
                dialog.close();
            });
        });
        dialog.addEventListener('cancel', (event) => {
            if (dialog.dataset.dirty === 'true' && !window.confirm('Discard your unsaved recipe changes?')) {
                event.preventDefault();
            }
        });
        dialog.addEventListener('close', () => {
            if (dialog.dataset.dirty === 'true') {
                components.innerHTML = initialComponents;
                form.reset();
                dialog.dataset.dirty = 'false';
                clearError();
                updatePicker();
                updateStatus();
            }
            if (opener instanceof HTMLButtonElement) {
                opener.focus();
            }
            opener = null;
        });
        updatePicker();
        updateStatus();
    });

    const ingredientDialog = document.getElementById('ingredient-dialog');
    const addIngredientButton = document.getElementById('open-add-ingredient');
    if (!(ingredientDialog instanceof HTMLDialogElement) || !(addIngredientButton instanceof HTMLButtonElement)) {
        return;
    }

    const ingredientForm = ingredientDialog.querySelector('form');
    const ingredientIdInput = ingredientDialog.querySelector('input[name="ingredient_id"]');
    const nameInput = ingredientDialog.querySelector('[data-edit-name]');
    const unitSelect = ingredientDialog.querySelector('[data-edit-unit]');
    const initialQuantityField = ingredientDialog.querySelector('[data-initial-quantity-field]');
    const initialQuantityInput = initialQuantityField.querySelector('input[name="current_quantity"]');
    const currentStockNote = ingredientDialog.querySelector('[data-current-stock-note]');
    const title = document.getElementById('ingredient-dialog-title');

    const closeDialog = () => {
        ingredientDialog.close();
        const url = new URL(window.location.href);
        url.searchParams.delete('add');
        url.searchParams.delete('edit');
        url.searchParams.delete('ingredient');
        window.history.replaceState({}, '', url);
    };

    addIngredientButton.addEventListener('click', () => {
        ingredientForm.reset();
        ingredientIdInput.value = '0';
        nameInput.value = '';
        unitSelect.value = 'g';
        title.textContent = 'Add Ingredient';
        initialQuantityField.hidden = false;
        initialQuantityInput.disabled = false;
        initialQuantityInput.required = true;
        currentStockNote.hidden = true;
        ingredientDialog.showModal();
        nameInput.focus();
    });

    ingredientDialog.querySelectorAll('.dialog-close, .dialog-cancel').forEach((button) => {
        button.addEventListener('click', closeDialog);
    });

    if (ingredientDialog.dataset.open === 'true') {
        ingredientDialog.showModal();
        nameInput.focus();
    }
});
