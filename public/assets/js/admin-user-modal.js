(() => {
    const add = document.getElementById('add-user-dialog');
    const edit = document.getElementById('edit-user-dialog');
    const remove = document.getElementById('delete-user-dialog');
    if (!add || !edit || !remove || typeof add.showModal !== 'function') return;

    const open = (dialog) => {
        if (!dialog.open) dialog.showModal();
        dialog.querySelector('input:not([type="hidden"]):not(:disabled)')?.focus();
    };
    const clearErrors = (dialog) => {
        dialog.querySelectorAll('[role="alert"]').forEach((alert) => { alert.hidden = true; });
    };
    [add, edit, remove].forEach((dialog) => {
        dialog.querySelectorAll('[data-close-user-dialog]').forEach((button) => {
            button.addEventListener('click', () => dialog.close());
        });
        dialog.addEventListener('click', (event) => {
            if (event.target !== dialog) return;
            const bounds = dialog.getBoundingClientRect();
            if (event.clientX < bounds.left || event.clientX > bounds.right || event.clientY < bounds.top || event.clientY > bounds.bottom) dialog.close();
        });
        dialog.addEventListener('close', () => {
            dialog.querySelectorAll('input[type="password"]').forEach((field) => { field.value = ''; });
            clearErrors(dialog);
        });
        if (dialog.dataset.openOnLoad === 'true') open(dialog);
    });

    document.querySelector('[data-open-user-dialog]')?.addEventListener('click', () => open(add));
    document.querySelectorAll('[data-edit-user]').forEach((button) => {
        button.addEventListener('click', () => {
            edit.querySelectorAll('form').forEach((form) => form.reset());
            clearErrors(edit);
            edit.querySelectorAll('[name="user_id"]').forEach((field) => { field.value = button.dataset.userId; });
            const form = document.getElementById('edit-user-form');
            ['full_name', 'username', 'role_id', 'is_active'].forEach((name) => {
                const key = {full_name: 'fullName', username: 'username', role_id: 'roleId', is_active: 'isActive'}[name];
                form.elements.namedItem(name).value = button.dataset[key];
            });
            const locked = button.dataset.adminLocked === 'true';
            form.elements.namedItem('role_id').hidden = locked;
            form.elements.namedItem('is_active').hidden = locked;
            form.querySelectorAll('[data-locked-admin-field]').forEach((field) => { field.hidden = !locked; });
            const recovery = document.getElementById('administrator-recovery-email');
            if (recovery) {
                const visible = locked && recovery.dataset.administratorId === button.dataset.userId;
                recovery.hidden = !visible;
                const email = recovery.querySelector('[name="recovery_email"]');
                email.disabled = !visible;
                email.value = recovery.dataset.emailValue || '';
            }
            open(edit);
        });
    });
    document.querySelectorAll('[data-delete-user]').forEach((button) => {
        button.addEventListener('click', () => {
            if (button.disabled) return;
            remove.querySelector('form').reset();
            clearErrors(remove);
            remove.querySelector('[name="user_id"]').value = button.dataset.userId;
            remove.querySelector('[data-delete-user-name]').textContent = button.dataset.fullName;
            remove.querySelector('[type="submit"]').disabled = false;
            open(remove);
        });
    });
})();
