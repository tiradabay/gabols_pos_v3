<?php if (!$rolesAvailable): ?><p class="settings-note" role="status">User assignment requires the pending database upgrade.</p><?php endif; ?>
<?php $roleOptions = $roles; $createRoleOptions = array_filter($roleOptions, [AdminSettingsService::class, 'canAssignRoleToNewUser']); $lockedRoleIds = array_fill_keys(array_column(array_filter($roleOptions, static fn(array $role): bool => !AdminSettingsService::canAssignRoleToNewUser($role)), 'id'), true); $adminLocked = $editingUser && isset($lockedRoleIds[(int)($editingUser['role_id'] ?? 0)]); $deletingUser = $deletingUser ?? null; $editValues = $editingUser ? $values : []; ?>
<div class="settings-users-grid settings-users-grid--list-only">
    <section class="panel-section settings-panel settings-user-list">
        <div class="panel-header settings-users-header"><h2>Users</h2><div class="settings-users-header-actions"><span class="settings-note"><?= count($users) ?> accounts</span><button type="button" class="primary-button settings-add-user" <?= $rolesAvailable ? '' : 'disabled' ?> data-open-user-dialog aria-haspopup="dialog" aria-controls="add-user-dialog">+ Add User</button></div></div>
        <div class="table-shell"><table class="data-table">
            <thead><tr><th scope="col">Name / Username</th><th scope="col">Role</th><th scope="col">Status</th><th scope="col">Last sign-in</th><th scope="col">Action</th></tr></thead>
            <tbody>
            <?php foreach ($users as $user): ?>
                <tr><td><strong><?= e($user['full_name']) ?></strong><small class="table-subtext"><?= e($user['username']) ?><?= (int)$user['id'] === (int)$actor['id'] ? ' · You' : '' ?></small></td><td><?= e($user['role_name'] ?? 'Unassigned') ?></td><td><span class="status-badge <?= (int)$user['is_active'] === 1 ? 'status-active' : 'status-inactive' ?>"><?= (int)$user['is_active'] === 1 ? 'Active' : 'Inactive' ?></span></td><td><?= $user['last_login_at'] ? e(date('M j, Y · g:i A', strtotime($user['last_login_at']))) : 'No sign-in recorded' ?></td><td><div class="settings-user-actions"><button type="button" class="small-button" data-edit-user data-admin-locked="<?= isset($lockedRoleIds[(int)($user['role_id'] ?? 0)]) ? 'true' : 'false' ?>" data-user-id="<?= (int)$user['id'] ?>" data-full-name="<?= e($user['full_name']) ?>" data-username="<?= e($user['username']) ?>" data-role-id="<?= (int)($user['role_id'] ?? 0) ?>" data-is-active="<?= (int)$user['is_active'] ?>" aria-label="<?= e('Edit ' . $user['full_name']) ?>" aria-haspopup="dialog" aria-controls="edit-user-dialog">Edit</button><?php if (!isset($lockedRoleIds[(int)($user['role_id'] ?? 0)])): ?><button type="button" class="small-button" data-delete-user data-user-id="<?= (int)$user['id'] ?>" data-full-name="<?= e($user['full_name']) ?>" aria-label="<?= e('Delete ' . $user['full_name']) ?>" aria-haspopup="dialog" aria-controls="delete-user-dialog" <?= !$rolesAvailable || (int)$user['id'] === (int)$actor['id'] ? 'disabled' : '' ?> <?= (int)$user['id'] === (int)$actor['id'] ? 'title="You cannot delete your own account."' : '' ?>>Delete</button><?php endif; ?></div></td></tr>
            <?php endforeach; ?>
            <?php if (!$users): ?><tr><td colspan="5" class="empty-state">No users found.</td></tr><?php endif; ?>
            </tbody>
        </table></div>
    </section>
</div>

<dialog class="settings-user-dialog" id="add-user-dialog" aria-labelledby="add-user-dialog-title" <?= $errorForm === 'create_user' && $error !== '' ? 'data-open-on-load="true"' : '' ?>>
    <div class="settings-user-dialog-header"><h2 id="add-user-dialog-title">Add User</h2><button type="button" class="settings-user-dialog-close" data-close-user-dialog aria-label="Close Add User dialog">&times;</button></div>
    <?php if ($errorForm === 'create_user' && $error !== ''): ?><div class="flash-message error" role="alert"><?= e($error) ?></div><?php endif; ?>
    <form method="post" action="<?= app_url('admin/settings/users/save') ?>" class="stacked-form settings-user-create-form">
        <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
        <input type="hidden" name="user_id" value="0">
        <label>Full name<input type="text" name="full_name" maxlength="150" required value="<?= e((string)($createValues['full_name'] ?? '')) ?>" autocomplete="name"></label>
        <label>Username<input type="text" name="username" minlength="3" maxlength="80" pattern="[A-Za-z0-9][A-Za-z0-9._@\-]{2,79}" required value="<?= e((string)($createValues['username'] ?? '')) ?>" autocomplete="off" autocapitalize="none" spellcheck="false"></label>
        <div class="settings-fields">
            <label>Role<select name="role_id" required <?= $rolesAvailable ? '' : 'disabled' ?>><option value="">Choose role</option><?php foreach ($createRoleOptions as $option): ?><option value="<?= (int)$option['id'] ?>" <?= (int)($createValues['role_id'] ?? 0) === (int)$option['id'] ? 'selected' : '' ?>><?= e($option['name']) ?></option><?php endforeach; ?></select></label>
            <label>Status<select name="is_active" required><option value="1" <?= (string)($createValues['is_active'] ?? '1') === '1' ? 'selected' : '' ?>>Active</option><option value="0" <?= (string)($createValues['is_active'] ?? '') === '0' ? 'selected' : '' ?>>Inactive</option></select></label>
        </div>
        <label>Password<input type="password" name="password" minlength="12" maxlength="72" required autocomplete="new-password" aria-describedby="user-password-help"></label>
        <label>Confirm password<input type="password" name="password_confirmation" minlength="12" maxlength="72" required autocomplete="new-password"></label>
        <p class="settings-note" id="user-password-help">Use at least 12 characters, up to 72 bytes.</p>
        <p class="settings-note">At least one usable active administrator with User Management permission must remain.</p>
        <div class="form-actions"><button type="submit" class="primary-button" <?= $rolesAvailable ? '' : 'disabled' ?>>Create user</button><button type="button" class="small-button" data-close-user-dialog>Cancel</button></div>
    </form>
</dialog>
<dialog class="settings-user-dialog" id="edit-user-dialog" aria-labelledby="edit-user-dialog-title" <?= $editingUser ? 'data-open-on-load="true"' : '' ?>>
    <div class="settings-user-dialog-header"><h2 id="edit-user-dialog-title">Edit User</h2><button type="button" class="settings-user-dialog-close" data-close-user-dialog aria-label="Close Edit User dialog">&times;</button></div>
    <?php if (in_array($errorForm, ['edit_user', 'reset_password'], true) && $error !== ''): ?><div class="flash-message error" role="alert"><?= e($error) ?></div><?php endif; ?>
    <form method="post" action="<?= app_url('admin/settings/users/save') ?>" class="stacked-form" id="edit-user-form">
        <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
        <input type="hidden" name="user_id" value="<?= (int)($editingUser['id'] ?? 0) ?>">
        <label>Full name<input type="text" name="full_name" maxlength="150" required value="<?= e((string)($editValues['full_name'] ?? '')) ?>" autocomplete="name"></label>
        <label>Username<input type="text" name="username" minlength="3" maxlength="80" pattern="[A-Za-z0-9][A-Za-z0-9._@\-]{2,79}" required value="<?= e((string)($editValues['username'] ?? '')) ?>" autocomplete="off" autocapitalize="none" spellcheck="false"></label>
        <?php if (!empty($recoveryAdministrator)): ?>
        <?php $recoveryVisible = (int)($editingUser['id'] ?? 0) === (int)$recoveryAdministrator['id']; $recoveryValue = (string)($editValues['recovery_email'] ?? $recoveryAdministrator['recovery_email'] ?? ''); ?>
        <label id="administrator-recovery-email" data-administrator-id="<?= (int)$recoveryAdministrator['id'] ?>" data-email-value="<?= e($recoveryValue) ?>" <?= $recoveryVisible ? '' : 'hidden' ?>>Email Address<input type="email" name="recovery_email" maxlength="254" autocomplete="email" required value="<?= e($recoveryValue) ?>" <?= $recoveryVisible ? '' : 'disabled' ?>></label>
        <?php endif; ?>
        <div class="settings-fields">
            <label>Role<select name="role_id" <?= $adminLocked ? 'hidden' : '' ?> required <?= $rolesAvailable ? '' : 'disabled' ?>><option value="">Choose role</option><?php foreach ($roleOptions as $option): ?><option value="<?= (int)$option['id'] ?>" <?= (int)($adminLocked ? $editingUser['role_id'] : ($editValues['role_id'] ?? 0)) === (int)$option['id'] ? 'selected' : '' ?>><?= e($option['name']) ?></option><?php endforeach; ?></select><input type="text" value="Admin" readonly aria-label="Role" data-locked-admin-field <?= $adminLocked ? '' : 'hidden' ?>></label>
            <label>Status<select name="is_active" <?= $adminLocked ? 'hidden' : '' ?> required><option value="1" <?= (string)($adminLocked ? '1' : ($editValues['is_active'] ?? '')) === '1' ? 'selected' : '' ?>>Active</option><option value="0" <?= (string)($adminLocked ? '1' : ($editValues['is_active'] ?? '')) === '0' ? 'selected' : '' ?>>Inactive</option></select><input type="text" value="Active" readonly aria-label="Status" data-locked-admin-field <?= $adminLocked ? '' : 'hidden' ?>></label>
        </div>
        <p class="settings-note">Role and status changes apply on the next request; affected sessions must sign in again. At least one usable active administrator with User Management permission must remain.</p>
        <div class="form-actions"><button type="submit" class="primary-button" <?= $rolesAvailable ? '' : 'disabled' ?>>Save changes</button><button type="button" class="small-button" data-close-user-dialog>Cancel</button></div>
    </form>
    <div class="settings-divider settings-user-reset"><h3>Reset password</h3><p class="settings-note">Confirm with your current password. Passwords are never displayed or sent back to the form.</p></div>
    <form method="post" action="<?= app_url('admin/settings/users/password') ?>" class="stacked-form">
        <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>"><input type="hidden" name="user_id" value="<?= (int)($editingUser['id'] ?? 0) ?>">
        <label>Your current password<input type="password" name="current_password" required autocomplete="current-password"></label>
        <label>New password<input type="password" name="password" minlength="12" maxlength="72" required autocomplete="new-password" aria-describedby="reset-password-help"></label>
        <label>Confirm new password<input type="password" name="password_confirmation" minlength="12" maxlength="72" required autocomplete="new-password"></label>
        <p class="settings-note" id="reset-password-help">Use at least 12 characters, up to 72 bytes.</p>
        <div class="form-actions"><button type="submit" class="small-button">Reset password</button></div>
    </form>
</dialog>

<dialog class="settings-user-dialog" id="delete-user-dialog" aria-labelledby="delete-user-dialog-title" aria-describedby="delete-user-description" <?= $deletingUser ? 'data-open-on-load="true"' : '' ?>>
    <div class="settings-user-dialog-header"><h2 id="delete-user-dialog-title">Delete User</h2><button type="button" class="settings-user-dialog-close" data-close-user-dialog aria-label="Close Delete User dialog">&times;</button></div>
    <?php if ($errorForm === 'delete_user' && $error !== ''): ?><div class="flash-message error" role="alert"><?= e($error) ?></div><?php endif; ?>
    <p id="delete-user-description">Delete <strong data-delete-user-name><?= e((string)($deletingUser['full_name'] ?? '')) ?></strong>? Account access will be removed. Transaction and audit records will be retained, and the username will remain reserved.</p>
    <form method="post" action="<?= app_url('admin/settings/users/delete') ?>" class="stacked-form">
        <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
        <input type="hidden" name="user_id" value="<?= (int)($deletingUser['id'] ?? 0) ?>">
        <label>Your current password<input type="password" name="current_password" required autocomplete="current-password" <?= $rolesAvailable ? '' : 'disabled' ?>></label>
        <div class="form-actions"><button type="button" class="small-button" data-close-user-dialog>Cancel</button><button type="submit" class="primary-button" <?= !$rolesAvailable || ($deletingUser && (int)$deletingUser['id'] === (int)$actor['id']) ? 'disabled' : '' ?>>Delete</button></div>
    </form>
</dialog>
<script src="<?= app_url('assets/js/admin-user-modal.js?v=' . filemtime(APP_ROOT . '/public/assets/js/admin-user-modal.js')) ?>" defer></script>

