<section class="panel-section settings-panel settings-roles" id="roles">
    <div class="panel-header"><div><h2><?= $editingRole ? 'Edit Role' : 'Create Role' ?></h2></div></div>
    <?php if (!$rolesAvailable): ?><p class="settings-note" role="status">Role assignment and user deletion are unavailable until database migrations 016 and 017 are approved and installed.</p><?php endif; ?>
    <form method="post" action="<?= app_url('admin/settings/roles/save') ?>" class="settings-role-create">
        <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
        <input type="hidden" name="role_id" value="<?= (int)($editingRole['id'] ?? 0) ?>">
        <input type="hidden" name="slug" value="<?= e((string)($roleValues['slug'] ?? '')) ?>">
        <fieldset class="settings-permissions" <?= $rolesAvailable ? '' : 'disabled' ?>><legend>Permissions</legend>
        <?php foreach (AdminSettingsService::ROLE_PERMISSIONS as $key=>$label):  ?>
            <label class="settings-check"><input type="checkbox" name="permissions[]" value="<?= e($key) ?>" <?= in_array($key, $roleValues['permissions'] ?? [], true) ? 'checked' : '' ?>><?= e($label) ?></label>
        <?php endforeach; ?>
        </fieldset>
        <label>Access scope<select name="scope" required <?= $rolesAvailable ? '' : 'disabled' ?>><option value="all" <?= ($roleValues['scope'] ?? 'all') === 'all' ? 'selected' : '' ?>>All records</option><option value="own" <?= ($roleValues['scope'] ?? '') === 'own' ? 'selected' : '' ?>>Own records</option></select></label>
        <label for="new-role-name">Role Name</label>
        <div class="settings-role-create-row">
            <input id="new-role-name" name="name" type="text" maxlength="80" placeholder="e.g., Manager" autocomplete="off" required value="<?= e((string)($roleValues['name'] ?? '')) ?>" <?= $rolesAvailable ? '' : 'disabled' ?>>
            <button type="submit" class="primary-button" <?= $rolesAvailable ? '' : 'disabled' ?>><?= $editingRole ? 'Save role changes' : 'Create Role' ?></button><?php if ($editingRole): ?><a class="small-button" href="<?= app_url('admin/settings/roles') ?>">Cancel</a><?php endif; ?>
        </div>
    </form>
    <?php if ($rolesAvailable): ?>
        <div class="table-shell settings-role-list"><table class="data-table"><thead><tr><th scope="col">Role</th><th scope="col">Access scope</th><th scope="col">Permissions</th><th scope="col">Action</th></tr></thead><tbody>
        <?php foreach (($roles ?? []) as $role): $rolePermissions = json_decode((string)$role['permissions'], true) ?: []; ?>
            <tr><td><strong><?= e($role['name']) ?></strong><small class="table-subtext"><?= e($role['slug']) ?><?= (int)$role['is_system'] === 1 ? ' · Initial' : '' ?></small></td>
                <td><?= $role['scope'] === 'all' ? 'All records' : 'Own records' ?></td>
                <td><?= e(implode(', ', array_map(static fn($key) => AdminSettingsService::ROLE_PERMISSIONS[$key] ?? '', $rolePermissions))) ?: 'None' ?></td>
                <td><a class="small-button" href="<?= app_url('admin/settings/roles?edit=' . (int)$role['id']) ?>">Edit</a>
                    <form method="post" action="<?= app_url('admin/settings/roles/delete') ?>" class="inline-form" onsubmit="return confirm('Delete this role?')"><input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>"><input type="hidden" name="role_id" value="<?= (int)$role['id'] ?>"><button type="submit" class="small-button">Delete</button></form></td></tr>
        <?php endforeach; ?>
        <?php if (empty($roles)): ?><tr><td colspan="4" class="empty-state">No roles are configured.</td></tr><?php endif; ?>
        </tbody></table></div>
    <?php endif; ?>
</section>
