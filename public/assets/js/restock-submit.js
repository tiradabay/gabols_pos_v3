'use strict';
// Secondary UX only; the database token remains authoritative for retries.
document.addEventListener('DOMContentLoaded', () => {
    const form = document.querySelector('.restock-inline-form');
    if (!form) return;
    const button = form.querySelector('button[type="submit"]');
    form.addEventListener('submit', event => {
        if (!form.checkValidity()) return;
        if (form.dataset.submitting === 'true') { event.preventDefault(); return; }
        form.dataset.submitting = 'true';
        button.disabled = true;
        button.textContent = 'Processing…';
    });
    window.addEventListener('pageshow', () => {
        delete form.dataset.submitting;
        button.disabled = false;
        button.textContent = 'Record Restock';
    });
});
