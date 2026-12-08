<?php
declare(strict_types=1);
// Reuse the real form/controller helpers loaded by role_form_checks.php.
if (PHP_SAPI !== 'cli' || ($probe ?? '') !== '--permission-combinations') { http_response_code(404); exit; }

$catalog = array_keys(AdminSettingsService::ROLE_PERMISSIONS);
$selectionCount = 1 << count($catalog);
$combinationCount = 2 * $selectionCount;
$originalRoles = $pdo->query('SELECT * FROM roles WHERE id IN (1,2) ORDER BY id')->fetchAll();
$originalAdmins = $pdo->query('SELECT * FROM users WHERE id IN (1,2) ORDER BY id')->fetchAll();
$edit = AdminSettingsService::saveRole(1,0,['name'=>'Arbitrary access','slug'=>'arbitrary-access','scope'=>'all','permissions'=>[]]);
$editId = (int)$edit['id'];
AdminSettingsService::saveUser(1,3,profile('cashier.one','arbitrary-access'));
$blank = roleControllerView(0);
$paths = [];
foreach (array_keys(require APP_ROOT.'/routes/web.php') as $path) {
    if (!preg_match('~^/(admin|cashier)/~',$path)) { continue; }
    $permission = UserAccess::permissionForPath($path);
    if ($permission !== null) { $paths[$path] = $permission; }
}
$requested = ['dashboard','inventory','products','reports']; $requestedVerified = [];
foreach (['all','own'] as $scope) {
for ($mask=0; $mask<$selectionCount; $mask++) {
    $permissions = [];
    foreach ($catalog as $bit=>$permission) { if ($mask & (1 << $bit)) { $permissions[] = $permission; } }
    sort($permissions);
    // Reverse normal form order to exercise backend canonicalization without losing selections.
    $post = roleFormPost($blank, $scope.' Combination '.$mask, array_reverse($permissions), $scope);
    check(($post['permissions'] ?? []) === array_reverse($permissions), 'All selected checkbox values survive submission');
    $created = AdminSettingsService::saveRole(1,0,$post); $createdId = (int)$created['id'];
    $row = $pdo->query('SELECT scope,permissions FROM roles WHERE id='.$createdId)->fetch();
    check($row['scope']===$scope && json_decode($row['permissions'],true)===$permissions, 'Every combination is valid when creating a role under either scope');
    $createdView = roleControllerView($createdId);
    check(roleCheckedPermissions($createdView)===$permissions, 'Created combination reopens with all selections');
    AdminSettingsService::deleteRole(1,$createdId);

    $post = roleFormPost(roleControllerView($editId), 'Arbitrary access', array_reverse($permissions), $scope);
    AdminSettingsService::saveRole(1,$editId,$post);
    $row = $pdo->query('SELECT scope,permissions FROM roles WHERE id='.$editId)->fetch();
    check($row['scope']===$scope && json_decode($row['permissions'],true)===$permissions, 'Every combination is valid when editing a role under either scope');
    foreach (['save','refresh','reopen Edit Role'] as $step) {
        $view = roleControllerView($editId);
        check(roleCheckedPermissions($view)===$permissions, 'All selections persist after '.$step);
        check($view->evaluate('string(//select[@name="scope"]/option[@selected]/@value)')===$scope, 'Record scope persists after '.$step);
    }
    sessionFor(3); $account = SessionSecurity::currentAccount();
    check($account!==null && UserAccess::permissions($account)===$permissions && $_SESSION['user_permissions']===$permissions, 'Assigned permissions are exact; neither scope grants extra modules');
    foreach ($paths as $path=>$permission) {
        $namespace = $scope==='all' || in_array($permission,['reports','products','inventory','settings','user_management'],true) ? 'admin' : 'cashier';
        check(UserAccess::allowsPath($account,$path)===(str_starts_with($path,'/'.$namespace.'/') && in_array($permission,$permissions,true)), 'Arbitrary combination controls each page/API path');
    }
    if ($permissions===$requested) {
        $requestedVerified[$scope] = true;
        $workspace=$scope==='all'?'admin':'cashier';
        ob_start(); include APP_ROOT.'/app/Views/components/'.$workspace.'_sidebar.php'; $sidebar = ob_get_clean();
        foreach (['dashboard','reports','products','inventory'] as $module) {
            $namespace=$module==='dashboard'?$workspace:'admin';
            check(str_contains($sidebar,'href="/'.$namespace.'/'.$module.'"'), 'Requested module is visible in sidebar');
        }
        foreach (['pos','pending-orders','payments','settings/users','settings/store'] as $module) {
            check(!str_contains($sidebar,'href="/admin/'.$module.'"') && !str_contains($sidebar,'href="/cashier/'.$module.'"'), 'Unchecked module is absent from sidebar');
        }
    }
}
}
check(count($requestedVerified)===2, 'Dashboard, Sales Report, Products and Inventory explicitly verified under both scopes');
$before = $pdo->query('SELECT permissions FROM roles WHERE id='.$editId)->fetchColumn();
foreach (['products', ['dashboard','unknown_permission'], ['dashboard',true]] as $invalid) {
    rejects(fn()=>AdminSettingsService::saveRole(1,$editId,['name'=>'Arbitrary access','slug'=>'arbitrary-access','scope'=>'all','permissions'=>$invalid]), 'valid role permissions');
    check($pdo->query('SELECT permissions FROM roles WHERE id='.$editId)->fetchColumn()===$before, 'Invalid submissions preserve the saved combination');
}
check($pdo->query('SELECT * FROM roles WHERE id IN (1,2) ORDER BY id')->fetchAll()===$originalRoles, 'Initial Admin/Cashier role data preserved');
check($pdo->query('SELECT * FROM users WHERE id IN (1,2) ORDER BY id')->fetchAll()===$originalAdmins, 'Initial administrator assignments and access preserved');
check((int)$pdo->query('SELECT amount FROM history WHERE id=1')->fetchColumn()===12345, 'Transaction history preserved');
