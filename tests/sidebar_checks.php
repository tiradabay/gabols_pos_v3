<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || ($probe ?? '') !== '--sidebar') { http_response_code(404); exit; }

function sidebarTestView(array $account, string $path, string $entry = 'sidebar'): array
{
    $_SESSION = ['user_role'=>UserAccess::workspace($account), 'user_permissions'=>UserAccess::permissions($account), 'user_name'=>'Test <Account>'];
    $_SERVER['REQUEST_URI'] = $path;
    ob_start();
    try { include APP_ROOT.'/app/Views/components/'.$entry.'.php'; }
    finally { $html = ob_get_clean(); }
    $document = new DOMDocument(); $prior = libxml_use_internal_errors(true);
    $document->loadHTML($html); libxml_clear_errors(); libxml_use_internal_errors($prior);
    return [new DOMXPath($document), $html];
}

$initial = $pdo->query('SELECT * FROM roles WHERE id IN (1,2) ORDER BY id')->fetchAll();
$baseAccount = UserAccess::account(3);
$permissions = array_keys(UserAccess::PERMISSIONS);
foreach (['all','own'] as $scope) {
    foreach (range(0,(1<<count($permissions))-1) as $mask) {
        $selected = array_values(array_filter($permissions, static fn(string $permission, int $index): bool => (bool)($mask & (1<<$index)), ARRAY_FILTER_USE_BOTH));
        $account = array_replace($baseAccount, ['role'=>$scope === 'all' ? 'admin' : 'cashier', 'role_scope'=>$scope, 'role_slug'=>'arbitrary-future-role', 'role_permissions'=>json_encode($selected)]);
        [$view] = sidebarTestView($account, '/admin/reports');
        check($view->query('//aside[@id="app-sidebar" and @class="sidebar app-sidebar"]')->length === 1, 'Same component for every role/scope');
        check($view->query('//nav//svg[not(@class="sidebar-menu-icon")]')->length === 0, 'Every navigation icon uses the shared bounded size');
        check($view->query('//div[contains(@class,"admin-nav-group") and not(ul/li)]')->length === 0, 'No empty groups add gaps or scrolling');
        foreach ($view->query('//nav//a') as $link) {
            $path = (string)parse_url($link->getAttribute('href'), PHP_URL_PATH);
            check(UserAccess::allowsPath($account,$path), 'Sidebar never links to an unpermitted module or scope');
        }
        foreach ($permissions as $permission) {
            $route = UserAccess::modulePath($account,$permission);
            check(($view->query('//nav//a[@href="'.$route.'"]')->length > 0) === in_array($permission,$selected,true), 'Module visibility exactly matches assigned permissions');
        }
        check($view->query('//form[@action="/logout" and @method="post"]//input[@name="csrf_token"]')->length === 1, 'Logout security retained');
    }
}

// Fresh database roles need no dedicated template or CSS, including on cross-workspace pages.
foreach (['all','own'] as $scope) {
    $role = AdminSettingsService::saveRole(1,0,['name'=>'Future '.$scope,'scope'=>$scope,'permissions'=>['dashboard','orders','reports','products','inventory','user_management']]);
    $roleId = (int)$role['id'];
    AdminSettingsService::saveUser(1,3,profile('cashier.one','future-'.$scope));
    sessionFor(3); $account = SessionSecurity::currentAccount();
    [$view,$html] = sidebarTestView($account,'/admin/settings/roles?edit='.$roleId);
    check($view->query('//a[@href="/admin/settings/users" and @aria-current="page"]')->length === 1, 'Roles page highlights User Management');
    check($view->query('//ul[@id="sidebar-settings-submenu" and not(@hidden)]')->length === 1, 'Current group opens automatically');
    check($view->query('//strong[text()="Test <Account>"]')->length === 1, 'Account label remains escaped');
    foreach (['admin_sidebar','cashier_sidebar'] as $entry) {
        [, $compatibility] = sidebarTestView($account,'/admin/settings/roles?edit='.$roleId,$entry);
        check($compatibility === $html, 'Compatibility entry points render identical navigation');
    }
    [$view] = sidebarTestView($account,'/admin/ingredients/restock');
    check($view->query('//ul[@id="sidebar-inventory-submenu" and not(@hidden)]')->length === 1, 'Inventory action routes preserve group context');
    AdminSettingsService::saveRole(1,$roleId,['name'=>'Renamed '.$scope,'slug'=>'renamed-'.$scope,'scope'=>$scope,'permissions'=>['products']]);
    sessionFor(3); $account = SessionSecurity::currentAccount();
    [$view] = sidebarTestView($account,'/admin/products');
    check($view->query('//a[@href="/admin/products" and @aria-current="page"]')->length === 1 && $view->query('//a[@href="/admin/reports"]')->length === 0, 'Updated/renamed database role inherits UI and refreshed permissions');
}
check($pdo->query('SELECT * FROM roles WHERE id IN (1,2) ORDER BY id')->fetchAll() === $initial, 'Original Admin/Cashier definitions unchanged');
check((int)$pdo->query('SELECT amount FROM history WHERE id=1')->fetchColumn() === 12345, 'Historical data unchanged');

// The original failure was CSS scoped to workspace/body combinations that can differ.
$css = file_get_contents(APP_ROOT.'/public/assets/css/admin-sidebar.css');
check(!preg_match('/body\.(?:admin|cashier)-body\s+\.(?:admin|cashier)-sidebar/', $css), 'Sidebar CSS never depends on role/body combinations');
check((bool)preg_match('/\.app-sidebar \.sidebar-menu-icon\s*\{[^}]*width:\s*18px;[^}]*height:\s*18px;/', $css), 'All sidebar icons have fixed 18px dimensions');
check((bool)preg_match('/\.app-sidebar\s*\{[^}]*overflow:\s*hidden;/', $css), 'Outer sidebar avoids duplicate scrollbars');
check((bool)preg_match('/\.app-sidebar \.sidebar-nav\s*\{[^}]*min-height:\s*0;[^}]*overflow-y:\s*auto;/', $css), 'Only overflowing navigation scrolls');
check((bool)preg_match('/@media\s*\(max-width:\s*900px\)[^{]*\{\s*body\.dashboard-body \.app-sidebar/', $css), 'Every role uses the existing responsive drawer breakpoint');
