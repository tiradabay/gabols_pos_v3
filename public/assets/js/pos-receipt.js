(() => {
    'use strict';
    const dialog = document.querySelector('[data-pos-receipt-modal]');
    const cartForm = document.querySelector('[data-cashier-cart-form], [data-pending-payment-context]');
    if (!dialog || !cartForm) return;
    const frame = dialog.querySelector('[data-pos-receipt-frame]');
    const status = dialog.querySelector('[data-pos-receipt-status]');
    const retry = dialog.querySelector('[data-pos-receipt-retry]');
    const owners = new WeakMap();
    const reviewReturns = new WeakMap();
    const posUrl = new URL(cartForm.action);
    posUrl.pathname = posUrl.pathname.replace(/\/orders\/save$/, '/pos');
    posUrl.search = ''; posUrl.hash = '';
    const receiptPath = posUrl.pathname.replace(/\/pos$/, '/receipt');
    let sale = null;
    const load = () => {
        frame.hidden = true; retry.hidden = true; status.hidden = false;
        status.textContent = 'Payment completed. Loading your saved receipt…';
        frame.src = sale.url;
    };
    const newOrder = () => {
        dialog.close();
        if (sale?.returnToReview) {
            const resume = sale.returnToReview; sale = null;
            frame.hidden = true; frame.dataset.ready = 'false'; frame.removeAttribute('src');
            resume(); return;
        }
        // Refresh the same POS, including its stock snapshot and server-issued cart token.
        cartForm.querySelectorAll('button').forEach(button => { button.disabled = true; });
        const returnUrl = new URL(cartForm.dataset.receiptReturnUrl || posUrl.href, window.location.href);
        window.location.replace(returnUrl.origin === window.location.origin ? returnUrl.href : posUrl.href);
    };
    dialog.querySelector('[data-close-pos-receipt]').addEventListener('click', newOrder);
    dialog.addEventListener('cancel', event => { event.preventDefault(); newOrder(); });
    retry.addEventListener('click', load);
    frame.addEventListener('load', () => {
        if (!sale || !dialog.open) return;
        try {
            const doc = frame.contentDocument;
            const sheet = doc.querySelector('[data-receipt-payment-id]');
            if (!sheet || Number(sheet.dataset.receiptPaymentId) !== sale.payment_id
                || Number(sheet.dataset.receiptOrderId) !== sale.order_id) throw new Error('Invalid receipt.');
            // The saved receipt keeps its own styling, authorization and window.print handler.
            doc.querySelector('.receipt-actions a')?.addEventListener('click', event => {
                event.preventDefault(); newOrder();
            });
            status.hidden = true; frame.hidden = false;
            frame.dataset.ready = 'true'; frame.focus();
        } catch (_) {
            frame.hidden = true; retry.hidden = false; status.hidden = false;
            status.textContent = 'Payment is complete, but the saved receipt could not be loaded. Retry the receipt or use Payment History. Do not pay again.';
        }
    });
    window.GabolsPosReceipt = {
        register(source, closePayment, returnToReview = null) {
            owners.set(source, closePayment);
            if (typeof returnToReview === 'function') reviewReturns.set(source, returnToReview);
        },
        open(source, data) {
            try {
                if (!owners.has(source) || !Number.isSafeInteger(data.payment_id) || data.payment_id < 1
                    || !Number.isSafeInteger(data.order_id) || data.order_id < 1
                    || Number(cartForm.querySelector('[name="order_id"]').value) !== data.order_id) return false;
                const url = new URL(data.receipt_url, window.location.href);
                if (url.origin !== window.location.origin || url.pathname !== receiptPath
                    || url.searchParams.get('payment_id') !== String(data.payment_id)) return false;
                if (dialog.open) return sale?.payment_id === data.payment_id && sale?.order_id === data.order_id;
                sale = {payment_id:data.payment_id, order_id:data.order_id, url:url.href, returnToReview:reviewReturns.get(source)};
                owners.get(source)(); // Close payment synchronously before opening the sibling receipt.
                frame.dataset.ready = 'false';
                dialog.showModal(); load();
                return true;
            } catch (_) { return false; }
        },
    };
})();
