<?php $profileDisplayName = trim($cashierProfile['full_name']) !== '' ? $cashierProfile['full_name'] : $cashierProfile['username']; ?>
<details class="cashier-profile-menu" data-cashier-profile-menu>
    <summary <?= !empty($dashboardProfilePresentation) ? 'class="admin-header-identity"' : '' ?> aria-label="Open your profile">
        <span class="cashier-profile-avatar <?= !empty($dashboardProfilePresentation) ? 'admin-header-avatar' : '' ?>" aria-hidden="true"><svg viewBox="0 0 48 48"><circle cx="24" cy="17" r="7"></circle><path d="M10 40v-3a14 14 0 0 1 28 0v3"></path></svg><?php if ($cashierProfile['picture_token']): ?><img class="cashier-profile-photo" src="<?= e(app_url('account/profile/picture?v=' . $cashierProfile['picture_token'])) ?>" alt="" data-profile-photo><?php endif; ?></span>
        <?php if (!empty($dashboardProfilePresentation)): ?><span class="admin-header-details"><span class="admin-header-name"><?= e($profileDisplayName) ?></span><span class="admin-header-role"><?= e($_SESSION['user_role_name'] ?? 'Unassigned') ?></span></span><?php endif; ?>
        <svg class="cashier-profile-chevron" viewBox="0 0 20 20" aria-hidden="true"><path d="m5 7 5 5 5-5"></path></svg>
    </summary>
    <div class="cashier-profile-dropdown">
        <div class="cashier-profile-information"><strong><?= e($profileDisplayName) ?></strong><span><?= e($_SESSION['user_role_name'] ?? 'Unassigned') ?></span><span>Username: <?= e($cashierProfile['username']) ?></span><?php if (is_string($user['email'] ?? null) && trim($user['email']) !== ''): ?><span><?= e($user['email']) ?></span><?php endif; ?></div>
        <a href="<?= app_url('account/profile') ?>">Edit Profile</a>
        <form class="logout-form" method="post" action="<?= app_url('logout') ?>"><input type="hidden" name="csrf_token" value="<?= e(generate_csrf_token()) ?>"><button type="submit">Logout</button></form>
    </div>
</details>
