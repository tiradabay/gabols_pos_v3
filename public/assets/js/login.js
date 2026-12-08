(() => {
    'use strict';
    const password = document.getElementById('login-password');
    const toggle = document.querySelector('.login-password-toggle');
    const eye = toggle?.querySelector('[data-password-eye]');
    const eyeOff = toggle?.querySelector('[data-password-eye-off]');
    if (!password || !toggle || !eye || !eyeOff) return;

    toggle.addEventListener('click', () => {
        const reveal = password.type === 'password';
        password.type = reveal ? 'text' : 'password';
        eye.toggleAttribute('hidden', reveal);
        eyeOff.toggleAttribute('hidden', !reveal);
        toggle.setAttribute('aria-label', reveal ? 'Hide password' : 'Show password');
    });
    password.parentElement.classList.add('has-toggle');
    toggle.hidden = false;
})();
