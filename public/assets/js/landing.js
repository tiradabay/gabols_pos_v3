(() => {
    'use strict';
    // Native disclosure keeps the full catalog available without crowding the landing page.
    const menuPanel = document.querySelector('details#menu');
    if (menuPanel) {
        const openMenuTarget = () => { if (location.hash === '#menu') menuPanel.open = true; };
        document.querySelectorAll('a[href="#menu"]').forEach(link => link.addEventListener('click', () => { menuPanel.open = true; }));
        window.addEventListener('hashchange', openMenuTarget);
        openMenuTarget();
    }
    const toggle = document.querySelector('.nav-toggle');
    const nav = document.querySelector('.public-nav');
    if (toggle && nav) {
        toggle.hidden = false;
        const close = () => { toggle.setAttribute('aria-expanded', 'false'); nav.classList.remove('is-open'); };
        toggle.addEventListener('click', () => {
            const open = toggle.getAttribute('aria-expanded') !== 'true';
            toggle.setAttribute('aria-expanded', String(open)); nav.classList.toggle('is-open', open);
        });
        nav.addEventListener('click', event => { if (event.target.closest('a')) close(); });
        document.addEventListener('keydown', event => { if (event.key === 'Escape' && nav.classList.contains('is-open')) { close(); toggle.focus(); } });
        document.addEventListener('click', event => { if (!event.target.closest('.site-nav')) close(); });
        matchMedia('(min-width: 761px)').addEventListener('change', close);
    }
    document.querySelectorAll('[data-product-photo]').forEach(image => {
        const fallback = () => { image.hidden = true; image.parentElement.classList.add('has-fallback'); image.parentElement.querySelector('.photo-fallback').hidden = false; };
        image.addEventListener('error', fallback);
        if (image.complete && image.naturalWidth === 0) fallback();
    });
    const form = document.querySelector('#menu-filter');
    if (!form) return;
    const input = form.querySelector('#menu-search');
    const buttons = [...form.querySelectorAll('.category-button')];
    const cards = [...document.querySelectorAll('[data-menu-card]')];
    let category = buttons.find(button => button.getAttribute('aria-pressed') === 'true')?.value || '0';
    const filter = () => {
        const search = input.value.trim().toLocaleLowerCase();
        form.querySelector('[data-category-value]').value = category;
        let count = 0;
        cards.forEach(card => { card.hidden = !((category === '0' || card.dataset.category === category) && card.dataset.search.includes(search)); if (!card.hidden) count++; });
        buttons.forEach(button => { button.classList.toggle('is-active', button.value === category); button.setAttribute('aria-pressed', String(button.value === category)); });
        document.querySelector('#menu-results').textContent = `${count} menu ${count === 1 ? 'item' : 'items'}`;
        document.querySelector('#menu-empty').hidden = count !== 0;
    };
    buttons.forEach(button => button.addEventListener('click', event => { event.preventDefault(); category = button.value; filter(); }));
    input.addEventListener('input', filter);
    form.addEventListener('submit', event => { event.preventDefault(); filter(); });
    if ('IntersectionObserver' in window) {
        const links = [...document.querySelectorAll('.public-nav > a:not(.nav-order)')];
        const observer = new IntersectionObserver(entries => { entries.forEach(entry => { if (entry.isIntersecting) links.forEach(link => { if (link.hash === '#' + entry.target.id) link.setAttribute('aria-current', 'location'); else link.removeAttribute('aria-current'); }); }); }, {rootMargin: '-15% 0px -55% 0px'});
        document.querySelectorAll('#home, #about, #menu, #contact').forEach(section => observer.observe(section));
    }
    document.documentElement.dataset.landingReady = 'true';
})();
