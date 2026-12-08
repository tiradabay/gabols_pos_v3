(() => {
    'use strict';
    const form = document.querySelector('.gcash-confirm-form');
    if (form) {
        const reference = form.querySelector('[name="gcash_reference"]');
        const acknowledged = form.querySelector('[name="merchant_verified"]');
        const button = form.querySelector('[data-confirm-gcash]');
        const status = form.querySelector('[data-gcash-confirm-status]');
        const validReference = () => /^[A-Z0-9-]{6,100}$/.test(reference.value.trim().toUpperCase());
        const update = () => {
            const reviewReady = form.dataset.reviewBlocked !== 'true' && form.dataset.reviewVerified === 'true';
            const ready = reviewReady && validReference() && acknowledged.checked;
            button.disabled = !ready || form.dataset.submitting === 'true';
            status.textContent = !reviewReady ? 'Review and verify the current GCash payment details before continuing.'
                : ready ? 'Merchant verification acknowledged. Confirm only after checking the actual transaction.'
                : 'Enter a valid reference and acknowledge merchant verification to continue.';
            return ready;
        };
        reference.addEventListener('input', update);
        reference.addEventListener('blur', () => { reference.value = reference.value.trim().toUpperCase(); update(); });
        acknowledged.addEventListener('change', update);
        form.addEventListener('gcash-review-state', update);
        form.addEventListener('submit', event => {
            if (form.dataset.submitting === 'true' || !update()) {
                event.preventDefault();
                if (!validReference()) reference.focus(); else if (!acknowledged.checked) acknowledged.focus();
                return;
            }
            reference.value = reference.value.trim().toUpperCase();
            // Keep all verification fields enabled so the normal POST includes the acknowledgement.
            form.dataset.submitting = 'true';
            button.disabled = true;
            button.setAttribute('aria-busy', 'true');
            status.textContent = 'Confirming in the POS. If interrupted, check Payment History and merchant history before retrying.';
        });
        window.addEventListener('pageshow', () => {
            form.dataset.submitting = 'false';
            button.removeAttribute('aria-busy');
            acknowledged.checked = false;
            update();
        });
        update();
    }
    if (form && form.dataset.gcashReviewUrl) {
        const instruction = document.querySelector('[data-physical-qr-instruction]');
        const warning = document.querySelector('[data-gcash-review-warning]');
        let checking = false;
        const notify = () => form.dispatchEvent(new Event('gcash-review-state'));
        const invalidate = () => { form.dataset.reviewVerified = 'false'; if (instruction) instruction.hidden = true; notify(); };
        const block = () => {
            invalidate();
            form.dataset.reviewBlocked = 'true';
            form.querySelector('[name="merchant_verified"]').checked = false;
            if (warning) {
                warning.querySelector('[data-gcash-review-message]').textContent = 'This checkout review can no longer be verified. Review the current order and Amount Due before confirming payment.';
                warning.hidden = false;
                warning.focus();
            }
            notify();
        };
        const verify = async () => {
            if (checking || form.dataset.reviewBlocked === 'true' || document.visibilityState === 'hidden') return;
            checking = true;
            const abort = new AbortController();
            const timeout = window.setTimeout(() => abort.abort(), 8000);
            try {
                const url = new URL(form.dataset.gcashReviewUrl, window.location.href);
                if (url.origin !== window.location.origin) throw new Error('Invalid review URL.');
                // HEAD checks the saved order fingerprint and issued review token, without any QR dependency.
                const response = await window.fetch(url.href, { method: 'HEAD', credentials: 'same-origin',
                    cache: 'no-store', redirect: 'error', signal: abort.signal });
                if (!response.ok) { block(); return; }
                form.dataset.reviewVerified = 'true'; if (instruction) instruction.hidden = false; notify();
            } catch (_) { block(); }
            finally { window.clearTimeout(timeout); checking = false; }
        };
        const recheck = () => { invalidate(); verify(); };
        window.addEventListener('focus', recheck);
        let timer = null;
        const startChecks = () => { if (timer === null) timer = window.setInterval(verify, 5000); };
        window.addEventListener('pageshow', () => { startChecks(); recheck(); });
        document.addEventListener('visibilitychange', () => { invalidate(); if (document.visibilityState !== 'hidden') verify(); });
        // Invalidate stale visible tabs promptly and on every return; never refresh or confirm automatically.
        startChecks();
        window.addEventListener('pagehide', () => { invalidate(); window.clearInterval(timer); timer = null; });
        verify();
    }
    document.querySelector('[data-gcash-reprint]')?.addEventListener('click', event => {
        const link = event.currentTarget;
        const url = new URL(link.href, window.location.href);
        if (url.origin !== window.location.origin) { event.preventDefault(); return; }
        // Print the existing saved receipt; this page never generates another receipt or payment.
        const receipt = window.open(url.href, '_blank');
        if (!receipt) return; // The normal link still opens the saved receipt if popups are blocked.
        event.preventDefault();
        receipt.opener = null;
        receipt.addEventListener('load', () => { receipt.focus(); receipt.print(); }, { once: true });
    });
})();
