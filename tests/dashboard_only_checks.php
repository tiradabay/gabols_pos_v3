<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || ($probe ?? '') !== '--dashboard-only') { http_response_code(404); exit; }
require APP_ROOT.'/app/Services/SalesReportService.php';
if (!defined('APP_NAME')) { define('APP_NAME', 'User Management test'); }
if (!defined('APP_CURRENCY')) { define('APP_CURRENCY', 'PHP'); }

function dashboardOnlyView(int $id, bool $withOrders = true): DOMXPath
{
    sessionFor($id); SessionSecurity::currentAccount();
    $user = UserAccess::account($id); $cashierProfile = $user+['picture_token'=>null];
    $title = 'Cashier Dashboard'; $pendingOrderCount = 1;
    $analytics = ['today'=>['gross_sales'=>'0.00','paid_transactions'=>0,'items_sold'=>0]];
    $chartAnalytics = ['trend_period'=>'today','products_period'=>'today','trend_filters'=>['date_from'=>'2026-12-05','date_to'=>'2026-12-05'],'sales_trend'=>[],'top_products'=>[]];
    $recentOrders = $withOrders ? [['id'=>1,'order_reference'=>'fixture-order','status'=>'Pending','total'=>'0.00','created_at'=>'2026-12-05 08:00:00']] : [];
    $_SERVER['REQUEST_URI'] = '/cashier/dashboard';
    ob_start();
    try { include APP_ROOT.'/app/Views/cashier/dashboard.php'; }
    finally { $html = ob_get_clean(); }
    $document = new DOMDocument(); $prior = libxml_use_internal_errors(true);
    $document->loadHTML($html); libxml_clear_errors(); libxml_use_internal_errors($prior);
    return new DOMXPath($document);
}

$initial = $pdo->query('SELECT * FROM roles WHERE id IN (1,2) ORDER BY id')->fetchAll();
$role = AdminSettingsService::saveRole(1,0,['name'=>'Manager','slug'=>'manager','scope'=>'all','permissions'=>['dashboard','inventory','orders','payments','pos','products','reports']]);
$id = (int)$role['id'];
AdminSettingsService::saveUser(1,3,profile('cashier.one','manager'));
sessionFor(3); $oldSession = $_SESSION; $version = (int)UserAccess::account(3)['auth_version'];
AdminSettingsService::saveRole(1,$id,['name'=>'Manager','slug'=>'manager','scope'=>'own','permissions'=>['dashboard']]);
$row = $pdo->query('SELECT permissions,scope FROM roles WHERE id='.$id)->fetch();
check($row['scope']==='own' && json_decode($row['permissions'],true)===['dashboard'],'Dashboard alone persists with Own Records; no other module required');
check((int)UserAccess::account(3)['auth_version']===$version+1,'Scope/permission change revokes assigned sessions');
$_SESSION = $oldSession; check(SessionSecurity::currentAccount()===null,'Old All Records session cannot survive restriction');
sessionFor(3); $account = SessionSecurity::currentAccount();
check($account!==null && $_SESSION['user_permissions']===['dashboard'],'Fresh session contains only Dashboard');
check(UserAccess::landing($account)==='/cashier/dashboard','Own Records login redirects to Dashboard');
UserAccess::requirePermission(3,'dashboard'); check(true,'Dashboard backend does not require another module');
foreach (array_diff(array_keys(UserAccess::PERMISSIONS),['dashboard']) as $permission) {
    rejects(fn()=>UserAccess::requirePermission(3,$permission),'required permission');
}
foreach (array_keys(require APP_ROOT.'/routes/web.php') as $path) {
    if (!preg_match('~^/(admin|cashier)/~',$path)) { continue; }
    $permission = UserAccess::permissionForPath($path);
    if ($permission === null) { continue; } // Account profile/password remain self-service.
    check(UserAccess::allowsPath($account,$path) === ($path==='/cashier/dashboard'),'Dashboard-only direct page/API authorization: '.$path);
}
$view = view(['section'=>'roles','editingRole'=>['id'=>$id],'roleValues'=>['name'=>'Manager','slug'=>'manager','scope'=>'own','permissions'=>['dashboard']]]);
check($view->query('//input[@name="permissions[]" and @checked]')->length===1 && $view->query('//input[@name="permissions[]" and @value="dashboard" and @checked]')->length===1,'Edit Role retains Dashboard as the only checked module');
check($view->query('//select[@name="scope"]/option[@value="own" and @selected]')->length===1,'Edit Role retains Own Records scope');
foreach ([true,false] as $withOrders) {
    $view = dashboardOnlyView(3,$withOrders);
    check($view->query('//nav//a[@href="/cashier/dashboard"]')->length===1,'Dashboard navigation remains visible');
    foreach (['pos','orders','payments'] as $module) {
        check($view->query('//a[starts-with(@href,"/cashier/'.$module.'")]')->length===0,'Unchecked module hidden throughout Dashboard: '.$module);
    }
    check($view->query('//th[text()="Actions"]')->length===0,'Unavailable order actions are hidden');
    check(!str_contains($view->document->textContent,'Start a new sale from the POS.'),'Dashboard does not prompt an unauthorized sale');
}
AdminSettingsService::saveUser(1,3,profile('cashier.one','cashier'));
$view = dashboardOnlyView(3);
foreach (['pos','orders','payments'] as $module) {
    check($view->query('//a[starts-with(@href,"/cashier/'.$module.'")]')->length>0,'Existing Cashier module link preserved: '.$module);
}
check($view->query('//th[text()="Actions"]')->length===1,'Existing Cashier order actions preserved');
check($pdo->query('SELECT * FROM roles WHERE id IN (1,2) ORDER BY id')->fetchAll()===$initial,'Initial Admin/Cashier roles unchanged');
check((int)$pdo->query('SELECT amount FROM history WHERE id=1')->fetchColumn()===12345,'Transaction history unchanged');
