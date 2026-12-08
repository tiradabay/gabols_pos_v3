(() => {
    'use strict';
    const root = document.querySelector('[data-dashboard-charts]');
    if (!root || root.dataset.chartsReady === 'true') return;
    // Periods stay ordinary GET forms, with a visible Apply button if scripting is unavailable.
    root.querySelectorAll('[data-dashboard-period-select]').forEach((select) => {
        const form = select.form;
        if (form && typeof form.requestSubmit === 'function') {
            const apply = form.querySelector('[data-period-apply]');
            if (apply) apply.hidden = true;
            select.addEventListener('change', () => form.requestSubmit());
        }
    });
    root.querySelectorAll('[data-dashboard-product-image]').forEach((img) => {
        const placeholder = () => { img.hidden = true; };
        img.addEventListener('error', placeholder);
        if (img.complete && img.naturalWidth === 0) placeholder();
    });
    const fallback = (name) => {
        const status = root.querySelector('[data-chart-status="' + name + '"]');
        if (status && !(name === 'products' && status.dataset?.empty === 'true')) {
            status.hidden = false;
            status.textContent = 'Chart unavailable. Saved figures are shown below.';
        }
        const frame = root.querySelector('[data-chart-frame="' + name + '"]');
        if (frame) frame.hidden = true;
        const table = root.querySelector('[data-chart-table="' + name + '"]');
        if (table && name === 'trend') table.open = true;
    };
    if (typeof window.Chart !== 'function') {
        fallback('trend'); fallback('products'); return;
    }
    let data;
    try {
        data = JSON.parse(document.getElementById('dashboard-chart-data').textContent);
        const days = data.trend?.length;
        const validDays = ['today', 'yesterday'].includes(data.trend_period) ? days === 1
            : data.trend_period === 'month' ? days >= 28 && days <= 31 : days === 7;
        if (!Array.isArray(data.trend) || !validDays || !Array.isArray(data.products)) throw new Error('Invalid chart data');
    } catch (_) { fallback('trend'); fallback('products'); return; }
    root.dataset.chartsReady = 'true';
    const peso = new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP', minimumFractionDigits: 2, maximumFractionDigits: 2 });
    const units = new Intl.NumberFormat('en-PH', { maximumFractionDigits: 0 });
    const shortDate = new Intl.DateTimeFormat('en-PH', { month: 'short', day: 'numeric', timeZone: 'Asia/Manila' });
    const weekday = new Intl.DateTimeFormat('en-PH', { weekday: 'short', timeZone: 'Asia/Manila' });
    const fullDate = new Intl.DateTimeFormat('en-PH', { weekday: 'short', year: 'numeric', month: 'short', day: 'numeric', timeZone: 'Asia/Manila' });
    // Plot coordinates use numbers; money tooltips retain the exact saved decimal string.
    const savedPeso = (amount) => {
        const parts = String(amount).split('.');
        return '₱' + parts[0].replace(/\B(?=(\d{3})+(?!\d))/g, ',') + '.' + (parts[1] || '').padEnd(2, '0');
    };
    const styles = getComputedStyle(root);
    const ink = styles.getPropertyValue('--primary-dark').trim() || '#4A2E22';
    const accent = styles.getPropertyValue('--primary').trim() || '#9A5E35';
    const muted = styles.getPropertyValue('--muted').trim() || '#6F6A66';
    const font = { family: styles.fontFamily || 'Arial, sans-serif', size: 12 };
    const tooltip = { backgroundColor: ink, padding: 10, cornerRadius: 5, displayColors: false };
    const common = () => ({
        responsive: true, maintainAspectRatio: false, resizeDelay: 80, animation: false,
        color: muted, font,
        plugins: { legend: { display: false }, tooltip: { ...tooltip } },
    });
    const render = (name, canvasId, config, emptyMessage) => {
        const frame = root.querySelector('[data-chart-frame="' + name + '"]');
        const status = root.querySelector('[data-chart-status="' + name + '"]');
        const table = root.querySelector('[data-chart-table="' + name + '"]');
        const canvas = document.getElementById(canvasId);
        let chart;
        try {
            if (!frame || !canvas || !canvas.getContext('2d')) throw new Error('Canvas unavailable');
            frame.hidden = false;
            chart = new window.Chart(canvas, config);
            if (!chart.ctx) throw new Error('Canvas unavailable');
            if (table && name === 'trend') table.open = false;
            if (status) { status.textContent = emptyMessage; status.hidden = !emptyMessage; }
        } catch (_) {
            if (chart && typeof chart.destroy === 'function') chart.destroy();
            fallback(name);
        }
    };
    try {
        const dates = data.trend.map((day) => new Date(day.sale_date + 'T00:00:00+08:00'));
        const amounts = data.trend.map((day) => Number(day.gross_sales));
        if (dates.some((date) => !Number.isFinite(date.getTime())) || amounts.some((amount) => !Number.isFinite(amount) || amount < 0)) throw new Error('Invalid sales trend');
        const options = common();
        options.interaction = { mode: 'index', intersect: false };
        options.scales = {
            x: { title: { display: true, text: 'Date', color: muted, font }, border: { display: false }, grid: { display: false }, ticks: { color: muted, font, maxRotation: 0, autoSkip: true, maxTicksLimit: data.trend_period === 'month' ? 10 : 7 } },
            y: { beginAtZero: true, suggestedMax: amounts.every((amount) => amount === 0) ? 1 : undefined, title: { display: true, text: 'Paid sales (₱)', color: muted, font }, border: { display: false }, grid: { color: '#EEEAE7', drawTicks: false }, ticks: { color: muted, font, maxTicksLimit: 5, padding: 8, callback: (value) => peso.format(value) } },
        };
        options.plugins.tooltip.callbacks = {
            title: (items) => items.length ? fullDate.format(dates[items[0].dataIndex]) : '',
            label: (item) => 'Paid sales: ' + savedPeso(data.trend[item.dataIndex].gross_sales),
            afterLabel: (item) => units.format(data.trend[item.dataIndex].paid_transactions) + ' paid transaction(s)',
        };
        render('trend', 'dashboard-sales-trend', {
            type: 'bar', data: { labels: dates.map((date) => (['today', 'yesterday', 'month'].includes(data.trend_period) ? shortDate : weekday).format(date)), datasets: [{ label: 'Paid sales', data: amounts, minBarLength: 0, borderWidth: 0, backgroundColor: amounts.map((amount) => amount === 0 ? 'transparent' : accent), hoverBackgroundColor: amounts.map((amount) => amount === 0 ? 'transparent' : ink), borderRadius: 7, borderSkipped: false, maxBarThickness: 56, categoryPercentage: 0.85, barPercentage: 0.9 }] }, options,
        }, amounts.every((amount) => amount === 0) ? 'No paid sales for this period.' : '');
    } catch (_) { fallback('trend'); }
    if (data.products.length === 0) return;
    try {
        const quantities = data.products.map((product) => Number(product.quantity));
        if (quantities.some((quantity) => !Number.isSafeInteger(quantity) || quantity < 1)) throw new Error('Invalid quantities');
        const labels = data.products.map((product) => String(product.product_name));
        const options = common();
        options.indexAxis = 'y';
        options.scales = {
            x: { beginAtZero: true, title: { display: true, text: 'Quantity sold', color: muted, font }, border: { display: false }, grid: { color: '#EEEAE7', drawTicks: false }, ticks: { precision: 0, color: muted, font, maxTicksLimit: 5 } },
            y: { border: { display: false }, grid: { display: false }, ticks: { color: ink, font, callback: (value) => { const label = labels[value] || ''; return label.length > 24 ? label.slice(0, 23) + '…' : label; } } },
        };
        options.plugins.tooltip.callbacks = {
            title: (items) => items.length ? labels[items[0].dataIndex] : '',
            label: (item) => units.format(quantities[item.dataIndex]) + (quantities[item.dataIndex] === 1 ? ' unit sold' : ' units sold'),
        };
        render('products', 'dashboard-top-products', {
            type: 'bar', data: { labels, datasets: [{ label: 'Quantity sold', data: quantities, backgroundColor: accent, hoverBackgroundColor: ink, maxBarThickness: 24, borderRadius: 3, borderSkipped: false }] }, options,
        }, '');
        const quantityChart = root.querySelector('[data-product-quantity-chart]');
        quantityChart?.addEventListener('toggle', () => {
            if (quantityChart.open) window.Chart.getChart('dashboard-top-products')?.resize();
        });
    } catch (_) { fallback('products'); }
})();
