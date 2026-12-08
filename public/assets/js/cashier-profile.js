(() => {
    'use strict';
    const menus = [...document.querySelectorAll('[data-cashier-profile-menu]')];
    document.addEventListener('click', (event) => menus.forEach(menu => {
        if (menu.open && !menu.contains(event.target)) menu.open = false;
    }));
    document.addEventListener('keydown', (event) => {
        if (event.key !== 'Escape') return;
        menus.forEach(menu => { if (menu.open) { menu.open = false; menu.querySelector('summary').focus(); } });
    });
    document.querySelectorAll('[data-profile-photo]').forEach(photo => {
        const fallback = () => { photo.hidden = true; };
        photo.addEventListener('error', fallback);
        if (photo.complete && photo.naturalWidth === 0) fallback();
    });
})();
