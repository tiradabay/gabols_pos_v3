<?php
declare(strict_types=1);
// Exercise the actual form, POST encoding, service and controller rendering.
if (PHP_SAPI !== 'cli' || !in_array($probe ?? '', ['--role-form','--permission-combinations'], true)) { http_response_code(404); exit; }
require APP_ROOT.'/app/Controllers/AdminSettingsController.php';
if (!defined('APP_NAME')) { define('APP_NAME', 'User Management test'); }

$controller = (new ReflectionClass(AdminSettingsController::class))->newInstanceWithoutConstructor();
$rolesView = new ReflectionMethod($controller, 'rolesView');
function roleControllerView(int $id): DOMXPath
{
    sessionFor(1); SessionSecurity::currentAccount();
    $_SERVER['REQUEST_URI'] = '/admin/settings/roles'.($id ? '?edit='.$id : '');
    ob_start();
    try { $GLOBALS['rolesView']->invoke($GLOBALS['controller'], UserAccess::account(1), $id); }
    finally { $html = ob_get_clean(); }
    $document = new DOMDocument(); $prior = libxml_use_internal_errors(true);
    $document->loadHTML($html); libxml_clear_errors(); libxml_use_internal_errors($prior);
    return new DOMXPath($document);
}
function roleFormPost(DOMXPath $view, string $name, array $permissions, string $scope = 'all'): array
{
    $parts = [];
    foreach ($view->query('//form[contains(@action,"roles/save")]//input[@type="hidden"]') as $input) {
        $parts[] = urlencode($input->getAttribute('name')).'='.urlencode($input->getAttribute('value'));
    }
    $parts[] = 'name='.urlencode($name); $parts[] = 'scope='.urlencode($scope);
    foreach ($permissions as $permission) {
        check($view->query('//form[contains(@action,"roles/save")]//input[@type="checkbox" and @name="permissions[]" and @value="'.$permission.'"]')->length === 1, 'Selected permission is a successful form control');
        $parts[] = 'permissions%5B%5D='.urlencode($permission);
    }
    parse_str(implode('&', $parts), $post);
    return $post;
}
function roleCheckedPermissions(DOMXPath $view): array
{
    $permissions = [];
    foreach ($view->query('//form[contains(@action,"roles/save")]//input[@name="permissions[]" and @checked]') as $input) {
        $permissions[] = $input->getAttribute('value');
    }
    sort($permissions); return $permissions;
}

$selected = ['dashboard','inventory','orders','payments','pos','products','reports'];
$post = roleFormPost(roleControllerView(0), 'Manager', $selected);
check($post['permissions'] === $selected, 'Checkbox array survives normal form POST encoding');
$saved = AdminSettingsService::saveRole(1, (int)$post['role_id'], $post); $id = (int)$saved['id'];
$stored = $pdo->query('SELECT permissions FROM roles WHERE id='.$id)->fetchColumn();
check(json_decode($stored, true) === $selected, 'All selected Manager permissions persist in the database');
foreach (['after redirect','refresh','reopen Edit Role'] as $step) {
    $view = roleControllerView($id);
    check(roleCheckedPermissions($view) === $selected, 'Selected permissions are checked '.$step);
    check($view->evaluate('string(//form[contains(@action,"roles/save")]//select[@name="scope"]/option[@selected]/@value)') === 'all', 'All-record scope is preserved '.$step);
    $display = $view->evaluate('string(//tr[td/strong[text()="Manager"]]/td[3])');
    foreach ($selected as $permission) {
        check(str_contains($display, UserAccess::PERMISSIONS[$permission]), 'Table displays saved permission '.$step);
    }
}
$post = roleFormPost(roleControllerView($id), 'Manager', ['products','reports']);
AdminSettingsService::saveRole(1, $id, $post);
check(roleCheckedPermissions(roleControllerView($id)) === ['products','reports'], 'Edited permissions replace old selections after reopening');
$before = $pdo->query('SELECT permissions FROM roles WHERE id='.$id)->fetchColumn();
$post['permissions'] = ['root'];
rejects(fn()=>AdminSettingsService::saveRole(1, $id, $post), 'valid role permissions');
$post['permissions'] = 'reports';
rejects(fn()=>AdminSettingsService::saveRole(1, $id, $post), 'valid role permissions');
check($pdo->query('SELECT permissions FROM roles WHERE id='.$id)->fetchColumn() === $before, 'Rejected submissions preserve saved permissions');
$post = roleFormPost(roleControllerView($id), 'Manager', []);
AdminSettingsService::saveRole(1, $id, $post);
check(roleCheckedPermissions(roleControllerView($id)) === [], 'Intentionally clearing every permission remains supported');
check(trim(roleControllerView($id)->evaluate('string(//tr[td/strong[text()="Manager"]]/td[3])')) === 'None', 'Empty permissions display accurately');

// Multiple selections must remain independent of record scope and Dashboard.
$initialRoles = $pdo->query('SELECT * FROM roles WHERE id IN (1,2) ORDER BY id')->fetchAll();
AdminSettingsService::saveUser(1,3,profile('cashier.one','manager'));
foreach ([['own',['dashboard','orders']], ['all',['dashboard','orders']],
          ['own',['orders','payments','pos']], ['all',['products','reports']],
          ['own',['dashboard','inventory','products','reports']], ['own',['settings','user_management']]] as [$scope,$permissions]) {
    sort($permissions);
    $post = roleFormPost(roleControllerView($id), 'Manager', $permissions, $scope);
    check($post['permissions'] === $permissions, 'Every selected checkbox is included in one POST');
    AdminSettingsService::saveRole(1,$id,$post);
    $stored = $pdo->query('SELECT permissions,scope FROM roles WHERE id='.$id)->fetch();
    check(json_decode($stored['permissions'],true) === $permissions && $stored['scope'] === $scope, 'Multiple permissions persist without scope granting extra modules');
    foreach (['save','refresh','reopen'] as $step) {
        $view = roleControllerView($id);
        check(roleCheckedPermissions($view) === $permissions, 'Every selection remains checked after '.$step);
        check($view->evaluate('string(//select[@name="scope"]/option[@selected]/@value)') === $scope, 'Record scope survives '.$step);
    }
    sessionFor(3); $account = SessionSecurity::currentAccount();
    check($_SESSION['user_permissions'] === $permissions, 'Assigned session gets precisely the selected permission set');
    if ($scope==='own') {
        check(UserAccess::allowsPath($account,'/admin/settings/profile/save')===in_array('settings',$permissions,true),'Shared Settings profile aliases require explicit Settings permission');
    }
    $workspace = $scope === 'own' ? 'cashier' : 'admin';
    ob_start(); include APP_ROOT.'/app/Views/components/'.$workspace.'_sidebar.php'; $sidebar = ob_get_clean();
    $document = new DOMDocument(); $prior = libxml_use_internal_errors(true);
    $document->loadHTML($sidebar); libxml_clear_errors(); libxml_use_internal_errors($prior); $sidebarView = new DOMXPath($document);
    foreach ($sidebarView->query('//nav//a[@href]') as $link) {
        $path = parse_url($link->getAttribute('href'),PHP_URL_PATH);
        check(UserAccess::allowsPath($account,$path), 'Sidebar exposes only assigned module links');
    }
    foreach (array_keys(require APP_ROOT.'/routes/web.php') as $path) {
        if (!preg_match('~^/(admin|cashier)/~',$path)) { continue; }
        $permission = UserAccess::permissionForPath($path);
        if ($permission === null) { continue; }
        $namespace=in_array($permission,['reports','products','inventory','settings','user_management'],true)?'admin':$workspace;
        $expected = str_starts_with($path,'/'.$namespace.'/') && in_array($permission,$permissions,true);
        check(UserAccess::allowsPath($account,$path) === $expected, 'Page/API permissions remain independent of record scope: '.$path);
    }
}
check($pdo->query('SELECT * FROM roles WHERE id IN (1,2) ORDER BY id')->fetchAll() === $initialRoles, 'Multiple-selection validation preserves initial Admin/Cashier roles');
