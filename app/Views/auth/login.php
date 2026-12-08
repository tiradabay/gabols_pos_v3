<?php
$csrfToken = generate_csrf_token();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e(APP_NAME) ?> | Login</title>
    <link rel="stylesheet" href="<?= app_url('assets/css/global.css') ?>">
    <link rel="stylesheet" href="<?= app_url('assets/css/login.css?v=' . filemtime(APP_ROOT . '/public/assets/css/login.css')) ?>">
    <script src="<?= app_url('assets/js/login.js') ?>" defer></script>
</head>
<body class="auth-body">
    <main class="auth-shell">
        <div class="brand-panel">
            <img class="login-brand-logo" src="<?= app_url('assets/images/gabols-sidebar-logo.png') ?>" alt="Gabol's" width="866" height="288">
            <h1>Coffee &amp; More</h1>
            <p>Point-of-sale system for daily coffee and food operations.</p>
        </div>

        <div class="login-panel">
            <div class="login-header">
                <h2>Welcome back</h2>
                <p>Sign in to continue to Gabol’s Coffee &amp; More POS.</p>
            </div>

            <?php require APP_ROOT . '/app/Views/components/flash.php'; ?>

            <form class="login-form" method="post" action="<?= app_url('login/process') ?>">
                <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">

                <label>
                    <span>Username</span>
                    <input type="text" name="username" autocomplete="username" placeholder="Enter username" required>
                </label>

                <div class="login-password-field">
                    <label for="login-password">Password</label>
                    <div class="login-password-wrap">
                        <input id="login-password" type="password" name="password" autocomplete="current-password" placeholder="Enter password" required>
                        <button class="login-password-toggle" type="button" aria-controls="login-password" aria-label="Show password" hidden>
                            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
                                <g data-password-eye>
                                    <path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12Z"/>
                                    <circle cx="12" cy="12" r="3"/>
                                </g>
                                <g data-password-eye-off hidden>
                                    <path d="m3 3 18 18M10.6 5.1 12 5c6.5 0 10 7 10 7a20 20 0 0 1-3 3.8M6.1 6.1A22 22 0 0 0 2 12s3.5 7 10 7a12 12 0 0 0 5.9-1.9M9.9 9.9a3 3 0 0 0 4.2 4.2"/>
                                </g>
                            </svg>
                        </button>
                    </div>
                </div>

                <div class="login-recovery-link"><a href="<?= app_url('recovery/username.html') ?>">Forgot password?</a></div>

                <button type="submit" class="primary-button">Login</button>
            </form>

        </div>
    </main>
</body>
</html>
