(() => {
    'use strict';
    const feed = document.querySelector('[data-admin-notifications]');
    if (!(feed instanceof HTMLDetailsElement)) return;
    const bell = feed.querySelector('summary');
    const list = feed.querySelector('[data-notification-list]');
    const count = feed.querySelector('[data-notification-count]');
    const empty = feed.querySelector('[data-notification-empty]');
    const checked = feed.querySelector('[data-notification-checked]');
    const time = feed.querySelector('[data-notification-time]');
    const status = feed.querySelector('[data-notification-refresh]');
    const content = feed.querySelector('[data-notification-content]');
    let loading = false;
    const refresh = async () => {
        if (loading) return;
        loading = true;
        content.setAttribute('aria-busy', 'true');
        status.hidden = true;
        const controller = new AbortController();
        const timeout = setTimeout(() => controller.abort(), 10000);
        try {
            const response = await fetch(feed.dataset.source, { credentials: 'same-origin', cache: 'no-store',
                headers: { Accept: 'application/json' }, signal: controller.signal });
            if (!response.ok) throw new Error('Refresh failed');
            const data = await response.json();
            if (!Array.isArray(data.items) || typeof data.checked_at !== 'string' || typeof data.checked_label !== 'string') throw new Error('Invalid feed');
            const rows = new DocumentFragment();
            const seen = new Set();
            for (const item of data.items) {
                if (seen.has(item.id)) continue;
                if (typeof item.id !== 'string' || typeof item.message !== 'string'
                    || !['low stock', 'out of stock'].includes(item.status)) throw new Error('Invalid alert');
                const url = new URL(item.url, location.href);
                if (url.origin !== location.origin) throw new Error('Invalid destination');
                seen.add(item.id);
                const row = document.createElement('li');
                row.dataset.notificationId = item.id;
                const link = document.createElement('a');
                link.className = 'admin-notification-row ' + (item.status === 'out of stock' ? 'is-out' : 'is-low');
                link.href = url.href;
                const symbol = document.createElement('span');
                symbol.className = 'admin-notification-symbol';
                symbol.setAttribute('aria-hidden', 'true');
                symbol.textContent = '!';
                const message = document.createElement('span');
                message.className = 'admin-notification-message';
                message.textContent = item.message;
                link.append(symbol, message);
                row.append(link);
                rows.append(row);
            }
            list.replaceChildren(rows);
            list.hidden = seen.size === 0;
            empty.hidden = seen.size !== 0;
            count.textContent = String(seen.size);
            count.hidden = seen.size === 0;
            bell.setAttribute('aria-label', 'Inventory notifications: ' + seen.size + ' active');
            time.dateTime = data.checked_at;
            time.textContent = data.checked_label;
            checked.hidden = false;
        } catch (_) {
            status.textContent = 'Unable to refresh. Showing last checked stock.';
            status.hidden = false;
        } finally {
            clearTimeout(timeout);
            content.removeAttribute('aria-busy');
            loading = false;
        }
    };
    feed.addEventListener('toggle', () => { if (feed.open) refresh(); });
    document.addEventListener('click', (event) => {
        if (feed.open && !feed.contains(event.target)) feed.open = false;
    });
    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && feed.open) {
            event.preventDefault();
            feed.open = false;
            bell.focus();
        }
    });
})();
