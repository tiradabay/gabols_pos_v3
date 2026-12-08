(function () {
    'use strict';

    const panel = document.querySelector('.recovery-panel');
    const form = document.getElementById('recovery-form');
    if (!panel || !form) return;

    const stepFiles = { username: 'username.html', otp: 'otp.html', reset: 'reset-password.html' };
    const endpoint = (name) => new URL('../recovery/' + name, window.location.href);
    const page = (step) => new URL(stepFiles[step], window.location.href);

    function stepFromPath() {
        const path = window.location.pathname.toLowerCase();
        if (path.endsWith('/otp.html')) return 'otp';
        if (path.endsWith('/reset-password.html')) return 'reset';
        return 'username';
    }

    function updateSteps(step) {
        panel.querySelectorAll('.recovery-steps li').forEach((item, index) => {
            if (index === ['username', 'otp', 'reset'].indexOf(step)) {
                item.setAttribute('aria-current', 'step');
            } else {
                item.removeAttribute('aria-current');
            }
        });
    }

    function render(step) {
        form.method = 'post';
        form.action = page(step).href;
        const title = panel.querySelector('#recovery-title');
        const intro = panel.querySelector('.login-header p');
        const copy = {
            username: ['Forgot your password?', 'Enter your username to begin account recovery.'],
            otp: ['Check your inbox', 'Verify your recovery request.'],
            reset: ['Create a new password', 'Choose a strong password for your account.']
        }[step];
        title.textContent = copy[0];
        intro.textContent = copy[1];
        updateSteps(step);
        document.title = copy[0] + ' | Gabol\'s Coffee & More POS';

        if (step === 'username') {
            form.innerHTML = '<label for="recovery-username">Username' +
                '<input id="recovery-username" type="text" name="username" autocomplete="username" maxlength="80" required placeholder="Enter your username"></label>' +
                '<div class="recovery-actions"><button class="primary-button" type="submit">Continue</button>' +
                '<a class="recovery-secondary" href="../login">Back to login</a></div>' +
                '<p id="recovery-message" role="status" aria-live="polite" hidden></p>';
        } else if (step === 'otp') {
            form.innerHTML = '<p class="recovery-copy">Enter the 6-digit code sent to the Administrator\'s recovery email.</p>' +
                '<label for="recovery-code">Verification code' +
                '<input id="recovery-code" type="text" name="otp" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6" required placeholder="000000" aria-describedby="otp-help"></label>' +
                '<p class="recovery-footnote" id="otp-help">For your security, the code will expire after a short time.</p>' +
                '<div class="recovery-actions"><button class="primary-button" type="submit">Verify code</button>' +
                '<a class="recovery-secondary" href="username.html">Use a different username</a>' +
                '<a class="recovery-secondary" href="../login">Back to login</a></div>' +
                '<p id="recovery-message" role="status" aria-live="polite" hidden></p>';
        } else {
            form.innerHTML = '<label for="new-password">New password' +
                '<input id="new-password" type="password" name="password" autocomplete="new-password" required placeholder="Enter a new password" aria-describedby="password-rules"></label>' +
                '<label for="confirm-password">Confirm new password' +
                '<input id="confirm-password" type="password" name="password_confirmation" autocomplete="new-password" required placeholder="Enter the password again"></label>' +
                '<p class="recovery-password-rules" id="password-rules">Use at least 12 characters. Choose a password you do not use elsewhere.</p>' +
                '<div class="recovery-actions"><button class="primary-button" type="submit">Save new password</button>' +
                '<a class="recovery-secondary" href="../login">Back to login</a></div>' +
                '<p id="recovery-message" role="status" aria-live="polite" hidden></p>';
            const passwordInput = form.querySelector('input[name="password"]');
            passwordInput.addEventListener('input', function () {
                const length = Array.from(passwordInput.value).length;
                passwordInput.setCustomValidity(passwordInput.value !== '' && length < 12
                    ? 'Use at least 12 characters.' : '');
            });
        }
        form.dataset.step = step;
    }

    function showMessage(message, isError) {
        const status = form.querySelector('#recovery-message');
        status.textContent = message;
        status.hidden = false;
        status.setAttribute('role', isError ? 'alert' : 'status');
        status.setAttribute('aria-live', isError ? 'assertive' : 'polite');
    }

    async function getCsrfToken() {
        const response = await fetch(endpoint('csrf'), {
            method: 'GET',
            credentials: 'same-origin',
            cache: 'no-store',
            headers: { Accept: 'application/json' }
        });
        const data = await response.json();
        if (!response.ok || data.success !== true || typeof data.csrf_token !== 'string') {
            throw new Error('Unable to start account recovery. Reload the page and try again.');
        }
        return data.csrf_token;
    }

    async function postJson(route, values) {
        const response = await fetch(endpoint(route), {
            method: 'POST',
            credentials: 'same-origin',
            cache: 'no-store',
            headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
            body: JSON.stringify(values)
        });
        let data;
        try { data = await response.json(); }
        catch (error) { throw new Error('The recovery request could not be completed. Try again.'); }
        if (!response.ok || data.success !== true) {
            throw new Error(typeof data.message === 'string' ? data.message : 'The recovery request could not be completed. Try again.');
        }
        return data;
    }

    function moveTo(step, state) {
        window.history.pushState(state, '', page(step));
        render(step);
    }

    function currentState() {
        return window.history.state && typeof window.history.state === 'object' ? window.history.state : {};
    }

    form.addEventListener('submit', async function (event) {
        event.preventDefault();
        if (form.dataset.step === 'reset') {
            const passwordInput = form.elements.namedItem('password');
            const length = Array.from(passwordInput.value).length;
            passwordInput.setCustomValidity(passwordInput.value !== '' && length < 12
                ? 'Use at least 12 characters.' : '');
        }
        if (!form.reportValidity()) return;

        const step = form.dataset.step;
        const button = form.querySelector('button[type="submit"]');
        if (!button || button.disabled) return;
        button.disabled = true;
        form.setAttribute('aria-busy', 'true');

        try {
            if (step === 'username') {
                const username = form.elements.namedItem('username').value.trim();
                const csrfToken = await getCsrfToken();
                const data = await postJson('request', { username: username, csrf_token: csrfToken });
                moveTo('otp', { recoveryStep: 'otp', username: username });
                showMessage(data.message || 'If the account can be recovered, a code has been sent.', false);
                form.querySelector('input[name="otp"]').focus();
            } else if (step === 'otp') {
                const state = currentState();
                if (typeof state.username !== 'string' || state.username === '') {
                    window.location.replace(page('username'));
                    return;
                }
                const csrfToken = await getCsrfToken();
                const data = await postJson('verify', {
                    username: state.username,
                    otp: form.elements.namedItem('otp').value,
                    csrf_token: csrfToken
                });
                if (typeof data.csrf_token !== 'string' || data.csrf_token === '') {
                    throw new Error('The recovery session could not be continued. Start again.');
                }
                moveTo('reset', { recoveryStep: 'reset', csrfToken: data.csrf_token });
                form.querySelector('input[name="password"]').focus();
            } else {
                const state = currentState();
                const csrfToken = typeof state.csrfToken === 'string' && state.csrfToken !== ''
                    ? state.csrfToken : await getCsrfToken();
                const data = await postJson('reset', {
                    password: form.elements.namedItem('password').value,
                    password_confirmation: form.elements.namedItem('password_confirmation').value,
                    csrf_token: csrfToken
                });
                form.innerHTML = '<p id="recovery-message" role="status" aria-live="polite"></p>' +
                    '<div class="recovery-actions"><a class="primary-button" href="../login">Back to login</a></div>';
                showMessage(data.message || 'Password reset. Sign in with your new password.', false);
                window.history.replaceState({ recoveryStep: 'complete' }, '', page('reset'));
            }
        } catch (error) {
            showMessage(error instanceof Error ? error.message : 'The recovery request could not be completed. Try again.', true);
        } finally {
            form.removeAttribute('aria-busy');
            const activeButton = form.querySelector('button[type="submit"]');
            if (activeButton) activeButton.disabled = false;
        }
    });

    function activateFromLocation() {
        const step = stepFromPath();
        const state = currentState();
        if (step === 'otp' && (typeof state.username !== 'string' || state.username === '')) {
            window.location.replace(page('username'));
            return;
        }
        render(step);
    }

    window.addEventListener('popstate', activateFromLocation);
    activateFromLocation();
}());
