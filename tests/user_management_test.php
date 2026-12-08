<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
ini_set('zend.exception_ignore_args', '1');

// Synthetic, connection-local SQLite fixtures only. No business DB or SMTP access.
define('APP_ROOT', dirname(__DIR__));
define('APP_BASE_URL', 'http://localhost');
date_default_timezone_set('UTC');
$legacy = in_array('--legacy', $argv, true);
final class FixtureStatement extends PDOStatement
{
    public function execute(?array $params = null): bool
    {
        try { return parent::execute($params); }
        catch (PDOException $e) {
            if (str_contains($e->getMessage(), 'UNIQUE constraint')) { $e->errorInfo[1] = 1062; }
            throw $e;
        }
    }
    public function rowCount(): int
    {
        // Exercise the MySQL unchanged-update case even though SQLite reports matched rows.
        return str_starts_with($this->queryString, 'UPDATE roles SET') ? 0 : parent::rowCount();
    }
}
final class FixturePDO extends PDO
{
    public function __construct(private bool $legacy)
    {
        parent::__construct('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
        $this->setAttribute(PDO::ATTR_STATEMENT_CLASS, [FixtureStatement::class]);
        $this->sqliteCreateFunction('NOW', static fn(...$unused) => gmdate('Y-m-d H:i:s'));
        $this->sqliteCreateFunction('UNIX_TIMESTAMP', static fn($value) => $value === null ? null : strtotime($value));
        $this->exec('PRAGMA foreign_keys=ON');
    }
    private function sql(string $sql): string
    {
        $sql = str_replace([' FOR UPDATE', 'INSERT IGNORE'], ['', 'INSERT OR IGNORE'], $sql);
        if (str_starts_with($sql, 'DELETE FROM password_reset_rate_limits')) { $sql = str_replace(' ORDER BY updated_at LIMIT 500', '', $sql); }
        return preg_replace_callback('/DATE_(ADD|SUB)\(NOW\(\), INTERVAL (\d+) MINUTE\)/', static fn($m) => "datetime('now','".($m[1] === 'ADD' ? '+' : '-').$m[2]." minutes')", $sql);
    }
    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        if (str_contains($query, 'information_schema.COLUMNS')) { $query = 'SELECT '.($this->legacy ? '0' : '8'); }
        if (str_starts_with($query, 'SHOW COLUMNS FROM users')) { $query = $this->legacy ? 'SELECT NULL WHERE 0' : "SELECT 'role_id' AS Field"; }
        return $fetchMode === null ? parent::query($this->sql($query)) : parent::query($this->sql($query), $fetchMode, ...$fetchModeArgs);
    }
    public function prepare(string $query, array $options = []): PDOStatement|false { return parent::prepare($this->sql($query), $options); }
}
$pdo = new FixturePDO($legacy);
function get_db_connection(): PDO { return $GLOBALS['pdo']; }
function e(string $value): string { return htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); }
function app_url(string $path): string { return '/'.$path; }
function generate_csrf_token(): string { return 'synthetic-csrf'; }
function redirect(string $path): never {
    if (array_intersect(['--login-redirect','--login-redirect-dashboard'], $GLOBALS['argv'])) { echo 'Redirect '.$path.'. '; exit; }
    throw new RuntimeException('Unexpected redirect');
}
class PasswordRecoveryQueue
{
    public function lockAccount(string $username) { return null; }
    public function unlockAccount($lock): void {}
    public function activeMarkersForUsername(string $username): array { return []; }
    public function invalidateActiveForUsername(string $username): void {}
}
class StoreInformationService { public function recoveryEmail(): string { return 'fixture@example.invalid'; } }
class AdminProfileService {}
class SmtpEmailService { public function sendText(...$args): void { throw new RuntimeException('Unexpected SMTP call'); } }
require APP_ROOT.'/app/Services/AdminSettingsService.php';
require APP_ROOT.'/app/Services/SessionSecurity.php';
require APP_ROOT.'/app/Services/PasswordRecoveryService.php';
define('GABOLS_ADMIN_SEED_LIBRARY_ONLY', true);
require APP_ROOT.'/database/seeds/seed_admin_user.php';
$extras = $legacy ? '' : ', role_id INTEGER REFERENCES roles(id), deleted_at TEXT, recovery_invalidated_at TEXT';
$pdo->exec('CREATE TABLE roles(id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT UNIQUE COLLATE NOCASE, slug TEXT UNIQUE, permissions TEXT, scope TEXT DEFAULT "all", is_system INTEGER DEFAULT 0)');
$pdo->exec('CREATE TABLE users(id INTEGER PRIMARY KEY AUTOINCREMENT, full_name TEXT, username TEXT UNIQUE COLLATE NOCASE, password_hash TEXT, role TEXT, is_active INTEGER DEFAULT 1, auth_version INTEGER DEFAULT 1, last_login_at TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT DEFAULT CURRENT_TIMESTAMP'.$extras.')');
$pdo->exec('CREATE TABLE password_reset_otps(id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER REFERENCES users(id), purpose TEXT DEFAULT "password_reset", otp_hmac TEXT, incorrect_attempts INTEGER DEFAULT 0, is_consumed INTEGER DEFAULT 0, expires_at TEXT)');
$pdo->exec('CREATE TABLE password_reset_rate_limits(operation TEXT, scope TEXT, key_hmac TEXT, window_started_at TEXT, attempt_count INTEGER, blocked_until TEXT, updated_at TEXT DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY(operation,scope,key_hmac))');
$pdo->exec('CREATE TABLE history(id INTEGER PRIMARY KEY, user_id INTEGER REFERENCES users(id), amount INTEGER)');
$q=$pdo->prepare('INSERT INTO roles(name,slug,permissions,is_system) VALUES(?,?,?,1)');
$q->execute(['Admin','admin',json_encode(array_keys(UserAccess::PERMISSIONS))]);
$q->execute(['Cashier','cashier','["dashboard","pos","orders","payments"]']);
$pdo->exec("UPDATE roles SET scope='own' WHERE id=2");
$password = bin2hex(random_bytes(14));
$hash = password_hash($password, PASSWORD_DEFAULT);
$q=$pdo->prepare('INSERT INTO users(full_name,username,password_hash,role) VALUES(?,?,?,?)');
foreach ([['Admin One','admin.one','admin'], ['Admin Two','admin.two','admin'], ['Cashier','cashier.one','cashier']] as $u) { $q->execute([$u[0],$u[1],$hash,$u[2]]); }
if (!$legacy) { $pdo->exec('UPDATE users SET role_id=CASE WHEN id=3 THEN 2 ELSE 1 END'); }
$pdo->exec('INSERT INTO history VALUES(1,3,12345)');
$directory = sys_get_temp_dir().'/gabols-user-test-'.bin2hex(random_bytes(8));
putenv('APP_ADMIN_CONFIRM_THROTTLE_DIR='.$directory);
putenv('PASSWORD_RESET_HMAC_KEY='.bin2hex(random_bytes(32)));
$_SERVER['REMOTE_ADDR']='127.0.0.1';
$checks=0;
function check(bool $value, string $label): void { if (!$value) { throw new RuntimeException('FAIL: '.$label); } $GLOBALS['checks']++; }
function rejects(callable $action, string $contains): void {
    try { $action(); } catch (InvalidArgumentException $e) { check(str_contains($e->getMessage(), $contains), $contains); return; }
    throw new RuntimeException('FAIL: expected rejection: '.$contains);
}
function profile(string $username, string $role='cashier', string $active='1'): array {
    $q=get_db_connection()->prepare('SELECT id FROM roles WHERE slug=?'); $q->execute([$role]);
    return ['full_name'=>'Fixture User','username'=>$username,'role_id'=>(string)($q->fetchColumn() ?: 999999),'is_active'=>$active];
}
function sessionFor(int $id): void {
    $u=UserAccess::account($id); $_SESSION=['user_id'=>$id,'auth_version'=>(string)$u['auth_version'],'authenticated_at'=>time(),'last_authenticated_activity'=>time()];
}
// Execute real HTTP guards in a separate CLI process; no HTTP server or live login.
$probe = $argv[1] ?? '';
if (preg_match('/^--(?:middleware(?:-json|-products-json|-dashboard-json|-multiple-json|-multiple-all-json|-extended-json|-extended-all-json)?|stale-session-json)=/', $probe) || str_starts_with($probe, '--delete-') || str_starts_with($probe, '--security-') || in_array($probe, ['--login-redirect','--login-redirect-dashboard'], true)) {
    require APP_ROOT.'/app/Middleware/AuthMiddleware.php';
    require APP_ROOT.'/app/Middleware/RoleMiddleware.php';
    http_response_code(200);
    register_shutdown_function(static function () use ($directory): void {
        echo 'HTTP ',http_response_code(),'; history=',get_db_connection()->query('SELECT amount FROM history WHERE id=1')->fetchColumn(),PHP_EOL;
        foreach(glob($directory.'/*') ?: [] as $file) { unlink($file); }
        if(is_dir($directory)) { rmdir($directory); }
    });
    if (preg_match('/^--(?:middleware(?:-json|-products-json|-dashboard-json|-multiple-json|-multiple-all-json|-extended-json|-extended-all-json)?|stale-session-json)=/', $probe)) {
        $json=str_contains($probe,'json=');
        $dashboardOnly=str_starts_with($probe,'--middleware-dashboard-json=');
        $multiple=str_starts_with($probe,'--middleware-multiple-');
        $extended=str_starts_with($probe,'--middleware-extended-');
        $permissions=$extended ? ['dashboard','pos','orders','payments','reports','products','inventory'] : ($multiple ? ['dashboard','orders'] : ($dashboardOnly ? ['dashboard'] : (str_starts_with($probe,'--middleware-products-json=') ? ['products'] : ['reports'])));
        $own=$dashboardOnly || str_starts_with($probe,'--middleware-multiple-json=') || str_starts_with($probe,'--middleware-extended-json=');
        $role=AdminSettingsService::saveRole(1,0,['name'=>'Report Clerk','slug'=>'report-clerk','permissions'=>$permissions,'scope'=>$own?'own':'all']);
        AdminSettingsService::saveUser(1,3,profile('cashier.one','report-clerk'));
        sessionFor(3); $_SERVER['REQUEST_URI']=substr($probe,strpos($probe,'=')+1);
        if ($json) { $_SERVER['HTTP_ACCEPT']='application/json'; $_SERVER['REQUEST_METHOD']='POST'; }
        if (str_starts_with($probe,'--stale-session-json=')) {
            AdminSettingsService::saveRole(1,$role['id'],['name'=>'Report Clerk','slug'=>'report-clerk','permissions'=>['products']]);
        }
        RoleMiddleware::requireAccess();
        echo 'Allowed. ';
    } elseif (str_starts_with($probe, '--security-')) {
        require __DIR__.'/account_security_probe.php';
    } elseif (in_array($probe, ['--login-redirect','--login-redirect-dashboard'], true)) {
        function validate_csrf_token(string $token): void { if($token!=='synthetic-csrf')throw new InvalidArgumentException('Invalid token'); }
        class AuthenticationService {
            public function login(string $username,string $password): array { sessionFor(3); return ['success'=>true,'user'=>UserAccess::account(3)]; }
        }
        $dashboardOnly=$probe==='--login-redirect-dashboard';
        $role=AdminSettingsService::saveRole(1,0,['name'=>'Report Clerk','slug'=>'report-clerk','permissions'=>$dashboardOnly?['dashboard']:['reports'],'scope'=>$dashboardOnly?'own':'all']);
        AdminSettingsService::saveUser(1,3,profile('cashier.one','report-clerk'));
        require APP_ROOT.'/app/Controllers/AuthController.php';
        $_SERVER['REQUEST_METHOD']='POST'; $_POST=['csrf_token'=>'synthetic-csrf','username'=>'cashier.one','password'=>'synthetic'];
        (new AuthController())->handleLogin();
    } else {
        function validate_csrf_token(string $token): void { if ($token !== 'synthetic-csrf') { throw new InvalidArgumentException('Invalid token'); } }
        function flash_message(string $type,string $message): void {}
        require APP_ROOT.'/app/Controllers/AdminSettingsController.php';
        if (!defined('APP_NAME')) { define('APP_NAME', 'User Management test'); }
        sessionFor($probe==='--delete-denied' ? 3 : 1); $_SERVER['REQUEST_URI']='/admin/settings/users/delete'; $_SERVER['REQUEST_METHOD']=$probe==='--delete-get' ? 'GET' : 'POST';
        $_POST=['user_id'=>$probe==='--delete-self' ? '1' : ($probe==='--delete-protected' ? '2' : '3'),'current_password'=>$probe==='--delete-bad-password' ? 'incorrect' : $password,
            'csrf_token'=>$probe==='--delete-csrf' ? 'invalid' : 'synthetic-csrf'];
        (new AdminSettingsController())->deleteUser();
    }
    exit;
}
function view(array $override=[]): DOMXPath {
    $actor=['id'=>1]; $editingUser=null; $editingRole=null; $error=''; $errorForm=''; $values=[]; $createValues=[];
    $section='users'; $roleValues=['name'=>'','slug'=>'','permissions'=>[]]; $rolesAvailable=UserAccess::ready(); $roles=$rolesAvailable ? AdminSettingsService::roles(1) : []; $users=AdminSettingsService::users(1); $csrfToken='synthetic'; extract($override);
    ob_start(); include APP_ROOT.'/app/Views/admin/settings/'.$section.'.php'; $html=ob_get_clean();
    $doc=new DOMDocument(); libxml_use_internal_errors(true); $doc->loadHTML($html); libxml_clear_errors(); return new DOMXPath($doc);
}
try {
    if ($probe === '--role-labels') {
        require __DIR__.'/role_label_checks.php';
        echo 'PASS: '.$checks.' database role-label checks (isolated fixtures; no live writes).'.PHP_EOL;
        return;
    }
    if ($probe === '--account-security') {
        require __DIR__.'/account_security_checks.php';
        echo 'PASS: '.$checks.' shared Account Security/ownership checks (isolated fixtures; no live writes).'.PHP_EOL;
        return;
    }
    if ($probe === '--sidebar') {
        require __DIR__.'/sidebar_checks.php';
        echo 'PASS: '.$checks.' shared sidebar checks across 1,024 permission/scope combinations (isolated fixtures; no live writes).'.PHP_EOL;
        return;
    }
    if ($probe === '--user-modals') {
        require __DIR__.'/user_modal_checks.php';
        echo 'PASS: '.$checks.' Users modal/security checks (isolated fixtures; no live writes).'.PHP_EOL;
        return;
    }
    if ($probe === '--permission-combinations') {
        require __DIR__.'/role_form_checks.php';
        require __DIR__.'/permission_combination_checks.php';
        echo 'PASS: '.$combinationCount.' permission/scope combinations; '.$checks.' checks (isolated SQLite; no live writes).'.PHP_EOL;
        return;
    }
    if ($probe === '--dashboard-only') {
        require __DIR__.'/dashboard_only_checks.php';
        echo 'PASS: '.$checks.' Dashboard-only checks (isolated SQLite; no live writes).'.PHP_EOL;
        return;
    }
    if ($probe === '--role-form') {
        require __DIR__.'/role_form_checks.php';
        echo 'PASS: '.$checks.' role form/persistence checks (isolated SQLite; no live writes).'.PHP_EOL;
        return;
    }
    if ($probe === '--role-access') {
        require __DIR__.'/role_access_checks.php';
        echo 'PASS: '.$checks.' focused role-access checks (isolated SQLite; no live writes).'.PHP_EOL;
        return;
    }
    if ($legacy) {
        check(UserAccess::isManager(UserAccess::account(1)), 'Unmigrated Admin compatibility');
        check(UserAccess::allowsPath(UserAccess::account(3), '/cashier/pos'), 'Unmigrated Cashier compatibility');
        check(!provisionInitialAdmin($pdo,[]),'Legacy initial provisioning remains non-destructive');
        rejects(fn()=>AdminSettingsService::saveUser(1,3,profile('cashier.one')), 'migrations');
        $xp=view(['section'=>'roles']);
        check($xp->query('//form[contains(@action,"roles/save")]//button[@disabled]')->length===1,'Roles disabled before migration');
        $xp=view(); check($xp->query('//select[@name="role_id"]/option[@value!=""]')->length===0,'No hardcoded role options');
        echo 'PASS: '.$checks.' pre-migration compatibility checks (no live writes).'.PHP_EOL;
        exit;
    }
    check(UserAccess::isManager(UserAccess::account(1)), 'Existing Admin retained');
    check(!UserAccess::isManager(UserAccess::account(3)), 'Cashier cannot manage users');
    check(!array_key_exists('password_hash',AdminSettingsService::users(1)[0]),'User listing excludes password hashes');
    foreach (array_keys(require APP_ROOT.'/routes/web.php') as $path) {
        if (str_starts_with($path,'/admin/') || str_starts_with($path,'/cashier/')) { check(UserAccess::permissionForPath($path)!=='__denied','Protected route mapped: '.$path); }
    }
    rejects(fn()=>AdminSettingsService::users(3), 'permission');
    check(UserAccess::allowsPath(UserAccess::account(3), '/cashier/pos'), 'Cashier POS retained');
    check(!UserAccess::allowsPath(UserAccess::account(3), '/admin/settings/users'), 'Cashier user management denied');
    $pdo->exec('UPDATE users SET is_active=0 WHERE id=2');
    rejects(fn()=>AdminSettingsService::saveUser(1,1,profile('admin.one','cashier')), 'administrator must');
    $pdo->exec('UPDATE users SET is_active=1 WHERE id=2');
    $created=AdminSettingsService::saveUser(1,0,profile('new.cashier')+['password'=>$password,'password_confirmation'=>$password]);
    check(password_verify($password,UserAccess::account($created['id'])['password_hash']), 'Created password hashed');
    rejects(fn()=>AdminSettingsService::saveUser(1,0,profile('NEW.CASHIER')+['password'=>$password,'password_confirmation'=>$password]), 'already in use');
    rejects(fn()=>AdminSettingsService::saveUser(1,3,profile('bad username')), 'Username');
    rejects(fn()=>AdminSettingsService::saveUser(1,3,profile('cashier.one','missing')), 'valid role');
    sessionFor(3); $old=$_SESSION;
    AdminSettingsService::saveUser(1,3,profile('cashier.one','cashier','0'));
    check(SessionSecurity::currentAccount()===null,'Deactivation revokes session');
    AdminSettingsService::saveUser(1,3,profile('cashier.one'));
    $_SESSION=$old; check(SessionSecurity::currentAccount()===null,'Reactivation does not revive session');
    $pdo->exec("INSERT INTO password_reset_otps(user_id,otp_hmac,expires_at) VALUES(3,'fixture',datetime('now','+5 minutes'))");
    $version=UserAccess::account(3)['auth_version']; $new=bin2hex(random_bytes(14));
    AdminSettingsService::resetPassword(1,3,$password,$new,$new);
    check((int)$pdo->query('SELECT is_consumed FROM password_reset_otps WHERE user_id=3')->fetchColumn()===1,'Reset consumes outstanding OTPs');
    check(UserAccess::account(3)['auth_version']>$version,'Reset revokes sessions/grants');
    $service=new PasswordRecoveryService();
    $method=new ReflectionMethod($service,'accountHmac');
    $pdo->exec("INSERT INTO password_reset_otps(user_id,otp_hmac,expires_at) VALUES(3,'fixture2',datetime('now','+5 minutes'))");
    $grant=['user_id'=>3,'auth_version'=>(string)$version,'otp_id'=>(int)$pdo->lastInsertId(),'expires_at'=>time()+300,'account_hmac'=>$method->invoke($service,'cashier.one'),'username'=>'cashier.one'];
    rejects(fn()=>$service->resetPassword($grant,$password,$password,'127.0.0.1'),'expired');
    $grant['auth_version']=(string)UserAccess::account(3)['auth_version'];
    $recovered=bin2hex(random_bytes(14));
    $service->resetPassword($grant,$recovered,$recovered,'127.0.0.1');
    check(password_verify($recovered,UserAccess::account(3)['password_hash']),'Current recovery grant resets password');
    rejects(fn()=>$service->resetPassword($grant,$password,$password,'127.0.0.1'),'expired');
    if (!$legacy) {
        check($service->deliverQueuedRequest(['username'=>'cashier.one','otp'=>'123456','queued_order'=>(time()-10)*1000000])===null,'Pre-reset queued job invalidated');
        $role=AdminSettingsService::saveRole(1,0,['name'=>'Report Clerk','slug'=>'','permissions'=>['reports']]);
        check($role['slug']==='report-clerk','Role key generated');
        AdminSettingsService::saveRole(1,$role['id'],['name'=>'Report Clerk','slug'=>'report-clerk','permissions'=>['reports']]);
        check(true,'Unchanged role save accepts zero affected rows');
        $ownManager=AdminSettingsService::saveRole(1,0,['name'=>'Own Manager','slug'=>'own-manager','scope'=>'own','permissions'=>['user_management']]);
        check($ownManager['permissions']===['user_management'],'Explicit management permission is independent of record scope');
        AdminSettingsService::deleteRole(1,(int)$ownManager['id']);
        rejects(fn()=>AdminSettingsService::saveRole(1,0,['name'=>'Unknown','slug'=>'unknown','permissions'=>['root']]),'valid role permissions');
        rejects(fn()=>AdminSettingsService::saveRole(1,1,['name'=>'Admin','slug'=>'other-admin','permissions'=>[]]),'At least one');
        check(in_array('user_management', UserAccess::permissions(UserAccess::account(1)),true),'Rejected edit rolls back role permissions');
        AdminSettingsService::saveUser(1,3,profile('cashier.one','report-clerk'));
        $custom=UserAccess::account(3);
        check($custom['role']==='admin' && (int)$custom['role_id']===$role['id'],'Custom role assigned with existing Admin namespace');
        check(UserAccess::allowsPath($custom,'/admin/reports'),'Granted permission allowed');
        foreach(['/admin/products','/admin/ingredients/restock','/admin/settings/users/save','/admin/settings/roles/delete','/admin/checkout/cash','/admin/notifications'] as $path) { check(!UserAccess::allowsPath($custom,$path),'Ungrant denied: '.$path); }
        check(UserAccess::allowsPath($custom,'/admin/settings/security'),'Own password page available');
        $ownNew=bin2hex(random_bytes(14));
        AdminSettingsService::changePassword(3,$recovered,$ownNew,$ownNew);
        check(password_verify($ownNew,UserAccess::account(3)['password_hash']),'Custom role can change own password');
        $custom=UserAccess::account(3);
        check(UserAccess::landing($custom)==='/admin/reports','Permitted login landing');
        rejects(fn()=>AdminSettingsService::saveUser(3,1,profile('admin.one')), 'User Management');
        rejects(fn()=>AdminSettingsService::deleteRole(1,$role['id']), 'Reassign');
        sessionFor(3); $version=$custom['auth_version'];
        AdminSettingsService::saveRole(1,$role['id'],['name'=>'Report Clerk','slug'=>'report-clerk','permissions'=>['products']]);
        check(SessionSecurity::currentAccount()===null,'Permission change revokes sessions');
        check(!UserAccess::allowsPath(UserAccess::account(3),'/admin/reports'),'Removed permission denied immediately');
        $pdo->exec("UPDATE users SET is_active=0 WHERE id=2");
        rejects(fn()=>AdminSettingsService::saveUser(1,1,profile('admin.one','cashier')), 'administrator must');
        rejects(fn()=>AdminSettingsService::deleteUser(1,1,$password), 'own account');
        $pdo->exec('UPDATE users SET is_active=1 WHERE id=2');
        AdminSettingsService::deleteUser(1,3,$password);
        check(!empty(UserAccess::account(3)['deleted_at']), 'User soft deleted');
        check((int)$pdo->query('SELECT amount FROM history WHERE user_id=3')->fetchColumn()===12345,'Transaction history retained');
        rejects(fn()=>AdminSettingsService::user(1,3),'not found');
        rejects(fn()=>AdminSettingsService::saveUser(1,3,profile('cashier.one')),'not found');
        $recoverable=new ReflectionMethod($service,'recoverable');
        check(!$recoverable->invoke($service,UserAccess::account(3)),'Deleted user cannot recover');
        sessionFor(3); check(SessionSecurity::currentAccount()===null,'Deleted user cannot use session');
        AdminSettingsService::deleteRole(1,$role['id']);
        check(!$pdo->query('SELECT id FROM roles WHERE id='.(int)$role['id'])->fetchColumn(),'Unassigned role deleted after soft deletion releases assignment');
    } else {
        rejects(fn()=>AdminSettingsService::saveRole(1,0,['name'=>'Manager']), 'migrations');
        rejects(fn()=>AdminSettingsService::deleteUser(1,3,$password), 'migrations');
        $xp=view(); check($xp->query('//form[contains(@action,"roles/save")]//button[@disabled]')->length===1,'Unavailable role button disabled');
    }
    $xp=view(['section'=>'roles','error'=>'Role error','errorForm'=>'role']);
    check($xp->query('//dialog[@data-open-on-load]')->length===0,'Role error does not open Add User');
    $xp=view(['error'=>'Duplicate username','errorForm'=>'create_user','createValues'=>profile('duplicate')]);
    check($xp->query('//dialog[@data-open-on-load="true"]//*[@role="alert"]')->length===1,'Creation error shown inside modal');
    $editing=AdminSettingsService::user(1,2);
    $xp=view(['editingUser'=>$editing,'values'=>profile('admin.two','admin')]);
    check($xp->evaluate('string(//dialog[@id="add-user-dialog"]//input[@name="username"]/@value)')==='','Create form isolated from editing');
    check($xp->evaluate('string(//dialog[@id="add-user-dialog"]//select[@name="role_id"]/option[@selected]/@value)')==='','New user requires explicit database role');
    if (!$legacy) {
        $xp=view(['section'=>'roles','editingRole'=>['id'=>3],'roleValues'=>['name'=>'Clerk','slug'=>'clerk','permissions'=>['reports']]]);
        check($xp->query('//input[@name="permissions[]" and @type="checkbox"]')->length===9,'Visible permission controls');
        check(str_contains($xp->evaluate('string(//section[@id="roles"]//h2)'), 'Edit Role'),'Role edit heading');
        check(str_contains($xp->evaluate('string(//form[contains(@action,"roles/save")]//button)'), 'Save role changes'),'Role edit button');
    }
    $xp=view(); check($xp->query('//section[@id="roles"]')->length===0,'Users section contains no role CRUD');
    $xp=view(['section'=>'roles']); check($xp->query('//dialog')->length===0,'Roles section contains no user form');
    $all=array_keys(UserAccess::PERMISSIONS);
    AdminSettingsService::saveRole(1,1,['name'=>'Leadership','slug'=>'lead-team','scope'=>'all','permissions'=>$all]);
    check(UserAccess::isManager(UserAccess::account(1)),'Renamed initial role retains management access');
    check(UserAccess::allowsPath(UserAccess::account(1),'/admin/products'),'Role key does not authorize access');
    AdminSettingsService::saveRole(1,2,['name'=>'Counter Team','slug'=>'counter-team','scope'=>'own','permissions'=>['dashboard','pos','orders','payments']]);
    check(UserAccess::workspace(UserAccess::account($created['id']))==='cashier','Renamed Cashier retains own-record workspace');
    check(UserAccess::allowsPath(UserAccess::account($created['id']),'/cashier/pos'),'Renamed Cashier retains POS access');
    check(!UserAccess::allowsPath(UserAccess::account($created['id']),'/admin/payments'),'Own-record role cannot switch to all-record scope');
    rejects(fn()=>AdminSettingsService::deleteRole(1,1),'Reassign');
    $delegated=AdminSettingsService::saveRole(1,0,['name'=>'Access Team','slug'=>'access-team','scope'=>'all','permissions'=>$all]);
    AdminSettingsService::saveUser(1,2,profile('admin.two','access-team'));
    check(UserAccess::isManager(UserAccess::account(2)),'New database role can manage users');
    AdminSettingsService::saveUser(1,1,profile('admin.one','access-team'));
    AdminSettingsService::deleteRole(2,1);
    check(UserAccess::isManager(UserAccess::account(1)),'Unassigned initial Admin role can be deleted without removing effective administrators');
    check(!provisionInitialAdmin($pdo,[]),'Provisioning recognizes renamed/delegated administrator roles');
    $xp=view();
    check($xp->query('//dialog[@id="add-user-dialog"]//select[@name="role_id"]/option[@value="1"]')->length===0,'Removed role disappears from user options');
    check($xp->query('//dialog[@id="add-user-dialog"]//select[@name="role_id"]/option[@value="'.(int)$delegated['id'].'"]')->length===1,'New role appears in user options');
    rejects(fn()=>AdminSettingsService::saveRole(2,$delegated['id'],['name'=>'Access Team','slug'=>'access-team','scope'=>'all','permissions'=>['reports']]),'At least one');
    check(UserAccess::isManager(UserAccess::account(2)),'Last administrator role edit rolled back');
    AdminSettingsService::saveUser(1,2,profile('admin.two','access-team','0'));
    rejects(fn()=>AdminSettingsService::saveUser(1,1,profile('admin.one','counter-team')),'At least one');
    AdminSettingsService::saveUser(1,2,profile('admin.two','access-team'));
    rejects(fn()=>AdminSettingsService::saveRole(1,0,['name'=>'Access Team','slug'=>'another-team','permissions'=>[]]),'already in use');
    $seedPDO=new FixturePDO(false);
    foreach(['roles','users'] as $table) { $seedPDO->exec($pdo->query("SELECT sql FROM sqlite_master WHERE type='table' AND name='$table'")->fetchColumn()); }
    $seedPDO->prepare('INSERT INTO roles(id,name,slug,permissions,scope) VALUES(42,?,?,?,?)')->execute(['Recovery Owners','recovery-owners','["user_management"]','all']);
    check(provisionInitialAdmin($seedPDO,['INITIAL_ADMIN_USERNAME'=>'new.owner','INITIAL_ADMIN_PASSWORD'=>$password]),'Initial provisioning uses database permission role');
    check((int)$seedPDO->query('SELECT role_id FROM users')->fetchColumn()===42,'Initial assignment uses role relationship, not name');
    $seedPDO->exec("UPDATE roles SET scope='own' WHERE id=42");
    $seedPDO->exec("UPDATE users SET role='cashier'");
    check(!provisionInitialAdmin($seedPDO,[]),'An explicit Own Records administrator prevents duplicate initial provisioning');
    check((int)$seedPDO->query('SELECT COUNT(*) FROM users')->fetchColumn()===1,'Scope-independent provisioning leaves the existing administrator unchanged');
    require APP_ROOT.'/app/Services/CashierOrderService.php';
    require APP_ROOT.'/app/Services/CashierPaymentService.php';
    check(CashierOrderService::operatorRole($pdo,$created['id'])==='cashier','POS service preserves own-record scope after role rename');
    $assertScope=new ReflectionMethod(CashierPaymentService::class,'assertActiveUser');
    rejects(fn()=>$assertScope->invoke(null,$pdo,$created['id'],'admin','payments'),'record scope');
    $counter=AdminSettingsService::saveRole(1,0,['name'=>'Payment Desk','slug'=>'payment-desk','scope'=>'own','permissions'=>['payments']]);
    AdminSettingsService::saveUser(1,$created['id'],profile('new.cashier','payment-desk'));
    sessionFor($created['id']); $limited=SessionSecurity::currentAccount();
    check(UserAccess::landing($limited)==='/cashier/payments','Own-record role lands on permitted module');
    ob_start(); include APP_ROOT.'/app/Views/components/cashier_sidebar.php'; $sidebar=ob_get_clean();
    check(str_contains($sidebar,'href="/cashier/payments"') && !str_contains($sidebar,'href="/cashier/pos"'),'Counter navigation follows database permissions');
    AdminSettingsService::saveUser(1,$created['id'],profile('new.cashier','counter-team'));
    // Independent sessions and changing target IDs share the actor's confirmation limit.
    for($i=0;$i<LoginThrottle::LIMIT;$i++) { rejects(fn()=>AdminSettingsService::resetPassword(1,1+$i%2,'incorrect',$new,$new),'incorrect'); }
    rejects(fn()=>AdminSettingsService::resetPassword(1,2,$password,$new,$new),'Too many');
    $throttle=new LoginThrottle($directory,static fn()=>time()+LoginThrottle::BLOCK+1);
    check($throttle->attempt('admin-confirm:1','127.0.0.1',static fn()=>['success'=>true])['success'],'Confirmation throttle expires');
    echo 'PASS: '.$checks.' '.($legacy ? 'legacy compatibility' : 'User Management').' checks (isolated SQLite; no live writes).'.PHP_EOL;
} finally {
    foreach(glob($directory.'/*') ?: [] as $file) { unlink($file); }
    if(is_dir($directory)) { rmdir($directory); }
}
