(() => {
    'use strict';
    const dialog = document.getElementById('logout-confirmation');
    if (!dialog) return;
    const confirm = dialog.querySelector('[data-confirm-logout]');
    let pendingForm = null;
    let approvedForm = null;
    let opener = null;
    let submitting = false;
    const cancel = () => {
        if (submitting) return;
        pendingForm = null;
        dialog.close();
        if (opener?.isConnected) {
            const menu = opener.closest('details');
            (menu && !menu.open ? menu.querySelector('summary') : opener)?.focus();
        }
    };
    dialog.querySelectorAll('[data-cancel-logout]').forEach(button => button.addEventListener('click', cancel));
    dialog.addEventListener('cancel', event => { event.preventDefault(); cancel(); });
    document.addEventListener('submit', event => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement) || !form.matches('.logout-form')) return;
        if (approvedForm === form) { approvedForm = null; return; }
        event.preventDefault();
        if (submitting || dialog.open) return;
        pendingForm = form;
        opener = event.submitter || form.querySelector('[type="submit"]');
        dialog.showModal();
        dialog.querySelector('.logout-confirmation__actions [data-cancel-logout]').focus();
    });
    confirm.addEventListener('click', () => {
        if (submitting || !pendingForm?.isConnected) return;
        submitting = true;
        approvedForm = pendingForm;
        dialog.querySelectorAll('button').forEach(button => { button.disabled = true; });
        // Submit the original rendered form: existing endpoint, POST and CSRF remain untouched.
        HTMLFormElement.prototype.requestSubmit.call(pendingForm);
    });
    window.addEventListener('pageshow', () => {
        pendingForm = null;
        approvedForm = null;
        submitting = false;
        if (dialog.open) dialog.close();
        dialog.querySelectorAll('button').forEach(button => { button.disabled = false; });
    });
})();
