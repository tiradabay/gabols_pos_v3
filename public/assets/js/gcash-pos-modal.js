(() => {
    'use strict';
    window.GabolsGCashModal = {
        create(form, onReview, onClose, method = 'GCash') {
            const key = method.toLowerCase();
            const dialog = document.querySelector('[data-' + key + '-payment-dialog]');
            if (!dialog) return null;
            const frame = dialog.querySelector('[data-' + key + '-payment-frame]');
            const closeButton = dialog.querySelector('[data-close-' + key + '-dialog]');
            const status = dialog.querySelector('[data-' + key + '-dialog-status]');
            const footer = dialog.querySelector('[data-cash-dialog-footer], [data-gcash-dialog-footer]');
            let busy = false, completed = false;
            let handingOff = false;
            let observer = null;
            const setBusy = value => { busy = value; closeButton.disabled = value; footer?.querySelectorAll('button').forEach(button => { button.disabled = value; }); };
            const resetTarget = () => {
                form.removeAttribute('target');
                form.querySelector('[data-modal-gcash-method]')?.remove();
                form.dataset.submitting = 'false';
                form.querySelector('[data-save-order]')?.removeAttribute('aria-busy');
            };
            const close = () => { if (!busy) dialog.close(); };
            window.GabolsPosReceipt?.register(frame, () => {
                completed = true; handingOff = true;
                observer?.disconnect(); setBusy(false);
                frame.hidden = true;
                dialog.close();
            });
            closeButton.addEventListener('click', close);
            footer?.querySelectorAll('button').forEach(button => button.addEventListener('click', close));
            dialog.addEventListener('cancel', event => { event.preventDefault(); close(); });
            dialog.addEventListener('close', () => {
                observer?.disconnect();
                if (footer) footer.hidden = true;
                resetTarget();
                frame.src = 'about:blank'; // Dispose the existing review's passive polling.
                if (handingOff) return; // The separate POS receipt now owns the completed sale.
                if (completed) {
                    // A completed order cannot become another editable cart.
                    window.location.assign(new URL(form.action).pathname.replace(/\/orders\/save$/, '/pos'));
                    return;
                }
                onClose();
                document.querySelector('[data-cash-checkout-submit]')?.focus();
            });
            frame.addEventListener('load', () => {
                if (!dialog.open) return;
                try {
                    if (frame.contentWindow.location.href === 'about:blank') return;
                    resetTarget();
                    setBusy(false);
                    const doc = frame.contentDocument;
                    const review = doc.querySelector('#gcash-pos-order-state, #cash-pos-order-state');
                    const success = doc.querySelector('[data-gcash-success]');
                    if (success) {
                        const receipt = doc.querySelector('[data-gcash-receipt]');
                        const orderId = Number(new URL(frame.contentWindow.location.href).searchParams.get('order_id'));
                        if (!window.GabolsPosReceipt?.open(frame, {order_id:orderId,
                            payment_id:Number(success.dataset.paymentId), receipt_url:receipt?.href})) {
                            throw new Error('Saved receipt unavailable.');
                        }
                        return;
                    }
                    // Same endpoints and complete server-rendered form: no copied confirmation logic.
                    doc.body.classList.add(key + '-modal-embedded');
                    completed = !!success;
                    frame.hidden = false;
                    status.hidden = true;
                    let lastReview = null;
                    const boundLinks = new WeakSet();
                    const syncPresentation = () => {
                        const cashForm = doc.querySelector('[data-cash-payment-form]');
                        completed = completed || cashForm?.dataset.completed === 'true';
                        if (cashForm) setBusy(!completed && cashForm.dataset.submitting === 'true');
                        if (footer) footer.hidden = !(cashForm || doc.querySelector('.gcash-confirm-form')) || completed;
                        const state = doc.querySelector('#gcash-pos-order-state, #cash-pos-order-state');
                        if (!completed && state && state !== lastReview) {
                            lastReview = state;
                            const saved = JSON.parse(state.textContent);
                            const referenceLabel = dialog.querySelector('[data-cash-dialog-reference], [data-gcash-dialog-reference]');
                            if (referenceLabel) referenceLabel.textContent = saved.order_reference;
                            onReview(saved);
                        }
                        const eyebrow = dialog.querySelector('[data-cash-dialog-eyebrow]');
                        if (eyebrow) eyebrow.textContent = 'Order · ' + (completed ? 'Paid' : 'Pending');
                        doc.querySelectorAll('a').forEach(link => {
                            if (boundLinks.has(link)) return;
                            boundLinks.add(link);
                            const url = new URL(link.href);
                            const isEdit = url.pathname.endsWith('/pos') && url.searchParams.has('edit');
                            const isBrand = link.classList.contains('payment-brand');
                            if (isEdit || isBrand || url.pathname.endsWith('/pos')) {
                                link.addEventListener('click', event => { event.preventDefault(); close(); });
                            } else if (!/\/checkout(?:\/gcash)?$/.test(url.pathname)) {
                                link.target = '_blank'; link.rel = 'noopener';
                            }
                        });
                    };
                    syncPresentation();
                    // Cash refreshes stale reviews and inserts its saved receipt without navigation.
                    // Observe presentation state only; its existing cash/token/retry logic stays intact.
                    observer?.disconnect();
                    observer = new MutationObserver(syncPresentation);
                    observer.observe(doc.body, {childList:true, subtree:true, attributes:true,
                        attributeFilter:['data-completed', 'data-submitting']});
                    doc.querySelector('.gcash-confirm-form')?.addEventListener('submit', event => {
                        if (event.defaultPrevented) return;
                        setBusy(true);
                        status.textContent = 'Confirming payment. If interrupted, check Payment History and recipient history before retrying.';
                        status.hidden = false;
                    });
                    frame.contentWindow.addEventListener('beforeunload', () => {
                        if (!dialog.open) return;
                        frame.hidden = true; frame.dataset.ready = 'false'; setBusy(true);
                        status.hidden = false;
                        status.textContent = 'Checking the current payment review. If funds were transferred, do not pay again.';
                    });
                    if (!review && !success && !doc.querySelector('.gcash-state-card, [data-cash-payment-form]')) {
                        frame.hidden = true;
                        status.hidden = false;
                        status.textContent = 'The order review could not be opened. Close this dialog and check Pending Orders before retrying. Your cart is preserved.';
                    }
                    frame.dataset.ready = 'true'; frame.focus();
                } catch (_) {
                    resetTarget(); setBusy(false);
                    frame.hidden = true; status.hidden = false;
                    status.textContent = 'The payment result could not be verified. Check Payment History and recipient history before retrying. Do not ask the customer to pay again.';
                }
            });
            // Returning to the POS tab must also revalidate its embedded payment review.
            window.addEventListener('focus', () => {
                if (dialog.open && !frame.hidden) {
                    try { frame.contentWindow.dispatchEvent(new Event('focus')); } catch (_) { /* Closed or unavailable review stays blocked. */ }
                }
            });
            return {
                open(savedReviewUrl = null) {
                    if (dialog.open || form.dataset[key + 'Checkout'] !== 'true') return false;
                    let savedReview = null;
                    if (savedReviewUrl !== null) {
                        // Pending Orders opens an existing authorized GET review;
                        // it never submits the POS save form or rebuilds its lines.
                        try {
                            savedReview = new URL(savedReviewUrl, window.location.href);
                            const checkoutPath = new URL(form.action).pathname.replace(/\/orders\/save$/, '/checkout')
                                + (method === 'GCash' ? '/gcash' : '');
                            if (savedReview.origin !== window.location.origin || savedReview.pathname !== checkoutPath
                                || savedReview.searchParams.get('order_id') !== form.querySelector('[name="order_id"]').value) return false;
                        } catch (_) { return false; }
                    }
                    completed = false; handingOff = false; frame.hidden = true; frame.dataset.ready = 'false'; status.hidden = false;
                    status.textContent = 'Preparing your saved order…';
                    if (!savedReview && method === 'GCash') {
                        const input = document.createElement('input');
                        input.type = 'hidden'; input.name = 'checkout_gcash'; input.value = '1';
                        input.dataset.modalGcashMethod = 'true'; form.append(input);
                    }
                    if (!savedReview) form.target = frame.name;
                    setBusy(true); dialog.showModal();
                    if (savedReview) frame.src = savedReview.href;
                    return true;
                },
            };
        },
    };
})();
