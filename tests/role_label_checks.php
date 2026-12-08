<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || ($probe ?? '') !== '--role-labels') { http_response_code(404); exit; }
define('APP_NAME','Role label verification');
function roleLabelView(int $id, string $file): DOMXPath
{
    sessionFor($id); SessionSecurity::currentAccount();
    $user = UserAccess::account($id); $cashierProfile = $user + ['picture_token'=>null];
    $values = $cashierProfile; $title = 'Profile'; $error = ''; $dashboardProfilePresentation = true;
    ob_start();
    try { include APP_ROOT.'/app/Views/'.$file; }
    finally { $html = ob_get_clean(); }
    $document = new DOMDocument(); $prior = libxml_use_internal_errors(true);
    $document->loadHTML($html); libxml_clear_errors(); libxml_use_internal_errors($prior);
    return new DOMXPath($document);
}
$initial = $pdo->query('SELECT * FROM roles WHERE id IN (1,2) ORDER BY id')->fetchAll();
$roles = [['Cashier','cashier',2]];
$manager = AdminSettingsService::saveRole(1,0,['name'=>'Manager','scope'=>'own','permissions'=>['dashboard']]);
$roles[] = ['Manager','manager',(int)$manager['id']];
foreach (['all','own'] as $scope) {
    foreach (['Manager','Team <Ops> & Support'] as $label) {
        $role = AdminSettingsService::saveRole(1,0,['name'=>$label.' '.$scope,'scope'=>$scope,'permissions'=>['dashboard']]);
        $roles[] = [$label.' '.$scope,$role['slug'],(int)$role['id']];
    }
}
foreach ($roles as [$label,$slug,$roleId]) {
    AdminSettingsService::saveUser(1,3,profile('cashier.one',$slug));
    $before = UserAccess::account(3);
    $view = roleLabelView(3,'cashier/components/profile_menu.php');
    check($_SESSION['user_role_name'] === $label, 'Display name comes from joined database role');
    check($view->evaluate('string(//span[@class="admin-header-role"])') === $label, 'Account header uses assigned role');
    check($view->evaluate('string(//div[@class="cashier-profile-information"]/span[1])') === $label, 'Profile dropdown uses assigned role');
    $view = roleLabelView(3,'cashier/profile.php');
    check($view->evaluate('string(//header/div/p)') === $label, 'Profile page header uses assigned role');
    check(str_starts_with($view->evaluate('string(//div[@class="cashier-profile-preview"]/div/p)'),$label), 'Profile preview uses assigned role');
    check($view->evaluate('string(//div[@class="sidebar-user"]/span)') === $label, 'Shared sidebar uses assigned role');
    check($view->query('//script[not(@src)]')->length === 0, 'Role names rendered as escaped text');
    check(UserAccess::account(3) === $before, 'Role display leaves account data and access unchanged');
    if ($roleId !== 2) {
        $permissions = UserAccess::permissions($before); $scope = $before['role_scope'];
        $session = $_SESSION;
        AdminSettingsService::saveRole(1,$roleId,['name'=>$label.' Renamed','slug'=>$slug,'scope'=>$scope,'permissions'=>$permissions]);
        $_SESSION = $session;
        check(SessionSecurity::currentAccount() !== null && $_SESSION['user_role_name'] === $label.' Renamed', 'Existing session receives role rename on next request');
        check($_SESSION['user_role'] === $before['role'] && $_SESSION['user_permissions'] === $permissions, 'Display name never replaces authorization workspace/permissions');
    }
}
sessionFor(1); SessionSecurity::currentAccount();
check($_SESSION['user_role_name'] === 'Admin', 'Admin retains actual database name');
check($pdo->query('SELECT * FROM roles WHERE id IN (1,2) ORDER BY id')->fetchAll() === $initial, 'Initial role records unchanged');
