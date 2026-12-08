(() => {
    'use strict';
    const form = document.querySelector('.orders-filter-toolbar');
    const results = document.querySelector('[data-orders-results]');
    const status = document.querySelector('[data-orders-search-status]');
    if (!form || !results || !status) return;
    const input = form.querySelector('[name="q"]');
    const pageSize = form.querySelector('[name="page_size"]');
    const list = form.querySelector('[name="list"]');
    const historyView = form.querySelector('[name="history_view"]');
    const delay = 300;
    let timer, request, revision = 0, composing = false, fallback = false;
    const invalidate = () => {
        clearTimeout(timer); request?.abort(); revision++;
        results.setAttribute('aria-busy', 'false');
    };
    const refresh = async () => {
        invalidate();
        const version = revision, active = new AbortController(); request = active;
        const url = new URL(form.action);
        url.search = new URLSearchParams(new FormData(form)).toString();
        url.searchParams.set('page', '1');
        results.setAttribute('aria-busy', 'true');
        status.removeAttribute('data-error');
        status.textContent = 'Searching orders…'; status.hidden = false;
        try {
            const response = await fetch(url, {credentials:'same-origin', cache:'no-store', signal:active.signal});
            if (response.redirected || !response.ok) throw new Error('Review unavailable');
            const doc = new DOMParser().parseFromString(await response.text(), 'text/html');
            const next = doc.querySelector('[data-orders-results]');
            if (!next || next.dataset.list !== list.value || next.dataset.pageSize !== pageSize.value
                || next.dataset.historyView !== historyView.value) throw new Error('Invalid list');
            if (version !== revision) return;
            // Replace only the server's bounded results. Preserve the input, focus and caret.
            results.replaceChildren(...[...next.childNodes].map(node => document.importNode(node, true)));
            results.dataset.page = next.dataset.page;
            results.dataset.pageSize = next.dataset.pageSize;
            results.dataset.query = next.dataset.query;
            results.dataset.historyView = next.dataset.historyView;
            document.querySelectorAll('.orders-tabs a, .orders-history-tabs a').forEach(link => {
                const target = new URL(link.href);
                target.searchParams.set('q', input.value.trim()); target.searchParams.set('page_size', pageSize.value);
                target.searchParams.set('page', '1'); link.href = target.href;
            });
            // Keep the address/bookmark in sync without a reload or a history entry per keystroke.
            history.replaceState(history.state, '', url.href);
            fallback = false; status.hidden = true;
        } catch (error) {
            if (error.name === 'AbortError' || version !== revision) return;
            fallback = true;
            status.setAttribute('data-error', 'true');
            status.textContent = 'Could not refresh orders. Click Search to reload the list.'; status.hidden = false;
        } finally {
            if (version === revision) results.setAttribute('aria-busy', 'false');
        }
    };
    input.addEventListener('input', () => {
        invalidate();
        if (!composing) timer = setTimeout(refresh, delay);
    });
    input.addEventListener('compositionstart', () => { composing = true; invalidate(); });
    input.addEventListener('compositionend', () => { composing = false; invalidate(); timer = setTimeout(refresh, delay); });
    pageSize.addEventListener('change', () => refresh());
    form.addEventListener('submit', event => {
        invalidate();
        if (fallback) return; // Native GET remains usable if live updates fail.
        event.preventDefault(); if (!composing) refresh();
    });
    window.addEventListener('pagehide', invalidate);
})();
