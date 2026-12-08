'use strict';
// Admin Add Ingredient only. The server repeats every check before entering the save transaction.
document.addEventListener('DOMContentLoaded', () => {
    const dialog = document.getElementById('ingredient-dialog');
    const form = dialog?.querySelector('.ingredient-dialog-form');
    if (!form) return;
    const fields = Object.fromEntries(['name','unit','current_quantity','initial_purchase_cost','minimum_quantity']
        .map(name => [name, form.querySelector('[name="' + name + '"]')]));
    const id = form.querySelector('[name="ingredient_id"]');
    const messages = Object.fromEntries(Object.keys(fields).map(name => [name, form.querySelector('[data-ingredient-error="' + name + '"]')]));
    if (!id || Object.values(fields).some(field => !field) || Object.values(messages).some(message => !message)) return;
    const isAdd = () => id.value === '0' || id.value === '';
    let attempted = Object.values(fields).some(field => field.getAttribute('aria-invalid') === 'true');
    const validate = () => {
        const errors = {};
        const labels = {name:'Ingredient Name',unit:'Unit',current_quantity:'Initial Quantity',initial_purchase_cost:'Purchase Cost',minimum_quantity:'Minimum Stock Threshold'};
        for (const [key,label] of Object.entries(labels)) {
            if (fields[key].value.trim() === '') errors[key] = key === 'unit' ? 'Please select a unit.' : label + ' is required.';
        }
        if (!errors.name && fields.name.value.trim().length > 150) errors.name = 'Ingredient Name must be 150 characters or fewer.';
        if (!errors.unit && !['g','kg','mL','L','pcs'].includes(fields.unit.value.trim())) errors.unit = 'Please select a valid unit.';
        for (const key of ['current_quantity','minimum_quantity']) {
            if (!errors[key] && !/^\d{1,9}(?:\.\d{1,3})?$/.test(fields[key].value.trim())) errors[key] = labels[key] + ' must be 0 or greater, with at most 3 decimal places.';
        }
        if (!errors.initial_purchase_cost && !/^\d{1,12}(?:\.\d{1,2})?$/.test(fields.initial_purchase_cost.value.trim())) errors.initial_purchase_cost = 'Purchase Cost must be 0 or greater, with at most 2 decimal places.';
        if (!errors.current_quantity && !errors.initial_purchase_cost) {
            const quantity = Number(fields.current_quantity.value.trim());
            const cost = Number(fields.initial_purchase_cost.value.trim());
            if (quantity === 0 && cost !== 0) errors.initial_purchase_cost = 'Purchase cost must be zero when stock quantity is zero.';
        }
        return errors;
    };
    const show = (key, message = '') => {
        messages[key].textContent = message;
        fields[key].setAttribute('aria-invalid', message ? 'true' : 'false');
    };
    form.addEventListener('submit', event => {
        if (!isAdd()) return;
        attempted = true;
        const errors = validate();
        Object.keys(fields).forEach(key => show(key, errors[key]));
        const first = Object.keys(errors)[0];
        if (first) { event.preventDefault(); fields[first].focus(); }
    });
    for (const [key, field] of Object.entries(fields)) {
        const update = () => {
            if (!isAdd() || !attempted) return;
            const errors = validate();
            show(key, errors[key]);
            if (['current_quantity','initial_purchase_cost'].includes(key)) show('initial_purchase_cost', errors.initial_purchase_cost);
        };
        field.addEventListener('input', update);
        field.addEventListener('change', update);
    }
    document.getElementById('open-add-ingredient')?.addEventListener('click', () => {
        // Runs after the existing modal opener; a fresh Add must not inherit Edit defaults/errors.
        for (const key of ['name','unit','current_quantity','initial_purchase_cost','minimum_quantity']) {
            fields[key].value = '';
            show(key);
        }
        fields.current_quantity.disabled = false;
        fields.initial_purchase_cost.disabled = false;
        fields.initial_purchase_cost.required = true;
        fields.minimum_quantity.type = 'text';
        form.noValidate = true;
        attempted = false;
    });
    if (isAdd()) {
        form.noValidate = true;
        Object.values(fields).find(field => field.getAttribute('aria-invalid') === 'true')?.focus();
    }
});
