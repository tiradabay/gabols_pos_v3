<?php
declare(strict_types=1);
// Run through user_management_test.php --role-access to reuse its isolated fixtures.
if (PHP_SAPI !== 'cli' || !defined('APP_ROOT') || ($probe ?? '') !== '--role-access') { http_response_code(403); exit; }

function roleAccessSidebar(string $workspace): string
{
    ob_start();
    include APP_ROOT.'/app/Views/components/'.$workspace.'_sidebar.php';
    return ob_get_clean();
}

$role=AdminSettingsService::saveRole(1,0,['name'=>'Page Reviewer','slug'=>'page-reviewer','permissions'=>['reports']]);
$roleId=(int)$role['id'];
$peer=AdminSettingsService::saveUser(1,0,profile('access.peer','page-reviewer')+['password'=>$password,'password_confirmation'=>$password]);
AdminSettingsService::saveUser(1,3,profile('cashier.one','page-reviewer'));
$editing=AdminSettingsService::user(1,3);
$xp=view(['editingUser'=>$editing,'values'=>$editing]);
$id=(string)$roleId;
check($xp->query('//dialog[@id="add-user-dialog"]//select[@name="role_id"]/option[@value="'.$id.'"]')->length===1,'Created role appears in Add User on next page load');
check($xp->evaluate('string(//dialog[@id="add-user-dialog"]//select[@name="role_id"]/option[@value="'.$id.'"])')==='Page Reviewer','Role label comes from database');
check($xp->query('//form[input[@name="user_id" and @value="3"]]//select[@name="role_id"]/option[@value="'.$id.'" and @selected]')->length===1,'Created role appears and is selected in Edit User');

$sessions=[]; $versions=[]; $userIds=[3,(int)$peer['id']];
$_SERVER['REQUEST_URI']='/admin/reports';
foreach($userIds as $userId) {
    sessionFor($userId); $account=SessionSecurity::currentAccount();
    $sessions[$userId]=$_SESSION; $versions[$userId]=(int)$account['auth_version'];
    check($_SESSION['user_permissions']===['reports'],'Assigned user receives database permissions');
    check(UserAccess::allowsPath($account,'/admin/reports'),'Granted page allowed');
    foreach(['/admin/products','/admin/products/save','/admin/ingredients/restock','/admin/settings/users/save','/admin/settings/roles/delete','/cashier/payments'] as $path) {
        check(!UserAccess::allowsPath($account,$path),'Unpermitted page/API/scope denied: '.$path);
    }
    UserAccess::requirePermission($userId,'reports'); check(true,'Backend service permission allowed');
    rejects(fn()=>UserAccess::requirePermission($userId,'products'),'required permission');
    $sidebar=roleAccessSidebar('admin');
    check(str_contains($sidebar,'href="/admin/reports"'),'Granted sidebar link displayed');
    foreach(['/admin/products','/admin/inventory','/admin/settings/users','/admin/pos'] as $path) {
        check(!str_contains($sidebar,'href="'.$path.'"'),'Unpermitted sidebar link hidden: '.$path);
    }
    check(UserAccess::landing($account)==='/admin/reports','Login landing uses granted page');
}

$unassignedVersion=(int)UserAccess::account(2)['auth_version'];
AdminSettingsService::saveRole(1,$roleId,['name'=>'Page Reviewer','slug'=>'page-reviewer','permissions'=>['products']]);
foreach($userIds as $userId) {
    check((int)UserAccess::account($userId)['auth_version']===$versions[$userId]+1,'Permission update revokes every assigned user session');
    $_SESSION=$sessions[$userId];
    check(SessionSecurity::currentAccount()===null && $_SESSION===[],'Previously authenticated session is rejected on next request');
    sessionFor($userId); $account=SessionSecurity::currentAccount();
    check($_SESSION['user_permissions']===['products'],'Fresh session receives updated permissions');
    check(!UserAccess::allowsPath($account,'/admin/reports'),'Removed page permission denied');
    check(UserAccess::allowsPath($account,'/admin/products/save'),'New API permission allowed');
    check(UserAccess::landing($account)==='/admin/products','Login landing follows updated permissions');
    $sidebar=roleAccessSidebar('admin');
    check(str_contains($sidebar,'href="/admin/products"') && !str_contains($sidebar,'href="/admin/reports"'),'Sidebar follows updated permissions');
    $sessions[$userId]=$_SESSION; $versions[$userId]=(int)$account['auth_version'];
}
check((int)UserAccess::account(2)['auth_version']===$unassignedVersion,'Unassigned users are not logged out');

// Permission additions also invalidate previously authenticated sessions.
AdminSettingsService::saveRole(1,$roleId,['name'=>'Page Reviewer','slug'=>'page-reviewer','permissions'=>['products','reports']]);
foreach($userIds as $userId) {
    $_SESSION=$sessions[$userId]; check(SessionSecurity::currentAccount()===null,'Adding a permission revokes existing assigned sessions');
    sessionFor($userId); SessionSecurity::currentAccount(); $sessions[$userId]=$_SESSION;
}

// A DB permission change is read on every request, even without a version bump.
$pdo->prepare('UPDATE roles SET permissions=? WHERE id=?')->execute(['["reports"]',$roleId]);
foreach($userIds as $userId) {
    $_SESSION=$sessions[$userId]; $account=SessionSecurity::currentAccount();
    check($account!==null && $_SESSION['user_permissions']===['reports'],'Existing valid sessions refresh permissions from database');
    check(!UserAccess::allowsPath($account,'/admin/products/save'),'Refreshed session cannot use removed API permission');
}

$counter=AdminSettingsService::saveRole(1,0,['name'=>'Payment Desk','slug'=>'payment-desk','scope'=>'own','permissions'=>['payments']]);
AdminSettingsService::saveUser(1,3,profile('cashier.one','payment-desk'));
sessionFor(3); $account=SessionSecurity::currentAccount();
$sidebar=roleAccessSidebar('cashier');
check(str_contains($sidebar,'href="/cashier/payments"') && !str_contains($sidebar,'href="/cashier/pos"'),'Counter sidebar follows its assigned role');
check(UserAccess::landing($account)==='/cashier/payments','Counter login lands on permitted module');
check(!UserAccess::allowsPath($account,'/admin/payments'),'Direct URL cannot bypass own-record scope');
check(UserAccess::allowsPath($account,'/cashier/payments'),'Permitted own-record page remains available');
check((int)$pdo->query('SELECT amount FROM history WHERE id=1')->fetchColumn()===12345,'Verification preserves transaction history');
