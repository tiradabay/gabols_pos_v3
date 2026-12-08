(() => {
    'use strict';
    const validRate = value => typeof value === 'string' && /^(?:\d{1,2}|100)\.\d{2}$/.test(value)
        && Number(value.replace('.', '')) <= 10000;
    const label = value => String(Number(value));
    window.GabolsTaxPreview = {
        create(form) {
            const notice = form.querySelector('[data-tax-notice]');
            let lastCurrent = form.dataset.taxRate;
            let pending = null;
            const message = text => {
                if (!notice) return;
                notice.textContent = text;
                notice.hidden = !text;
            };
            return {
                failure() { message('Unable to verify current tax. Please retry verification before continuing.'); },
                async refresh() {
                    if (!pending) pending = (async () => {
                        if (typeof window.fetch !== 'function') throw new Error('Tax verification unavailable.');
                        const url = new URL(form.dataset.taxUrl, window.location.href);
                        if (url.origin !== window.location.origin) throw new Error('Invalid tax endpoint.');
                        const controller = new AbortController();
                        const timeout = setTimeout(() => controller.abort(), 8000);
                        try {
                            const response = await window.fetch(url.href, {credentials:'same-origin', cache:'no-store', redirect:'error', signal:controller.signal, headers:{Accept:'application/json'}});
                            if (!response.ok) throw new Error('Tax verification unavailable.');
                            const data = await response.json();
                            if (!validRate(data.rate) || !validRate(data.current_rate) || data.source !== form.dataset.taxSource) throw new Error('Invalid tax response.');
                            if (data.source === 'saved') {
                                if (String(data.order_id) !== url.searchParams.get('order_id')
                                    || !/^[a-f0-9]{64}$/.test(data.fingerprint)
                                    || !['Pending','Paid'].includes(data.status)
                                    || !['subtotal','tax_amount','total'].every(key => typeof data[key] === 'string' && /^\d{1,10}\.\d{2}$/.test(data[key]))) throw new Error('Invalid saved total.');
                            }
                            if (data.source === 'saved' && data.current_rate !== data.rate) {
                                message('Store tax is now ' + label(data.current_rate) + '%. This pending order keeps its original ' + label(data.rate) + '% tax rate.');
                            } else if (lastCurrent !== data.current_rate) {
                                message('Tax rate was updated from ' + label(lastCurrent) + '% to ' + label(data.current_rate) + '%. Order total has been refreshed.');
                            } else if (notice?.textContent.startsWith('Unable to verify')) { message(''); }
                            lastCurrent = data.current_rate;
                            form.dataset.taxRate = data.rate;
                            return data;
                        } finally { clearTimeout(timeout); }
                    })();
                    try { return await pending; } finally { pending = null; }
                },
            };
        },
    };
})();
