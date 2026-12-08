<!DOCTYPE html>
<html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><title><?= e($title) ?> | <?= e(APP_NAME) ?></title><link rel="stylesheet" href="<?= app_url('assets/css/global.css') ?>"><link rel="stylesheet" href="<?= app_url('assets/css/cashier.css?v=' . filemtime(APP_ROOT . '/public/assets/css/cashier.css')) ?>"><script src="<?= app_url('assets/js/cashier-profile.js?v=' . filemtime(APP_ROOT . '/public/assets/js/cashier-profile.js')) ?>" defer></script></head>
<body class="dashboard-body cashier-body cashier-profile-page">
<?php require APP_ROOT . '/app/Views/components/app_shell_start.php'; ?>
<header class="topbar"><div><p><?= e($_SESSION['user_role_name'] ?? 'Unassigned') ?></p></div><?php require APP_ROOT . '/app/Views/cashier/components/profile_menu.php'; ?></header>
<div class="app-page-content">
<section class="panel-section cashier-profile-card" aria-labelledby="profile-title"><div class="panel-header"><div><h1 id="profile-title">Edit Profile</h1><p class="muted-copy">Your display name and profile picture.</p></div><a class="small-button" href="<?= app_url(UserAccess::landing($user)) ?>">Back</a></div>
<?php require APP_ROOT . '/app/Views/components/flash.php'; ?>
<?php if ($error !== ''): ?><p class="flash-message error" role="alert"><?= e($error) ?></p><?php endif; ?>
<div class="cashier-profile-preview"><span class="cashier-profile-avatar" aria-hidden="true"><svg viewBox="0 0 48 48"><circle cx="24" cy="17" r="7"></circle><path d="M10 40v-3a14 14 0 0 1 28 0v3"></path></svg><?php if ($cashierProfile['picture_token']): ?><img class="cashier-profile-photo" data-profile-photo src="<?= e(app_url('account/profile/picture?v=' . $cashierProfile['picture_token'])) ?>" alt=""><?php endif; ?></span><div><strong><?= e($cashierProfile['full_name']) ?></strong><p><?= e($_SESSION['user_role_name'] ?? 'Unassigned') ?> · <?= e($cashierProfile['username']) ?></p></div></div>
<form class="stacked-form" method="post" action="<?= app_url('account/profile/save') ?>" enctype="multipart/form-data"><input type="hidden" name="csrf_token" value="<?= e(generate_csrf_token()) ?>">
<label>Display name<input type="text" name="full_name" maxlength="150" required autocomplete="name" value="<?= e($values['full_name']) ?>"></label>
<label>Profile picture<input type="file" name="profile_picture" accept="image/jpeg,image/png,image/webp" aria-describedby="picture-help"></label><p class="muted-copy" id="picture-help">JPG, PNG or WebP · up to 2 MB · up to 4096 pixels per side and 12 megapixels. Leave blank to keep your picture.</p>
<?php if ($cashierProfile['picture_token']): ?><label class="cashier-profile-remove"><input type="checkbox" name="remove_picture" value="1">Remove current profile picture</label><?php endif; ?>
<div class="form-actions"><button type="submit" class="primary-button">Save profile</button></div></form></section>
</div><?php require APP_ROOT . '/app/Views/components/app_shell_end.php'; ?></body></html>
