<link rel="stylesheet" href="<?= app_url('assets/css/logout-confirmation.css?v=' . filemtime(APP_ROOT . '/public/assets/css/logout-confirmation.css')) ?>">
<dialog class="logout-confirmation" id="logout-confirmation" aria-labelledby="logout-confirmation-title" aria-describedby="logout-confirmation-message">
    <header class="logout-confirmation__header">
        <h2 id="logout-confirmation-title">Log out?</h2>
        <button type="button" class="logout-confirmation__close" data-cancel-logout aria-label="Close logout confirmation">&times;</button>
    </header>
    <p id="logout-confirmation-message">Are you sure you want to log out of your account?</p>
    <footer class="logout-confirmation__actions">
        <button type="button" class="small-button" data-cancel-logout autofocus>Cancel</button>
        <button type="button" class="primary-button" data-confirm-logout>Log out</button>
    </footer>
</dialog>
<script src="<?= app_url('assets/js/logout-confirmation.js?v=' . filemtime(APP_ROOT . '/public/assets/js/logout-confirmation.js')) ?>" defer></script>
