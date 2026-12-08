(() => {
    'use strict';
    const bindPrint = (scope) => scope.querySelector('[data-print-receipt]')?.addEventListener('click', () => window.print());
    bindPrint(document);
    const dialog = document.querySelector('[data-receipt-modal]');
    dialog?.addEventListener('cancel', (event) => event.preventDefault());
    const sameOriginUrl = (value) => {
        const url = new URL(value, window.location.href);
        if (url.origin !== window.location.origin) throw new Error('Invalid checkout response URL.');
        return url;
    };
    const initialize = (form) => {
        if (!(form instanceof HTMLFormElement) || form.dataset.cashReady === 'true') return;
        form.dataset.cashReady = 'true';
        const cash = form.querySelector('[data-checkout-cash]');
        const change = form.querySelector('[data-checkout-change]');
        const status = form.querySelector('[data-checkout-status]');
        const button = form.querySelector('[data-confirm-cash]');
        const totalAck = form.querySelector('[data-total-change-ack]');
        let retryPayload = null;
        let inFlight = false;
        let verifyingTax = false;
        const taxPreview = form.dataset.taxUrl ? window.GabolsTaxPreview?.create(form) : null;
        const refreshReview = async () => {
            const count = Number(form.dataset.reviewRefreshCount || 0) + 1;
            if (count > 3) throw new Error('Review could not be verified.');
            const response = await window.fetch(sameOriginUrl(window.location.href).href, {
                credentials: 'same-origin', cache: 'no-store', redirect: 'error',
            });
            if (!response.ok) throw new Error('Review unavailable.');
            const doc = new DOMParser().parseFromString(await response.text(), 'text/html');
            const layout = doc.querySelector('.checkout-layout');
            const next = layout?.querySelector('[data-cash-payment-form]');
            if (!next || next.querySelector('[name="order_id"]').value !== form.querySelector('[name="order_id"]').value
                || sameOriginUrl(next.action).href !== sameOriginUrl(form.action).href) throw new Error('Invalid order review.');
            next.querySelector('[data-checkout-cash]').value = cash.value;
            next.dataset.reviewRefreshCount = String(count);
            const imported = document.importNode(layout, true);
            document.querySelector('.checkout-layout').replaceWith(imported);
            const nextForm = imported.querySelector('[data-cash-payment-form]');
            initialize(nextForm);
            // A fresh amount always needs a separate, deliberate confirmation.
            imported.querySelector('[data-total-change], .payment-error')?.focus();
            return false;
        };
        const verifyTax = async () => {
            if (!taxPreview) throw new Error('Tax verification unavailable.');
            const data = await taxPreview.refresh();
            const pricesChanged = data.total !== form.dataset.total
                || (data.pricing_fingerprint && data.pricing_fingerprint !== form.dataset.pricingFingerprint);
            const availabilityChanged = typeof data.unavailable === 'boolean' && data.unavailable !== (form.dataset.unresolved === 'true');
            if (data.pricing_fingerprint !== form.querySelector('[name="order_fingerprint"]').value || pricesChanged || availabilityChanged) return refreshReview();
            form.dataset.reviewRefreshCount = '0';
            return true;
        };
        const cents = (value) => {
            if (!/^\d{1,10}(?:\.\d{1,2})?$/.test(value.trim())) return null;
            const [whole, fraction = ''] = value.trim().split('.');
            const result = Number(whole) * 100 + Number(fraction.padEnd(2, '0'));
            return Number.isSafeInteger(result) && result <= 999999999999 ? result : null;
        };
        const total = cents(form.dataset.total || '');
        const update = () => {
            if (form.dataset.completed === 'true') { button.disabled = true; return false; }
            if (form.dataset.unresolved === 'true') { button.disabled = true; status.textContent = 'Resolve unavailable saved items/add-ons using Edit order before payment.'; return false; }
            const received = cents(cash.value);
            const valid = total !== null && received !== null && received >= total;
            button.disabled = !valid || (totalAck && !totalAck.checked) || form.dataset.submitting === 'true';
            change.textContent = valid ? '₱' + ((received - total) / 100).toFixed(2) : '—';
            cash.setAttribute('aria-invalid', String(cash.value !== '' && !valid));
            status.textContent = valid && totalAck && !totalAck.checked ? 'Review and acknowledge the updated total before confirming payment.' : valid ? 'Cash covers the order total. Confirm after receiving it.'
                : cash.value === '' ? 'Enter cash received to calculate change.' : 'Enter a valid amount covering the order total, with up to two decimal places.';
            return valid && (!totalAck || totalAck.checked);
        };
        const showError = (message) => {
            let error = form.parentElement.querySelector('.payment-error');
            if (!error) { error = document.createElement('p'); error.className = 'payment-error'; error.setAttribute('role', 'alert'); form.before(error); }
            error.textContent = message;
            error.tabIndex = -1;
            error.focus();
        };
        const completed = (data) => {
            if (data.success !== true || !Number.isSafeInteger(data.payment_id) || data.payment_id < 1
                || Number(form.querySelector('[name="order_id"]').value) !== data.order_id) throw new Error('Invalid completed payment.');
            const destination = sameOriginUrl(data.completed_url);
            const current = new URL(window.location.href);
            if (destination.pathname !== current.pathname || destination.searchParams.get('payment_id') !== String(data.payment_id)
                || destination.searchParams.get('order_id') !== String(data.order_id)) throw new Error('Invalid completed checkout.');
            form.dataset.completed = 'true';
            form.dataset.submitting = 'false';
            form.querySelectorAll('input, button').forEach((control) => { control.disabled = true; });
            cash.readOnly = true;
            cash.value = data.cash_received;
            change.textContent = '₱' + data.change_due;
            button.removeAttribute('aria-busy');
            button.textContent = 'Payment completed';
            document.querySelector('.checkout-summary .payment-link')?.setAttribute('hidden', '');
            const label = document.querySelector('.checkout-summary .payment-eyebrow');
            if (label) label.textContent = 'Order · Paid';
            status.textContent = 'Cash payment completed. Loading your saved receipt…';
            window.history.replaceState(window.history.state, '', destination.href);
        };
        const openReceipt = (html, data) => {
            const doc = new DOMParser().parseFromString(html, 'text/html');
            const receipt = doc.querySelector('.receipt-sheet');
            const actions = doc.querySelector('.receipt-actions');
            if (!dialog || !receipt || !actions || Number(receipt.dataset.receiptPaymentId) !== data.payment_id
                || Number(receipt.dataset.receiptOrderId) !== data.order_id) throw new Error('Saved receipt unavailable.');
            dialog.replaceChildren(document.importNode(receipt, true), document.importNode(actions, true));
            bindPrint(dialog);
            document.body.classList.add('receipt-modal-open');
            if (!dialog.open) dialog.showModal();
            status.textContent = 'Payment completed. Use New Order to start another sale.';
        };
        const loadReceipt = async (data) => {
            if (window.frameElement?.hasAttribute('data-cash-payment-frame')) {
                // The POS owns receipt display. Never open another dialog inside payment review.
                if (!window.parent.GabolsPosReceipt?.open(window.frameElement, data)) throw new Error('Saved receipt unavailable.');
                return;
            }
            if (typeof data.receipt_html === 'string') {
                try { openReceipt(data.receipt_html, data); return; } catch (_) { /* Retry only the saved, read-only receipt. */ }
            }
            const response = await window.fetch(sameOriginUrl(data.receipt_url).href, { credentials: 'same-origin', cache: 'no-store', redirect: 'error' });
            if (!response.ok) throw new Error('Saved receipt unavailable.');
            openReceipt(await response.text(), data);
        };
        const handleFailure = (html, responseStatus) => {
            const doc = new DOMParser().parseFromString(html, 'text/html');
            const next = doc.querySelector('.checkout-layout');
            const nextForm = next?.querySelector('[data-cash-payment-form]');
            // Reuse the server's fresh review and security fields after a failed/stale submission.
            if (responseStatus === 409 && nextForm
                && nextForm.querySelector('[name="order_id"]')?.value === form.querySelector('[name="order_id"]').value
                && sameOriginUrl(nextForm.action).href === sameOriginUrl(form.action).href) {
                document.querySelector('.checkout-layout').replaceWith(document.importNode(next, true));
                initialize(document.querySelector('[data-cash-payment-form]'));
                const alert = document.querySelector('.payment-error');
                if (alert) { alert.tabIndex = -1; alert.focus(); }
                return;
            }
            retryPayload = null;
            form.dataset.submitting = 'false';
            cash.readOnly = false;
            button.removeAttribute('aria-busy');
            button.textContent = 'Confirm Cash payment';
            update();
            showError(doc.querySelector('.payment-error, body > p')?.textContent || 'Payment was not confirmed. Review the saved order before retrying.');
        };
        cash.addEventListener('input', update);
        form.querySelectorAll('[data-cash-quick]').forEach(quick => quick.addEventListener('click', () => {
            if (cash.disabled || cash.readOnly || form.dataset.submitting === 'true') return;
            cash.value = quick.dataset.cashQuick === 'exact' ? form.dataset.total : quick.dataset.cashQuick;
            cash.dispatchEvent(new Event('input', {bubbles:true}));
            cash.focus();
        }));
        totalAck?.addEventListener('change', update);
        form.addEventListener('submit', async (event) => {
            if (verifyingTax) { event.preventDefault(); return; }
            if (form.dataset.completed === 'true' || form.dataset.submitting === 'true' || !update()) { event.preventDefault(); return; }
            if (form.dataset.taxUrl && !retryPayload) {
                event.preventDefault();
                verifyingTax = true;
                button.disabled = true;
                try { if (!await verifyTax(true)) return; }
                catch (_) { taxPreview?.failure(); update(); return; }
                finally { verifyingTax = false; }
                // Cash may have been edited while verification was pending.
                if (!update()) return;
            }
            form.dataset.submitting = 'true'; cash.readOnly = true; button.disabled = true;
            button.setAttribute('aria-busy', 'true'); button.textContent = 'Confirming payment…';
            status.textContent = 'Please wait. If the connection is lost, retry this same request or check saved orders.';
            // Preserve ordinary form submission for clients without fetch; modern checkout never navigates on success.
            if (typeof window.fetch !== 'function') return;
            event.preventDefault();
            inFlight = true;
            try {
                const endpoint = sameOriginUrl(form.action);
                retryPayload = retryPayload || new URLSearchParams(new FormData(form));
                form.parentElement.querySelector('.payment-error')?.remove();
                const response = await window.fetch(endpoint.href, {
                    method: 'POST', credentials: 'same-origin', cache: 'no-store', redirect: 'error',
                    headers: { Accept: 'application/json', 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: retryPayload,
                });
                const text = await response.text();
                if (!response.ok) { handleFailure(text, response.status); return; }
                const data = JSON.parse(text);
                completed(data);
                await loadReceipt(data);
            } catch (_) {
                if (form.dataset.completed === 'true') {
                    status.textContent = 'Payment completed. Reload this checkout to load the saved receipt, or open Payment History. Do not pay again.';
                    showError(status.textContent);
                } else {
                    // An interrupted response may follow a commit. Keep cash/token unchanged and retry that exact request.
                    form.dataset.submitting = 'false';
                    cash.readOnly = true;
                    button.disabled = false;
                    button.removeAttribute('aria-busy');
                    button.textContent = 'Retry Cash payment';
                    status.textContent = 'Payment result not confirmed. Retry the same request or check saved orders before starting another payment.';
                    showError(status.textContent);
                }
            } finally { inFlight = false; }
        });
        window.addEventListener('pageshow', () => {
            if (form.isConnected === false || form.dataset.completed === 'true' || inFlight) return;
            form.dataset.submitting = 'false';
            button.removeAttribute('aria-busy');
            if (retryPayload) { cash.readOnly = true; button.disabled = false; button.textContent = 'Retry Cash payment'; return; }
            cash.readOnly = false; button.textContent = 'Confirm Cash payment'; update();
        });
        const saved = document.getElementById?.('checkout-completed-receipt');
        if (saved) {
            try {
                const data = JSON.parse(saved.textContent);
                completed(data);
                loadReceipt(data).catch(() => { showError('Payment completed. The saved receipt is temporarily unavailable. Reload this checkout or use Payment History.'); });
            } catch (_) { button.disabled = true; cash.readOnly = true; showError('This completed checkout cannot accept another payment. Open Payment History for its receipt.'); }
        } else {
            update();
            if (form.dataset.taxUrl) verifyTax().catch(() => taxPreview?.failure());
        }
    };
    initialize(document.querySelector('[data-cash-payment-form]'));
})();
