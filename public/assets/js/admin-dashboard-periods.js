(() => {
    'use strict';
    if (typeof window.HTMLFormElement?.prototype.requestSubmit === 'function') {
        document.documentElement.classList.add('dashboard-periods-enabled');
    }
    const periods = ['today', 'yesterday', 'week', 'month'];
    const cashier = document.currentScript?.dataset.dashboardRole === 'cashier';
    const chartRoot = cashier ? '[data-cashier-dashboard-charts]' : '[data-dashboard-charts]';
    const preferences = {
        trend_period: cashier ? 'cashierSalesTrendPeriod' : 'adminSalesTrendPeriod',
        products_period: cashier ? 'cashierTopProductsPeriod' : 'adminTopProductsPeriod',
    };
    const save = (key, value) => {
        try { window.localStorage.setItem(key, value); } catch (_) { /* GET forms still work without storage. */ }
    };
    const url = new URL(window.location.href);
    let restore = false;
    Object.entries(preferences).forEach(([parameter, key]) => {
        // Explicit links and GET selections take precedence over saved browser preferences.
        if (url.searchParams.has(parameter)) {
            const value = url.searchParams.get(parameter);
            if (periods.includes(value)) save(key, value);
            return;
        }
        let stored;
        try { stored = window.localStorage.getItem(key); } catch (_) { return; }
        if (!periods.includes(stored)) return;
        url.searchParams.set(parameter, stored);
        restore = true;
    });
    if (restore) {
        // Run in the head before painting: PHP renders the matching real data through the existing GET flow.
        window.location.replace(url.href);
        return;
    }
    document.addEventListener('change', (event) => {
        const select = event.target;
        if (!select.matches?.('[data-dashboard-period-select]') || !select.closest(chartRoot)) return;
        const key = preferences[select.name];
        if (key && periods.includes(select.value)) save(key, select.value);
    }, true);
})();
