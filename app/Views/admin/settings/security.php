<section class="panel-section settings-panel settings-security">
    <div class="panel-header"><div><h2>Change your password</h2><p class="settings-note">Update the password for your own account.</p></div><a class="small-button" href="<?= app_url('account/profile') ?>">Edit Profile</a></div>
    <dl class="settings-account"><div><dt>Account</dt><dd><?= e($actor['full_name']) ?> <span class="settings-note">(<?= e($actor['username']) ?>)</span></dd></div><div><dt>Last sign-in</dt><dd><?= $actor['last_login_at'] ? e(date('M j, Y · g:i A', strtotime($actor['last_login_at']))) : 'No sign-in recorded' ?></dd></div></dl>
    <form method="post" action="<?= app_url('account/security/password') ?>" class="stacked-form">
        <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
        <label>Current password<input type="password" name="current_password" required autocomplete="current-password"></label>
        <label>New password<input type="password" name="password" minlength="12" maxlength="72" required autocomplete="new-password" aria-describedby="security-password-help"></label>
        <label>Confirm new password<input type="password" name="password_confirmation" minlength="12" maxlength="72" required autocomplete="new-password"></label>
        <p class="settings-note" id="security-password-help">Use at least 12 characters, up to 72 bytes. Choose a different password from your current one.</p>
        <div class="form-actions"><button type="submit" class="primary-button">Change password</button></div>
    </form>
</section>
