<?php
// One presentation for every role. The authenticated workspace selects record-scope routes only.
$sidebarWorkspace = $_SESSION['user_role'] ?? '';
if (!in_array($sidebarWorkspace, ['admin', 'cashier'], true)) {
    throw new LogicException('A valid authenticated workspace is required to render navigation.');
}
$sidebarContext = ['role'=>$sidebarWorkspace, 'role_scope'=>$sidebarWorkspace === 'admin' ? 'all' : 'own'];
$sidebarCan = static fn(string $permission): bool => in_array($permission, $_SESSION['user_permissions'] ?? [], true);
$sidebarIconSource = require __DIR__ . '/admin_icon.php';
$sidebarIcon = static fn(string $name): string => $sidebarIconSource($name, 'sidebar-menu-icon');
$sidebarPath = rtrim((string)parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH), '/');
$sidebarCurrent = static function (string $route) use ($sidebarPath): bool {
    $path = rtrim((string)parse_url(app_url($route), PHP_URL_PATH), '/');
    return $sidebarPath === $path || str_starts_with($sidebarPath, $path . '/');
};
$sidebarRoutes = [];
foreach (array_keys(UserAccess::PERMISSIONS) as $permission) {
    $sidebarRoutes[$permission] = ltrim(UserAccess::modulePath($sidebarContext, $permission), '/');
}
$sidebarLink = static function (string $route, string $label, string $icon) use ($sidebarCurrent): array {
    return ['route'=>$route, 'label'=>$label, 'icon'=>$icon, 'active'=>$sidebarCurrent($route)];
};
$sidebarItems = [];
if ($sidebarCan('dashboard')) { $sidebarItems[] = $sidebarLink($sidebarRoutes['dashboard'], 'Dashboard', 'dashboard'); }
if ($sidebarCan('pos') || $sidebarCan('orders') || $sidebarCan('payments')) {
    $children = [];
    if ($sidebarCan('orders')) { $children[] = $sidebarLink($sidebarRoutes['orders'], 'Pending Orders', 'clipboard'); }
    if ($sidebarCan('payments')) { $children[] = $sidebarLink($sidebarRoutes['payments'], 'Payment History', 'receipt'); }
    $route = $sidebarRoutes[$sidebarCan('pos') ? 'pos' : ($sidebarCan('orders') ? 'orders' : 'payments')];
    $sidebarItems[] = $sidebarLink($route, 'Point of Sale', 'cart') + ['group'=>'pos', 'children'=>$children];
}
if ($sidebarCan('reports')) { $sidebarItems[] = $sidebarLink($sidebarRoutes['reports'], 'Sales Report', 'chart'); }
if ($sidebarCan('products')) { $sidebarItems[] = $sidebarLink($sidebarRoutes['products'], 'Product', 'product'); }
if ($sidebarCan('inventory')) {
    $sidebarItems[] = $sidebarLink($sidebarRoutes['inventory'], 'Inventory', 'inventory') + ['group'=>'inventory', 'children'=>[
        $sidebarLink('admin/recipes#finished-goods', 'Recipe', 'recipe'),
        $sidebarLink('admin/addons', 'Add-ons', 'addon'),
    ]];
}
// Account security is existing session-owned access, independent of module permissions.
$sidebarSecurityRoute = 'account/security';
$children = [];
if ($sidebarCan('settings')) { $children[] = $sidebarLink($sidebarRoutes['settings'], 'Store Information', 'store'); }
if ($sidebarCan('user_management')) {
    $link = $sidebarLink($sidebarRoutes['user_management'], 'User Management', 'users');
    $link['active'] = $link['active'] || $sidebarCurrent('admin/settings/roles');
    $children[] = $link;
}
$children[] = $sidebarLink($sidebarSecurityRoute, 'Account Security', 'security');
$sidebarSettingsRoute = $sidebarCan('settings') ? $sidebarRoutes['settings'] : ($sidebarCan('user_management') ? $sidebarRoutes['user_management'] : $sidebarSecurityRoute);
$sidebarItems[] = $sidebarLink($sidebarSettingsRoute, 'Settings', 'settings')
    + ['group'=>'settings', 'children'=>$children];
?>
<link rel="stylesheet" href="<?= app_url('assets/css/admin-sidebar.css?v=' . filemtime(APP_ROOT . '/public/assets/css/admin-sidebar.css')) ?>">
<aside class="sidebar app-sidebar" id="app-sidebar">
    <div class="brand-block sidebar-brand"><img class="sidebar-brand-logo" src="<?= app_url('assets/images/gabols-sidebar-logo.png') ?>" alt="Gabol's" width="866" height="288"></div>
    <nav class="sidebar-nav" aria-label="Main navigation">
        <?php foreach ($sidebarItems as $item): ?>
        <?php $children = $item['children'] ?? []; $open = $item['active'] || (bool)array_filter($children, static fn(array $child): bool => $child['active']);
            if (($item['group'] ?? '') === 'inventory') { $open = $open || $sidebarCurrent('admin/ingredients'); } ?>
        <?php if ($children): ?><div class="admin-nav-group<?= $open ? ' is-open' : '' ?>"><?php endif; ?>
        <a href="<?= app_url($item['route']) ?>" class="nav-item <?= $open ? 'active' : '' ?>" <?= $item['active'] ? 'aria-current="page"' : '' ?> <?= $children ? 'aria-expanded="' . ($open ? 'true' : 'false') . '" aria-controls="sidebar-' . e($item['group']) . '-submenu"' : '' ?>><?= $sidebarIcon($item['icon']) ?><?= e($item['label']) ?><?php if ($children): ?><span class="admin-nav-chevron" aria-hidden="true"><?= $open ? '▾' : '›' ?></span><?php endif; ?></a>
        <?php if ($children): ?>
            <ul class="admin-nav-submenu" id="sidebar-<?= e($item['group']) ?>-submenu" aria-label="<?= e($item['label']) ?>" <?= $open ? '' : 'hidden' ?>>
                <?php foreach ($children as $child): ?>
                <li><a href="<?= app_url($child['route']) ?>" class="nav-item admin-subnav-item <?= $child['active'] ? 'active' : '' ?>" <?= $child['active'] ? 'aria-current="page"' : '' ?>><?= $sidebarIcon($child['icon']) ?><?= e($child['label']) ?></a></li>
                <?php endforeach; ?>
            </ul>
        </div>
        <?php endif; ?>
        <?php endforeach; ?>
    </nav>
    <div class="sidebar-footer">
        <div class="sidebar-user"><span><?= e($_SESSION['user_role_name'] ?? 'Unassigned') ?></span><strong><?= e($_SESSION['user_name'] ?? 'User') ?></strong></div>
        <form class="logout-form" method="post" action="<?= app_url('logout') ?>">
            <input type="hidden" name="csrf_token" value="<?= e(generate_csrf_token()) ?>">
            <button type="submit" class="nav-item sidebar-logout"><?= $sidebarIcon('logout') ?>Logout</button>
        </form>
    </div>
</aside>
