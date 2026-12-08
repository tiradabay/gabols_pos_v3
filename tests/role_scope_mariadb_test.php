<?php
declare(strict_types=1);
// Real services and MariaDB, with every fixture write enclosed in an outer rollback.
if (PHP_SAPI !== 'cli' || ($argv[1] ?? '') !== '--rollback-only') { http_response_code(404); exit(2); }
ini_set('display_errors', '0'); ini_set('zend.exception_ignore_args', '1');
define('APP_ROOT', dirname(__DIR__)); date_default_timezone_set('Asia/Manila');
define('APP_BASE_URL', 'http://localhost'); define('APP_NAME', 'Role scope verification');

final class RoleScopeRollbackPDO extends PDO
{
    private int $depth = 0;
    public function beginTransaction(): bool
    {
        if ($this->depth === 0) { $ok = parent::beginTransaction(); }
        else { $ok = $this->exec('SAVEPOINT role_scope_'.$this->depth) !== false; }
        if ($ok) { $this->depth++; } return $ok;
    }
    public function commit(): bool
    {
        if ($this->depth <= 1) { throw new RuntimeException('The outer test transaction must never commit.'); }
        $this->depth--; return $this->exec('RELEASE SAVEPOINT role_scope_'.$this->depth) !== false;
    }
    public function rollBack(): bool
    {
        if ($this->depth <= 1) { $this->depth=0; return parent::rollBack(); }
        $this->depth--; $this->exec('ROLLBACK TO SAVEPOINT role_scope_'.$this->depth);
        return $this->exec('RELEASE SAVEPOINT role_scope_'.$this->depth) !== false;
    }
    public function discard(): void { if (parent::inTransaction()) { parent::rollBack(); } $this->depth=0; }
}
function get_db_connection(): PDO { return $GLOBALS['pdo']; }
function e(string $value): string { return htmlspecialchars($value,ENT_QUOTES,'UTF-8'); }
function app_url(string $path): string { return '/'.ltrim($path,'/'); }
function generate_csrf_token(): string { return 'rollback-render-check'; }
function verifyScope(bool $ok, string $message): void
{
    if (!$ok) { throw new RuntimeException($message); } $GLOBALS['checks']++;
}
function scopeSnapshot(PDO $pdo, string $table): string
{
    $rows = array_map('serialize', $pdo->query('SELECT * FROM `'.$table.'`')->fetchAll(PDO::FETCH_NUM));
    sort($rows, SORT_STRING); return hash('sha256', serialize($rows));
}
require APP_ROOT.'/app/Services/AdminSettingsService.php';
require APP_ROOT.'/app/Services/SalesReportService.php';
require APP_ROOT.'/app/Services/CashierOrderService.php';
require APP_ROOT.'/app/Services/PaymentHistoryService.php';
require APP_ROOT.'/app/Services/RestockHistoryVisibilityService.php';
require APP_ROOT.'/app/Models/Inventory.php';
require APP_ROOT.'/app/Models/Catalog.php';
require APP_ROOT.'/app/Controllers/AdminSettingsController.php';
function verifySavedRoleForm(int $actorId, int $roleId, array $permissions, string $scope): void
{
    $session=$_SESSION ?? []; $account=UserAccess::account($actorId);
    $_SESSION=['user_id'=>$actorId,'user_role'=>UserAccess::workspace($account),'user_permissions'=>UserAccess::permissions($account)];
    $controller=(new ReflectionClass(AdminSettingsController::class))->newInstanceWithoutConstructor();
    $view=new ReflectionMethod($controller,'rolesView');
    ob_start();
    try { $view->invoke($controller,$account,$roleId); }
    finally { $html=ob_get_clean(); $_SESSION=$session; }
    $document=new DOMDocument(); $prior=libxml_use_internal_errors(true);
    $document->loadHTML($html); libxml_clear_errors(); libxml_use_internal_errors($prior); $xpath=new DOMXPath($document);
    $checked=[];
    foreach ($xpath->query('//input[@name="permissions[]" and @checked]') as $input) { $checked[]=$input->getAttribute('value'); }
    sort($checked); sort($permissions);
    verifyScope($checked===$permissions,'Saved MariaDB role did not reopen with the full permission selection.');
    verifyScope($xpath->evaluate('string(//select[@name="scope"]/option[@selected]/@value)')===$scope,'Saved MariaDB role reopened with the wrong scope.');
}
$checks=0; $failure=null; $before=[];
$priorThrottle=getenv('APP_ADMIN_CONFIRM_THROTTLE_DIR');
$throttleDirectory=sys_get_temp_dir().'/gabols-delete-rollback-'.bin2hex(random_bytes(8));
putenv('APP_ADMIN_CONFIRM_THROTTLE_DIR='.$throttleDirectory);
try {
    $config = (static fn(): array => require APP_ROOT.'/config/database.php')();
    if ($config['host']!=='127.0.0.1' || (string)$config['port']!=='3306' || $config['database']!=='gabols_pos_v2') {
        throw new RuntimeException('Unexpected local database target.');
    }
    $pdo = new RoleScopeRollbackPDO('mysql:host=127.0.0.1;port=3306;dbname=gabols_pos_v2;charset=utf8mb4', $config['username'], $config['password'], [
        PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
        PDO::ATTR_STRINGIFY_FETCHES=>true, PDO::MYSQL_ATTR_MULTI_STATEMENTS=>false,
    ]);
    $pdo->exec("SET SESSION time_zone='+08:00'"); $pdo->exec('SET SESSION innodb_lock_wait_timeout=5');
    verifyScope(UserAccess::ready(), 'Role schema 017 is required.');
    $actor=null;
    foreach ($pdo->query(UserAccess::selectUsers())->fetchAll() as $account) {
        if (UserAccess::isManager($account) && password_get_info($account['password_hash'])['algoName']!=='unknown') { $actor=(int)$account['id']; break; }
    }
    verifyScope($actor!==null, 'A usable administrator is required.');
    $pdo->beginTransaction();
    // Lock before snapshotting: cleanup checks compare the same existing account/role records.
    $pdo->query(UserAccess::selectUsers().' ORDER BY u.id FOR UPDATE')->fetchAll();
    foreach (['roles','users','cashier_orders','cashier_payments','ingredient_movements'] as $table) { $before[$table]=scopeSnapshot($pdo,$table); }
    $tag='scope-'.bin2hex(random_bytes(6));
    $modules=['dashboard','pos','orders','payments','reports','products','inventory']; sort($modules);
    $role=AdminSettingsService::saveRole($actor,0,['name'=>$tag,'slug'=>$tag,'scope'=>'own','permissions'=>$modules]);
    verifyScope($role['scope']==='own' && $role['permissions']===$modules, 'Own Records role creation rejected a valid module combination.');
    verifySavedRoleForm($actor,(int)$role['id'],$modules,'own');
    $password=bin2hex(random_bytes(16));
    $user=AdminSettingsService::saveUser($actor,0,['full_name'=>'Rollback scope fixture','username'=>$tag,'role_id'=>(string)$role['id'],
        'is_active'=>'1','password'=>$password,'password_confirmation'=>$password]);
    $id=(int)$user['id']; $_SESSION=['user_id'=>$id];
    $account=UserAccess::account($id);
    verifyScope(UserAccess::permissions($account)===$modules && !UserAccess::hasAllRecords($account), 'Role assignment granted incorrect permissions or record scope.');
    foreach (['/cashier/dashboard','/cashier/pos','/cashier/orders','/cashier/payments','/admin/reports','/admin/products/save','/admin/ingredients/restock'] as $path) {
        verifyScope(UserAccess::allowsPath($account,$path), 'An explicitly granted own-scope module is inaccessible.');
    }
    foreach (['/admin/settings/users','/admin/settings/roles/save','/admin/settings/store','/admin/payments','/admin/dashboard'] as $path) {
        verifyScope(!UserAccess::allowsPath($account,$path), 'Own Records granted additional module access or an all-record route.');
    }
    foreach (['all','own'] as $scope) {
        AdminSettingsService::saveRole($actor,(int)$role['id'],['name'=>$tag,'slug'=>$tag,'scope'=>$scope,'permissions'=>$modules]);
        $q=$pdo->prepare('SELECT permissions,scope FROM roles WHERE id=?'); $q->execute([$role['id']]); $stored=$q->fetch();
        verifyScope($stored['scope']===$scope && json_decode($stored['permissions'],true)===$modules, 'Role edit did not persist the complete combination.');
        verifySavedRoleForm($actor,(int)$role['id'],$modules,$scope);
    }
    $now=new DateTimeImmutable('now',new DateTimeZone('Asia/Manila'));
    $report=SalesReportService::report($id,['period'=>'today','cashier_id'=>(string)$actor],$now);
    verifyScope($report['filters']['cashier_id']===(string)$id && $report['summary']['paid_transactions']===0 && $report['recent']===[], 'Forged cashier filter widened an Own Records report.');
    verifyScope($report['cashiers']===[], 'Own Records report exposed another account in its cashier selector.');
    $orderInsert=$pdo->prepare("INSERT INTO cashier_orders(order_reference,cashier_id,status,subtotal,tax_rate,tax_amount,total) VALUES(?,?,'Paid',?,0,0,?)");
    $paymentInsert=$pdo->prepare("INSERT INTO cashier_payments(order_id,cashier_id,method,amount,cash_received,change_due,status,successful_order_id,request_token) VALUES(?,?,'Cash',?,?,0,'Successful',?,?)");
    $fixtureOrders=[];
    foreach ([[$id,'11.00'],[$actor,'29.00']] as $index=>[$owner,$amount]) {
        $orderInsert->execute([$tag.'-'.$index,$owner,$amount,$amount]); $orderId=(int)$pdo->lastInsertId();
        $fixtureOrders[]=$orderId;
        $paymentInsert->execute([$orderId,$owner,$amount,$amount,$orderId,bin2hex(random_bytes(32))]);
    }
    $report=SalesReportService::report($id,['period'=>'today','cashier_id'=>(string)$actor],$now);
    verifyScope($report['summary']['paid_transactions']===1 && bccomp($report['summary']['gross_sales'],'11.00',2)===0, 'Own report did not isolate its paid transaction from another actor.');
    verifyScope(count($report['cashiers'])===1 && (int)$report['cashiers'][0]['id']===$id && count($report['recent'])===1 && (int)$report['recent'][0]['order_id']===$fixtureOrders[0], 'Report detail or cashier selector leaked a foreign transaction.');
    $dashboard=SalesReportService::dashboard($id,$now,[]);
    verifyScope($dashboard['today']['paid_transactions']===1 && bccomp($dashboard['today']['gross_sales'],'11.00',2)===0, 'Own dashboard aggregates widened to all records.');
    $orders=CashierOrderService::recentOrders($id);
    verifyScope(count($orders)===1 && (int)$orders[0]['id']===$fixtureOrders[0], 'Own order read includes another creator.');
    $payments=PaymentHistoryService::search($id,'cashier',['cashier_id'=>(string)$actor]);
    verifyScope($payments['total']===1 && (int)$payments['payments'][0]['order_id']===$fixtureOrders[0], 'Forged payment filter widened the Own Records read.');
    $allFilters=SalesReportService::scopedFilters($actor,['period'=>'today','cashier_id'=>(string)$actor],$now);
    verifyScope($allFilters['cashier_id']===(string)$actor, 'All Records report lost its authorized filter.');
    UserAccess::requirePermission($id,'products');
    verifyScope(count(Catalog::products())===(int)$pdo->query('SELECT COUNT(*) FROM products')->fetchColumn(), 'An authorized own-scope user cannot read the shared catalog.');
    $ingredient=(int)$pdo->query('SELECT id FROM ingredients ORDER BY id LIMIT 1')->fetchColumn();
    verifyScope($ingredient>0,'An existing shared ingredient is required for the history-scope fixture.');
    $insert=$pdo->prepare("INSERT INTO ingredient_movements(ingredient_id,movement_type,quantity,quantity_after,performed_by,notes,purchase_cost,unit_cost,total_cost) VALUES(?,'restock',1,1,?,'rollback scope fixture',1,1,1)");
    $insert->execute([$ingredient,$id]); $ownMovement=(int)$pdo->lastInsertId();
    $insert->execute([$ingredient,$actor]); $otherMovement=(int)$pdo->lastInsertId();
    verifyScope(Inventory::restockCount()===1, 'Own Records restock count includes another actor.');
    $history=Inventory::restockHistory();
    verifyScope(count($history)===1 && (int)$history[0]['id']===$ownMovement, 'Own Records restock history includes another actor.');
    $findMovements=new ReflectionMethod(RestockHistoryVisibilityService::class,'movements');
    $visible=$findMovements->invoke(null,[$ownMovement,$otherMovement],$id);
    verifyScope(array_keys($visible)===[$ownMovement], 'A forged restock-history selection reached another actor.');
    $_SESSION['user_id']=$actor;
    $allCount=(int)$pdo->query("SELECT COUNT(*) FROM ingredient_movements WHERE movement_type='restock'")->fetchColumn();
    verifyScope(Inventory::restockCount()===$allCount && $allCount>=2, 'All Records inventory history was incorrectly narrowed.');
    AdminSettingsService::saveRole($actor,(int)$role['id'],['name'=>$tag,'slug'=>$tag,'scope'=>'own','permissions'=>['reports']]);
    verifyScope(UserAccess::landing(UserAccess::account($id))==='/admin/reports', 'Report-only Own Records login has no valid destination.');
    try { UserAccess::requirePermission($id,'inventory'); throw new RuntimeException('Unchecked Inventory module was granted.'); }
    catch (InvalidArgumentException $e) { verifyScope(true,'Unchecked module denied.'); }
    $extra=AdminSettingsService::saveRole($actor,0,['name'=>$tag.' delete','slug'=>$tag.'-delete','scope'=>'own','permissions'=>['reports','products','inventory']]);
    AdminSettingsService::deleteRole($actor,(int)$extra['id']);
    $q=$pdo->prepare('SELECT COUNT(*) FROM roles WHERE id=?'); $q->execute([$extra['id']]);
    verifyScope((int)$q->fetchColumn()===0,'Unassigned own-scope role deletion failed.');
    try { AdminSettingsService::requireManager($id); throw new RuntimeException('Reports permission granted User Management.'); }
    catch (InvalidArgumentException $e) { verifyScope(true,'Unchecked User Management denied.'); }
    AdminSettingsService::saveRole($actor,(int)$role['id'],['name'=>$tag,'slug'=>$tag,'scope'=>'own','permissions'=>['user_management']]);
    verifyScope(UserAccess::isManager(UserAccess::account($id)) && UserAccess::permissions(UserAccess::account($id))===['user_management'], 'Explicit User Management depends on record scope or grants extra modules.');
    verifySavedRoleForm($id,(int)$role['id'],['user_management'],'own');
    $managed=AdminSettingsService::saveRole($id,0,['name'=>$tag.' delegated','slug'=>$tag.'-delegated','scope'=>'own','permissions'=>['reports','products','inventory']]);
    verifyScope(count($managed['permissions'])===3, 'Explicit Own Records manager cannot manage shared role definitions.');
    AdminSettingsService::deleteRole($id,(int)$managed['id']);
    // Delete only our fixture, including its real FK-linked transaction/audit history.
    $deleter=AdminSettingsService::saveUser($actor,0,['full_name'=>'Rollback deletion actor','username'=>$tag.'-actor',
        'role_id'=>(string)$role['id'],'is_active'=>'1','password'=>$password,'password_confirmation'=>$password]);
    $beforeDelete=UserAccess::account($id);
    try { AdminSettingsService::deleteUser($id,$id,$password); throw new RuntimeException('Self-deletion was allowed.'); }
    catch (InvalidArgumentException $e) { verifyScope(str_contains($e->getMessage(),'own account'),'Unexpected self-deletion rejection.'); }
    AdminSettingsService::deleteUser((int)$deleter['id'],$id,$password);
    $deleted=UserAccess::account($id);
    verifyScope(!empty($deleted['deleted_at']) && (int)$deleted['is_active']===0 && $deleted['role_id']===null,
        'MariaDB deletion must retain the user row, disable access and release assignment.');
    verifyScope((int)$deleted['auth_version']===(int)$beforeDelete['auth_version']+1,'Deletion did not revoke existing sessions.');
    foreach (['cashier_orders'=>'cashier_id','cashier_payments'=>'cashier_id','ingredient_movements'=>'performed_by'] as $table=>$column) {
        $q=$pdo->prepare('SELECT COUNT(*) FROM `'.$table.'` WHERE `'.$column.'`=?'); $q->execute([$id]);
        verifyScope((int)$q->fetchColumn()===1,'Deletion damaged historical '.$table.' references.');
    }
    verifyScope(UserAccess::isManager(UserAccess::account((int)$deleter['id'])),'Deletion removed the effective administrator.');
} catch (Throwable $e) {
    $failure=$e instanceof PDOException ? 'SQLSTATE '.$e->getCode().' driver '.(int)($e->errorInfo[1]??0)
        : $e->getMessage().' ('.basename($e->getFile()).':'.$e->getLine().')';
} finally {
    if (isset($pdo)) {
        try {
            $pdo->discard();
            foreach ($before as $table=>$hash) { verifyScope(scopeSnapshot($pdo,$table)===$hash,'Existing role/account data changed.'); }
        } catch (Throwable $e) { $failure='Rollback or original-data verification failed.'; }
    }
    putenv($priorThrottle===false ? 'APP_ADMIN_CONFIRM_THROTTLE_DIR' : 'APP_ADMIN_CONFIRM_THROTTLE_DIR='.$priorThrottle);
    foreach (glob($throttleDirectory.'/*') ?: [] as $file) { unlink($file); }
    if (is_dir($throttleDirectory)) { rmdir($throttleDirectory); }
}
if ($failure!==null) { fwrite(STDERR,'FAIL: '.$failure.PHP_EOL); exit(1); }
echo 'PASS: '.$checks.' actual MariaDB role/permission, record-scope and user soft-deletion checks. All fixtures rolled back; existing data unchanged.'.PHP_EOL;
