<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || ($probe ?? '') !== '--account-security') { http_response_code(404); exit; }
$routes = require APP_ROOT.'/routes/web.php';
check($routes['/account/security']['method'] === 'security' && $routes['/account/security/password']['method'] === 'changePassword', 'Shared routes reuse existing security handlers');
$account = UserAccess::account(3); $permissions = array_keys(UserAccess::PERMISSIONS);
foreach (['all','own'] as $scope) {
    for ($mask=0; $mask<(1<<count($permissions)); $mask++) {
        $selected = array_values(array_filter($permissions,static fn(string $permission,int $index): bool => (bool)($mask & (1<<$index)),ARRAY_FILTER_USE_BOTH));
        $user = array_replace($account,['role'=>$scope === 'all' ? 'admin' : 'cashier','role_scope'=>$scope,'role_slug'=>'future-security-role','role_permissions'=>json_encode($selected)]);
        foreach (['/account/security','/account/security/password','/admin/settings/security','/admin/settings/security/password'] as $path) {
            check(UserAccess::permissionForPath($path) === null && UserAccess::allowsPath($user,$path), 'Account security available under every permission/scope combination');
        }
        foreach (['/admin/settings/store','/admin/settings/store/save','/admin/settings/users','/admin/settings/users/password','/admin/settings/roles/save'] as $path) {
            $required = UserAccess::permissionForPath($path);
            check(UserAccess::allowsPath($user,$path) === in_array($required,$selected,true), 'Self-service security never grants system/User Management access');
        }
        check(!UserAccess::allowsPath($user,'/account/security/1'), 'No account-selecting route is authorized');
    }
}
check(!UserAccess::allowsPath(array_replace($account,['is_active'=>0]),'/account/security'), 'Inactive account denied security access');
check(!UserAccess::allowsPath(array_replace($account,['deleted_at'=>'2026-12-05']),'/account/security'), 'Deleted account denied security access');
check(UserAccess::landing(array_replace($account,['role_permissions'=>'[]'])) === '/account/security', 'Permissionless role has shared self-service landing');
foreach (['--security-page'=>200,'--security-page-all'=>200,'--security-legacy'=>200,'--security-query'=>403,
    '--security-target'=>403,'--security-privileged'=>403,'--security-csrf'=>403,'--security-method'=>405,
    '--security-bad-current'=>400,'--security-confirmation'=>400,'--security-success'=>303,'--security-anonymous'=>401,'--security-inactive'=>401] as $mode=>$status) {
    $process = proc_open([PHP_BINARY,__DIR__.'/user_management_test.php',$mode],[1=>['pipe','w'],2=>['pipe','w']],$pipes);
    check(is_resource($process), 'Security endpoint probe starts');
    $output = stream_get_contents($pipes[1]); $errors = stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]); $exit = proc_close($process);
    check($exit === 0 && $errors === '' && str_contains($output,'HTTP '.$status.'; history=12345'), 'Security endpoint expected response: '.$mode);
    check(str_contains($output,'otherUnchanged=1'), 'Other account and password unchanged: '.$mode);
    if ($mode === '--security-success') {
        check(str_contains($output,'ownChanged=1') && str_contains($output,'tokenConsumed=1') && str_contains($output,'sessionCleared=1'), 'Successful change hashes password, consumes recovery tokens and logs out');
    } elseif ($mode !== '--security-inactive') { check(str_contains($output,'ownUnchanged=1'), 'Page/rejected request leaves own account unchanged'); }
    if ($status === 200) {
        $document = new DOMDocument(); $prior = libxml_use_internal_errors(true); $document->loadHTML($output); libxml_clear_errors(); libxml_use_internal_errors($prior);
        $view = new DOMXPath($document);
        check($view->query('//form[@action="/account/security/password"]')->length === 1, 'Every scope uses one password form');
        check($view->query('//input[@name="user_id" or @name="role_id" or @name="is_active"]')->length === 0, 'Security form cannot select or privilege an account');
        check($view->query('//nav//a[@href="/account/security"]')->length > 0, 'Security always available in shared navigation');
        check($view->query('//nav//a[@href="/admin/settings/store" or @href="/admin/settings/users"]')->length === 0, 'Permissionless user sees no system administration links');
        check(str_contains($output,'Update the password for your own account.') && !str_contains($output,'current Admin account'), 'Shared page has role-neutral copy');
    }
}
