<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e($title) ?> | <?= e(APP_NAME) ?></title>
    <link rel="stylesheet" href="<?= app_url('assets/css/global.css') ?>">
    <link rel="stylesheet" href="<?= app_url('assets/css/phase2.css') ?>">
    <link rel="stylesheet" href="<?= app_url('assets/css/admin-settings.css?v=' . filemtime(APP_ROOT . '/public/assets/css/admin-settings.css')) ?>">
</head>
<body class="dashboard-body admin-body">
    <?php require APP_ROOT . '/app/Views/components/app_shell_start.php'; ?>
    <header class="topbar"><div><p class="eyebrow"><?= $page === 'security' ? 'Account' : 'Settings' ?></p><h1><?= e($title) ?></h1></div></header>
    <div class="app-page-content admin-settings">
        <?php require APP_ROOT . '/app/Views/components/flash.php'; ?>
        <?php if (in_array($page, ['users','roles'], true)): ?>
        <nav class="form-actions" aria-label="User Management sections">
            <a class="<?= $page === 'users' ? 'primary-button' : 'small-button' ?>" href="<?= app_url('admin/settings/users') ?>" <?= $page === 'users' ? 'aria-current="page"' : '' ?>>Users</a>
            <a class="<?= $page === 'roles' ? 'primary-button' : 'small-button' ?>" href="<?= app_url('admin/settings/roles') ?>" <?= $page === 'roles' ? 'aria-current="page"' : '' ?>>Roles</a>
        </nav>
        <?php endif; ?>
        <?php if ($error !== '' && !($page === 'users' && in_array($errorForm, ['create_user', 'edit_user', 'reset_password', 'delete_user'], true))): ?><div class="flash-message error" role="alert"><?= e($error) ?></div><?php endif; ?>
        <?php require __DIR__ . '/' . $page . '.php'; ?>
    </div>
    <?php require APP_ROOT . '/app/Views/components/app_shell_end.php'; ?>
</body>
</html>
