(() => {
    'use strict';
    const context = document.querySelector('[data-pending-payment-context]');
    const dialog = document.querySelector('[data-pending-review-dialog]');
    if (!context || !dialog) return;
    context.addEventListener('submit', event => event.preventDefault());
    const content = dialog.querySelector('[data-pending-review-content]');
    const loading = dialog.querySelector('[data-pending-review-loading]');
    const footer = dialog.querySelector('[data-pending-review-footer]');
    const message = dialog.querySelector('[data-pending-method-message]');
    const reference = dialog.querySelector('[data-pending-review-reference]');
    const status = dialog.querySelector('[data-order-review-status]');
    const title = dialog.querySelector('#pending-review-title');
    const checkout = dialog.querySelector('[data-pending-checkout]');
    const methods = [...dialog.querySelectorAll('[data-pending-method]')];
    const listUrl = new URL(context.dataset.receiptReturnUrl, window.location.href);
    const checkoutUrl = new URL(context.action);
    checkoutUrl.pathname = checkoutUrl.pathname.replace(/\/orders\/save$/, '/checkout');
    let selected = '', orderId = '', orderStatus = '', request = null, reviewUrl = null;
    const receiptSource = {};
    window.GabolsPosReceipt?.register(receiptSource, () => dialog.close(), () => {
        dialog.showModal(); dialog.querySelector('[data-paid-receipt]')?.focus();
    });
    const select = method => {
        selected = method;
        methods.forEach(button => button.setAttribute('aria-pressed', String(button.dataset.pendingMethod === method)));
        message.textContent = method ? method + ' selected. Click Checkout to review payment.' : 'Select Cash or GCash, then Checkout.';
        message.classList.remove('is-error');
    };
    const close = () => { request?.abort(); dialog.close(); };
    dialog.querySelector('[data-close-pending-review]').addEventListener('click', close);
    dialog.addEventListener('cancel', event => { event.preventDefault(); close(); });
    async function review(url) {
        if (url.origin !== location.origin || url.pathname !== listUrl.pathname || !/^[1-9]\d*$/.test(url.searchParams.get('view') || '')) return;
        request?.abort(); const active = new AbortController(); request = active;
        reviewUrl = new URL(url); orderId = ''; orderStatus = ''; context.querySelector('[name="order_id"]').value = '';
        status.textContent = 'Order review';
        title.textContent = 'Review your order';
        status.classList.remove('status-badge', 'status-active');
        dialog.classList.remove('paid-order-review-dialog');
        select(''); content.replaceChildren(); footer.hidden = true; reference.textContent = '';
        loading.textContent = 'Loading your saved order…'; loading.hidden = false;
        if (!dialog.open) dialog.showModal();
        const fetchUrl = new URL(url); fetchUrl.searchParams.set('review', 'modal');
        try {
            const response = await fetch(fetchUrl, {credentials:'same-origin', cache:'no-store', signal:active.signal});
            const doc = new DOMParser().parseFromString(await response.text(), 'text/html');
            const summary = doc.querySelector('[data-pending-review-order]');
            if (!response.ok || !summary || summary.dataset.pendingReviewOrder !== url.searchParams.get('view')
                || !['Pending', 'Cancelled', 'Paid'].includes(summary.dataset.orderStatus)) throw new Error('Unavailable order');
            if (request !== active || !dialog.open) return;
            orderId = summary.dataset.pendingReviewOrder;
            orderStatus = summary.dataset.orderStatus;
            status.textContent = 'Order · ' + orderStatus;
            if (orderStatus === 'Paid') {
                title.textContent = 'Paid Order'; status.textContent = 'Paid';
                status.classList.add('status-badge', 'status-active');
                dialog.classList.add('paid-order-review-dialog');
            }
            context.querySelector('[name="order_id"]').value = orderId;
            reference.textContent = summary.dataset.orderReference;
            content.append(document.importNode(summary, true));
            loading.hidden = true; footer.hidden = orderStatus !== 'Pending';
            (orderStatus === 'Pending' ? checkout : dialog.querySelector('[data-close-pending-review]')).focus();
        } catch (error) {
            if (error.name === 'AbortError' || request !== active) return;
            loading.textContent = 'This order could not be opened. Close the review and refresh Orders.';
        }
    }
    const onReview = saved => {
        // The existing payment endpoint remains the source of the current review.
        // Never hydrate, save or recreate order lines from this list page.
        if (String(saved.order_id) !== orderId) return;
        reference.textContent = saved.order_reference;
    };
    dialog.addEventListener('click', event => {
        const link = event.target.closest('[data-paid-receipt]');
        if (!link) return;
        event.preventDefault();
        if (orderStatus !== 'Paid' || link.dataset.orderId !== orderId) return;
        if (!window.GabolsPosReceipt?.open(receiptSource, {
            payment_id: Number(link.dataset.paymentId), order_id: Number(orderId), receipt_url: link.href,
        })) {
            loading.textContent = 'The receipt could not be opened. Close the review and try again.'; loading.hidden = false;
        }
    });
    const onClosePayment = () => { if (reviewUrl) review(reviewUrl); };
    const paymentDialogs = {
        Cash: window.GabolsGCashModal?.create(context, onReview, onClosePayment, 'Cash'),
        GCash: window.GabolsGCashModal?.create(context, onReview, onClosePayment, 'GCash'),
    };
    methods.forEach(button => button.addEventListener('click', () => select(button.dataset.pendingMethod)));
    checkout.addEventListener('click', () => {
        if (orderStatus !== 'Pending') return;
        if (!selected) {
            message.textContent = 'Please select Cash or GCash.'; message.classList.add('is-error');
            methods.find(button => !button.disabled)?.focus(); return;
        }
        if (!orderId) return;
        const url = new URL(checkoutUrl); if (selected === 'GCash') url.pathname += '/gcash';
        url.searchParams.set('order_id', orderId);
        dialog.close();
        if (!paymentDialogs[selected]?.open(url.href)) {
            dialog.showModal(); message.textContent = 'This payment method is not available. Refresh Pending Orders.';
        }
    });
    document.querySelector('.orders-list-panel')?.addEventListener('click', event => {
        const link = event.target.closest('[data-pending-order-view]');
        if (!link) return;
        event.preventDefault(); review(new URL(link.href));
    });
    if (/^[1-9]\d*$/.test(context.dataset.initialReview)) {
        const url = new URL(listUrl); url.searchParams.set('view', context.dataset.initialReview); review(url);
    }
    const deletion = document.querySelector('[data-cancelled-delete-dialog]');
    if (deletion) {
        const form = deletion.querySelector('[data-cancelled-delete-form]');
        document.querySelector('.orders-list-panel')?.addEventListener('click', event => {
            const button = event.target.closest('[data-delete-cancelled-order]');
            if (!button) return;
            form.querySelector('[name="order_id"]').value = button.dataset.deleteCancelledOrder;
            form.querySelector('[name="order_reference"]').value = button.dataset.orderReference;
            deletion.querySelector('[data-delete-order-reference]').textContent = button.dataset.orderReference;
            deletion.showModal();
            deletion.querySelector('[data-close-cancelled-delete]').focus();
        });
        deletion.querySelectorAll('[data-close-cancelled-delete]').forEach(button => button.addEventListener('click', () => deletion.close()));
    }
})();
