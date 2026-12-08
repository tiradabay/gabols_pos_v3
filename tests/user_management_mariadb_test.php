<?php
declare(strict_types=1);

// Explicit opt-in. Never loads runtime connection configuration or applies migrations.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ini_set('display_errors', '0');
ini_set('zend.exception_ignore_args', '1');
define('APP_ROOT', dirname(__DIR__));
define('APP_BASE_URL', 'http://localhost');
date_default_timezone_set('Asia/Manila');
const STAGING_DATABASE = 'gabols_pos_v3_stage_016_017';

function stageCheck(bool $ok, string $label): void
{
    if (!$ok) { throw new RuntimeException($label); }
    $GLOBALS['checks'] = ($GLOBALS['checks'] ?? 0) + 1;
}
function stageConnect(string $database): PDO
{
    if (!in_array($database, [STAGING_DATABASE, 'gabols_pos_v2'], true)) {
        throw new RuntimeException('Unapproved database target.');
    }
    $user = getenv('DB_MAINTENANCE_USERNAME');
    $password = getenv('DB_MAINTENANCE_PASSWORD');
    if ($password === false && getenv('DB_MAINTENANCE_PASSWORD_FILE') !== false) {
        $file = realpath((string)getenv('DB_MAINTENANCE_PASSWORD_FILE'));
        $root = strtolower(str_replace('\\', '/', APP_ROOT.'/public/'));
        if ($file === false || !is_readable($file)
            || str_starts_with(strtolower(str_replace('\\', '/', $file)), $root)) {
            throw new RuntimeException('Invalid maintenance password file.');
        }
        $password = file_get_contents($file);
    }
    if (!$user || $user === 'gabols_pos_app' || $password === false || $password === '') {
        throw new RuntimeException('Maintenance credentials are unavailable in this process.');
    }
    $host = getenv('DB_MAINTENANCE_HOST') ?: '127.0.0.1';
    $port = getenv('DB_MAINTENANCE_PORT') ?: '3306';
    if ($host !== '127.0.0.1' || $port !== '3306') {
        throw new RuntimeException('This validation requires the approved local MariaDB endpoint.');
    }
    $pdo = new PDO('mysql:host='.$host.';port='.$port.';dbname='.$database.';charset=utf8mb4', $user, $password, [
        PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
        PDO::ATTR_STRINGIFY_FETCHES=>true, PDO::MYSQL_ATTR_MULTI_STATEMENTS=>false,
    ]);
    if ($database === 'gabols_pos_v2') { $pdo->exec('SET SESSION TRANSACTION READ ONLY'); }
    else { $pdo->exec('SET SESSION innodb_lock_wait_timeout=8'); }
    $pdo->exec("SET SESSION time_zone='+08:00'");
    return $pdo;
}
function get_db_connection(): PDO { return $GLOBALS['stage']; }
function e(string $text): string { return htmlspecialchars($text, ENT_QUOTES, 'UTF-8'); }
function app_url(string $path): string { return '/'.ltrim($path, '/'); }
function generate_csrf_token(): string { return 'staging-validation'; }
function redirect(string $path): never { throw new RuntimeException('Unexpected redirect.'); }
function stageReject(callable $action, string $message): void
{
    try { $action(); }
    catch (InvalidArgumentException $e) { stageCheck(str_contains($e->getMessage(), $message), 'Unexpected validation rejection.'); return; }
    throw new RuntimeException('Expected protection did not reject the operation.');
}
function stageQuote(string $identifier): string { return '`'.str_replace('`', '``', $identifier).'`'; }
function stageFingerprint(PDO $pdo, string $table, ?array $columns = null): array
{
    $selection = $columns === null ? '*' : implode(',', array_map('stageQuote', $columns));
    $rows = $pdo->query('SELECT '.$selection.' FROM '.stageQuote($table))->fetchAll(PDO::FETCH_NUM);
    $rows = array_map('serialize', $rows); sort($rows, SORT_STRING);
    return [count($rows), hash('sha256', serialize($rows))];
}
function stageSnapshot(PDO $pdo): array
{
    $snapshot = [];
    foreach (MigrationRunner::schema($pdo, true) as $table=>$_) { $snapshot[$table] = stageFingerprint($pdo, $table); }
    return $snapshot;
}
function stageSession(int $id, ?string $version = null): void
{
    $account = UserAccess::account($id);
    $_SESSION = ['user_id'=>$id, 'auth_version'=>$version ?? (string)$account['auth_version'],
        'authenticated_at'=>time(), 'last_authenticated_activity'=>time()];
}
function stageProfile(int $id, int $roleId, string $active = '1'): array
{
    $user = UserAccess::account($id);
    return ['full_name'=>$user['full_name'], 'username'=>$user['username'], 'role_id'=>(string)$roleId, 'is_active'=>$active];
}
function stageView(int $actorId, int $userId): DOMXPath
{
    $editingUser = AdminSettingsService::user($actorId, $userId); $values = $editingUser;
    $createValues = []; $error = ''; $errorForm = ''; $csrfToken = 'staging-validation';
    $rolesAvailable = UserAccess::ready(); $roles = AdminSettingsService::roles($actorId);
    $users = AdminSettingsService::users($actorId); $actor = ['id'=>$actorId];
    ob_start(); include APP_ROOT.'/app/Views/admin/settings/users.php'; $html = ob_get_clean();
    $document = new DOMDocument(); $prior = libxml_use_internal_errors(true);
    $document->loadHTML($html); libxml_clear_errors(); libxml_use_internal_errors($prior);
    return new DOMXPath($document);
}
function stageSidebar(string $workspace = 'admin'): string
{
    ob_start(); include APP_ROOT.'/app/Views/components/'.$workspace.'_sidebar.php'; return ob_get_clean();
}

require APP_ROOT.'/database/MigrationRunner.php';
require APP_ROOT.'/app/Services/AdminSettingsService.php';
require APP_ROOT.'/app/Services/SessionSecurity.php';
require APP_ROOT.'/app/Middleware/AuthMiddleware.php';
require APP_ROOT.'/app/Middleware/RoleMiddleware.php';

// Child processes receive no passwords on their command line or in result files.
function stageChild(string $mode): never
{
    $result = null;
    try {
        $input = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
        $base = realpath(APP_ROOT.'/storage/backups/database');
        $directory = realpath(dirname((string)$input['result']));
        if ($base === false || $directory === false || dirname($directory) !== $base
            || !str_starts_with(basename($directory), 'staging-validation-')) {
            throw new RuntimeException('Invalid validation directory.');
        }
        $result = $input['result'];
        if (!preg_match('/^[a-z0-9-]+\.json$/D', basename($result))) { throw new RuntimeException('Invalid result file.'); }
        $GLOBALS['stage'] = stageConnect(STAGING_DATABASE);
        if ($mode === 'guard') {
            $GLOBALS['stage']->exec('SET SESSION TRANSACTION READ ONLY');
            stageSession((int)$input['user'], (string)$input['version']);
            $_SERVER['REQUEST_URI'] = $input['path']; $_SERVER['HTTP_ACCEPT'] = 'application/json';
            http_response_code(200); ob_start();
            register_shutdown_function(static function () use ($result): void {
                if (is_file($result)) { return; }
                $body = ob_get_clean();
                file_put_contents($result, json_encode(['ok'=>true, 'status'=>http_response_code(),
                    'json'=>http_response_code() === 200 || is_array(json_decode($body, true))], JSON_THROW_ON_ERROR));
            });
            RoleMiddleware::requireAccess(); exit;
        }
        if (!in_array($mode, ['rename','demote','assign','delete-role'], true)) { throw new RuntimeException('Unknown child mode.'); }
        file_put_contents($result.'.ready', 'ready');
        $deadline = microtime(true) + 20;
        while (!is_file($input['gate'])) {
            clearstatcache(true, $input['gate']);
            if (microtime(true) > $deadline) { throw new RuntimeException('Concurrency gate timed out.'); }
            usleep(20000);
        }
        file_put_contents($result.'.attempt', 'attempt'); $start = microtime(true);
        try {
            if ($mode === 'assign') {
                AdminSettingsService::saveUser((int)$input['actor'], (int)$input['user'], stageProfile((int)$input['user'], (int)$input['role']));
            } elseif ($mode === 'delete-role') {
                AdminSettingsService::deleteRole((int)$input['actor'], (int)$input['role']);
            } else {
                AdminSettingsService::saveRole((int)$input['actor'], (int)$input['role'], $input['values']);
            }
            $outcome = ['ok'=>true, 'accepted'=>true];
        } catch (InvalidArgumentException $e) {
            $outcome = ['ok'=>true, 'accepted'=>false, 'reason'=>$e->getMessage()];
        }
        $outcome['seconds'] = microtime(true) - $start;
        file_put_contents($result, json_encode($outcome, JSON_THROW_ON_ERROR)); exit;
    } catch (Throwable $e) {
        if ($result !== null) { file_put_contents($result, json_encode(['ok'=>false, 'type'=>get_class($e), 'code'=>(string)$e->getCode()])); }
        exit(1);
    }
}
if (str_starts_with($argv[1] ?? '', '--child=')) { stageChild(substr($argv[1], 8)); }

function stageSpawn(string $mode, array $input, string $name): array
{
    $result = $GLOBALS['work'].'/'.$name.'.json'; $input['result'] = $result;
    $process = proc_open([PHP_BINARY, __FILE__, '--child='.$mode], [
        0=>['pipe','r'], 1=>['file',$result.'.stdout','w'], 2=>['file',$result.'.stderr','w'],
    ], $pipes, APP_ROOT, null, ['bypass_shell'=>true]);
    if (!is_resource($process)) { throw new RuntimeException('Cannot launch concurrent PHP process.'); }
    fwrite($pipes[0], json_encode($input, JSON_THROW_ON_ERROR)); fclose($pipes[0]);
    $child = ['process'=>$process, 'result'=>$result]; $GLOBALS['children'][] = $child;
    return $child;
}
function stageWaitFile(string $path): void
{
    $deadline = microtime(true) + 20;
    while (!is_file($path)) {
        clearstatcache(true, $path);
        if (microtime(true) > $deadline) { throw new RuntimeException('Staging child timed out.'); }
        usleep(20000);
    }
}
function stageResult(array $child): array
{
    stageWaitFile($child['result']);
    // A child finishes after publishing its result; wait boundedly before cleanup.
    $deadline = microtime(true) + 5;
    while (proc_get_status($child['process'])['running']) {
        if (microtime(true) > $deadline) { throw new RuntimeException('Child failed to exit.'); }
        usleep(20000);
    }
    $result = json_decode(file_get_contents($child['result']), true, 512, JSON_THROW_ON_ERROR);
    stageCheck(($result['ok'] ?? false) === true, 'A staging child failed; inspect its protected result file.');
    return $result;
}
function stageGuard(int $userId, string $path, int $expected, ?string $version = null): void
{
    $account = UserAccess::account($userId);
    $result = stageResult(stageSpawn('guard', ['user'=>$userId, 'path'=>$path,
        'version'=>$version ?? (string)$account['auth_version']], 'guard-'.bin2hex(random_bytes(4))));
    stageCheck($result['status'] === $expected && $result['json'], 'Real route middleware returned the wrong status.');
}
function stageRace(array $first, array $second, string $label): array
{
    $gate = $GLOBALS['work'].'/'.$label.'.gate';
    $a = stageSpawn($first['mode'], $first+['gate'=>$gate], $label.'-a');
    $b = stageSpawn($second['mode'], $second+['gate'=>$gate], $label.'-b');
    stageWaitFile($a['result'].'.ready'); stageWaitFile($b['result'].'.ready');
    file_put_contents($gate, 'go');
    return [stageResult($a), stageResult($b)];
}

if (($argv[1] ?? '') !== '--validate-staging') {
    fwrite(STDERR, "Use --validate-staging with maintenance credentials in this PowerShell session. No action taken.\n"); exit(2);
}
$checks = 0; $children = []; $fixtureUsers = []; $fixtureRoles = []; $originalManagers = [];
$baseline = null; $schemaBefore = null; $liveBefore = null; $phase = 'preflight'; $failure = null; $lockHeld = false;
try {
    $stage = stageConnect(STAGING_DATABASE); $live = stageConnect('gabols_pos_v2');
    $liveRunner = new MigrationRunner($live, APP_ROOT); $stageRunner = new MigrationRunner($stage, APP_ROOT);
    stageCheck($liveRunner->inspect()['stage'] === '015_password_reset_security', 'Live stage must remain 015.');
    $state = $stageRunner->inspect();
    stageCheck($state['stage'] === '017_user_management_access' && count($state['tracked']) === 17 && !$state['untracked'], 'Staging must have all 17 migrations applied.');
    $lock = 'gabols:migrate:'.hash('sha256', STAGING_DATABASE);
    $q = $stage->prepare('SELECT GET_LOCK(?,0)'); $q->execute([$lock]);
    stageCheck((int)$q->fetchColumn() === 1, 'Another staging migration or validation is running.'); $lockHeld = true;
    stageCheck(str_contains((string)file_get_contents(APP_ROOT.'/storage/.htaccess'), 'Require all denied'), 'Protected validation storage is required.');
    $work = APP_ROOT.'/storage/backups/database/staging-validation-'.bin2hex(random_bytes(8));
    stageCheck(mkdir($work, 0700) && mkdir($work.'/confirmation', 0700), 'Cannot create protected test workspace.');
    putenv('APP_ADMIN_CONFIRM_THROTTLE_DIR='.$work.'/confirmation'); $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    $schemaBefore = MigrationRunner::schema($stage, true); $baseline = stageSnapshot($stage); $liveBefore = stageSnapshot($live);
    foreach (MigrationRunner::schema($live, true) as $table=>$_) {
        if ($table === 'schema_migrations') { continue; }
        $columns = $live->query('SHOW COLUMNS FROM '.stageQuote($table))->fetchAll(PDO::FETCH_COLUMN);
        stageCheck(stageFingerprint($stage, $table, $columns) === $liveBefore[$table], 'Migration changed preexisting business values.');
    }
    $roles = $stage->query('SELECT * FROM roles ORDER BY id')->fetchAll();
    stageCheck(count($roles) === 2, 'Expected the pristine staging Admin and Cashier roles.');
    foreach (['admin'=>['Admin','all',array_keys(UserAccess::PERMISSIONS)], 'cashier'=>['Cashier','own',['dashboard','pos','orders','payments']]] as $slug=>$expected) {
        $matches = array_values(array_filter($roles, static fn($r) => $r['slug'] === $slug));
        stageCheck(count($matches) === 1, 'Initial role is missing.'); $role = $matches[0];
        $actual = json_decode($role['permissions'], true, 512, JSON_THROW_ON_ERROR); sort($actual); sort($expected[2]);
        stageCheck($role['name'] === $expected[0] && $role['scope'] === $expected[1] && (int)$role['is_system'] === 1 && $actual === $expected[2], 'Initial role permissions or scope changed.');
    }
    foreach ($stage->query(UserAccess::selectUsers())->fetchAll() as $user) {
        stageCheck($user['role_slug'] === $user['role'] && (int)$user['role_id'] > 0, 'Legacy user assignment was not preserved.');
        $expectedPermissions = (int)$user['is_active'] === 0 ? [] : ($user['role'] === 'admin'
            ? array_keys(UserAccess::PERMISSIONS) : ['dashboard','pos','orders','payments']);
        $actualPermissions = UserAccess::permissions($user); sort($actualPermissions); sort($expectedPermissions);
        stageCheck($actualPermissions === $expectedPermissions && UserAccess::workspace($user) === $user['role'], 'An existing Admin/Cashier account lost its access or workspace.');
        if (UserAccess::isManager($user) && password_get_info($user['password_hash'])['algoName'] !== 'unknown') { $originalManagers[] = $user; }
    }
    stageCheck(count($originalManagers) > 0, 'No usable initial administrator exists.');
    $initialActor = (int)$originalManagers[0]['id']; $tag = 'sv-'.bin2hex(random_bytes(5)); $password = bin2hex(random_bytes(16));
    $newRole = static function (string $suffix, array $permissions, string $scope = 'all') use ($initialActor, $tag, &$fixtureRoles): array {
        $role = AdminSettingsService::saveRole($initialActor, 0, ['name'=>$tag.' '.$suffix, 'slug'=>$tag.'-'.$suffix, 'permissions'=>$permissions, 'scope'=>$scope]);
        $fixtureRoles[] = (int)$role['id']; return $role;
    };
    $newUser = static function (string $suffix, int $roleId) use ($initialActor, $tag, $password, &$fixtureUsers): int {
        $user = AdminSettingsService::saveUser($initialActor, 0, ['full_name'=>'Staging validation', 'username'=>$tag.'.'.$suffix,
            'role_id'=>(string)$roleId, 'is_active'=>'1', 'password'=>$password, 'password_confirmation'=>$password]);
        $fixtureUsers[] = (int)$user['id']; return (int)$user['id'];
    };

    $phase = 'role CRUD and assignment';
    $managerA = $newRole('manager-a', ['dashboard','user_management']); $managerB = $newRole('manager-b', ['dashboard','user_management']);
    $a = $newUser('manager-a', (int)$managerA['id']); $b = $newUser('manager-b', (int)$managerB['id']);
    $review = $newRole('review', ['reports']); $reviewId = (int)$review['id'];
    $u = $newUser('review-a', $reviewId); $v = $newUser('review-b', $reviewId);
    stageCheck(in_array($reviewId, array_map('intval', array_column(AdminSettingsService::roles($a), 'id')), true), 'New role is not database-listed.');
    $view = stageView($a, $u);
    stageCheck($view->query('//dialog[@id="add-user-dialog"]//select[@name="role_id"]/option[@value="'.$reviewId.'"]')->length === 1, 'New role missing from Add User.');
    stageCheck($view->query('//form[input[@name="user_id" and @value="'.$u.'"]]//select[@name="role_id"]/option[@value="'.$reviewId.'" and @selected]')->length === 1, 'Assigned role missing from Edit User.');
    stageReject(fn()=>AdminSettingsService::saveRole($a, 0, ['name'=>$review['name'], 'slug'=>$review['slug'], 'permissions'=>['reports']]), 'already in use');
    stageReject(fn()=>AdminSettingsService::deleteRole($a, $reviewId), 'Reassign');
    stageReject(fn()=>AdminSettingsService::saveRole($u, 0, ['name'=>'Unauthorized', 'slug'=>'unauthorized', 'permissions'=>['user_management']]), 'required permission');
    $ownManager = $newRole('own-manager', ['user_management'], 'own');
    stageCheck($ownManager['permissions'] === ['user_management'], 'Management permission does not require All Records.');
    stageReject(fn()=>AdminSettingsService::saveUser($a, $u, stageProfile($u, 2147483647)), 'valid role');
    $versions = [(string)UserAccess::account($u)['auth_version'], (string)UserAccess::account($v)['auth_version']];
    AdminSettingsService::saveRole($a, $reviewId, $review);
    stageCheck((string)UserAccess::account($u)['auth_version'] === $versions[0], 'Unchanged role save revoked a session.');

    $phase = 'permission enforcement and session revocation';
    foreach ([$u,$v] as $id) {
        stageSession($id); $account = SessionSecurity::currentAccount();
        stageCheck($account !== null && UserAccess::permissions($account) === ['reports'], 'Assignment permissions differ.');
        stageCheck(UserAccess::landing($account) === '/admin/reports', 'Permission-based login landing failed.');
        $html = stageSidebar();
        stageCheck(str_contains($html, 'href="/admin/reports"') && !str_contains($html, 'href="/admin/products"'), 'Sidebar ignores assigned permissions.');
        stageReject(fn()=>UserAccess::requirePermission($id, 'products'), 'required permission');
    }
    stageGuard($u, '/admin/reports', 200);
    foreach (['/admin/products','/admin/products/save','/admin/settings/users/save','/admin/settings/roles/delete','/cashier/payments'] as $path) { stageGuard($u, $path, 403); }
    $edited = ['name'=>$tag.' renamed', 'slug'=>$tag.'-renamed', 'permissions'=>['products'], 'scope'=>'all'];
    AdminSettingsService::saveRole($a, $reviewId, $edited);
    foreach ([$u,$v] as $index=>$id) {
        stageCheck((int)UserAccess::account($id)['auth_version'] === (int)$versions[$index]+1, 'Role update did not revoke every assigned user.');
        stageGuard($id, '/admin/products/save', 401, $versions[$index]);
        stageSession($id); $account = SessionSecurity::currentAccount();
        stageCheck($account !== null && UserAccess::landing($account) === '/admin/products', 'Updated permissions did not reach fresh sessions.');
        $html = stageSidebar(); stageCheck(str_contains($html, 'href="/admin/products"') && !str_contains($html, 'href="/admin/reports"'), 'Updated sidebar permissions failed.');
    }
    stageGuard($u, '/admin/products/save', 200); stageGuard($u, '/admin/reports', 403);
    stageCheck(UserAccess::account($u)['role_name'] === $edited['name'], 'Renaming lost role relationships.');
    $counter = $newRole('counter', ['payments'], 'own'); $counterUser = $newUser('counter', (int)$counter['id']);
    stageCheck(UserAccess::landing(UserAccess::account($counterUser)) === '/cashier/payments', 'Own-record login landing failed.');
    stageSession($counterUser); SessionSecurity::currentAccount(); $html = stageSidebar('cashier');
    stageCheck(str_contains($html, 'href="/cashier/payments"') && !str_contains($html, 'href="/cashier/pos"'), 'Own-record sidebar ignores permissions.');
    stageGuard($counterUser, '/cashier/payments', 200); stageGuard($counterUser, '/admin/payments', 403);
    $disposable = $newRole('disposable', ['reports']); AdminSettingsService::deleteRole($a, (int)$disposable['id']);
    stageCheck(!in_array((int)$disposable['id'], array_map('intval', array_column(AdminSettingsService::roles($a), 'id')), true), 'Unassigned role deletion failed.');
    AdminSettingsService::deleteUser($a, $counterUser, $password);
    stageCheck(!empty(UserAccess::account($counterUser)['deleted_at']) && UserAccess::account($counterUser)['role_id'] === null, 'Soft deletion did not release assignment.');
    AdminSettingsService::deleteRole($a, (int)$counter['id']);

    $phase = 'concurrent role assignment and deletion';
    $race = $newRole('race', ['reports']); $raceId = (int)$race['id'];
    $outcomes = stageRace(['mode'=>'assign','actor'=>$a,'user'=>$u,'role'=>$raceId], ['mode'=>'delete-role','actor'=>$a,'role'=>$raceId], 'assignment-delete');
    stageCheck(count(array_filter($outcomes, static fn($r)=>$r['accepted'])) === 1, 'Assignment/delete race did not preserve assigned-role protection.');
    foreach ($outcomes as $outcome) { if (!$outcome['accepted']) { stageCheck(str_contains($outcome['reason'], 'Reassign') || str_contains($outcome['reason'], 'valid role'), 'Unexpected concurrency rejection.'); } }
    stageCheck((int)$stage->query('SELECT COUNT(*) FROM users u LEFT JOIN roles r ON r.id=u.role_id WHERE u.role_id IS NOT NULL AND r.id IS NULL')->fetchColumn() === 0, 'Concurrent mutation produced an orphan assignment.');

    $phase = 'row-lock serialization';
    $blocker = stageConnect(STAGING_DATABASE); $blocker->beginTransaction();
    $blocker->query(UserAccess::selectUsers().' ORDER BY u.id FOR UPDATE')->fetchAll();
    try {
        $gate = $work.'/serialize.gate';
        $child = stageSpawn('rename', ['actor'=>$a,'role'=>$reviewId,'values'=>$edited,'gate'=>$gate], 'serialize');
        stageWaitFile($child['result'].'.ready'); file_put_contents($gate, 'go'); stageWaitFile($child['result'].'.attempt');
        usleep(500000); clearstatcache(true, $child['result']);
        stageCheck(!is_file($child['result']) && proc_get_status($child['process'])['running'], 'Mutation escaped a held user/role lock.');
    } finally { $blocker->rollBack(); }
    $outcome = stageResult($child); stageCheck($outcome['accepted'] && $outcome['seconds'] >= 0.45, 'Mutation failed after lock release.');

    $phase = 'last-administrator protection';
    $deactivate = $stage->prepare('UPDATE users SET is_active=0, updated_at=updated_at WHERE id=?');
    foreach ($originalManagers as $manager) { $deactivate->execute([$manager['id']]); }
    AdminSettingsService::saveUser($a, $b, stageProfile($b, (int)$managerB['id'], '0'));
    stageReject(fn()=>AdminSettingsService::saveUser($a, $a, stageProfile($a, (int)$managerA['id'], '0')), 'At least one');
    $demoteA = ['name'=>$managerA['name'],'slug'=>$managerA['slug'],'permissions'=>['dashboard'],'scope'=>'all'];
    stageReject(fn()=>AdminSettingsService::saveRole($a, (int)$managerA['id'], $demoteA), 'At least one');
    stageReject(fn()=>AdminSettingsService::deleteUser($a, $a, $password), 'own account');
    stageCheck(UserAccess::isManager(UserAccess::account($a)), 'Failed demotion did not roll back.');
    AdminSettingsService::saveUser($a, $b, stageProfile($b, (int)$managerB['id'], '1'));
    $demoteB = ['name'=>$managerB['name'],'slug'=>$managerB['slug'],'permissions'=>['dashboard'],'scope'=>'all'];
    $phase = 'concurrent administrator demotion';
    $outcomes = stageRace(['mode'=>'demote','actor'=>$a,'role'=>(int)$managerA['id'],'values'=>$demoteA], ['mode'=>'demote','actor'=>$b,'role'=>(int)$managerB['id'],'values'=>$demoteB], 'admin-demotion');
    stageCheck(count(array_filter($outcomes, static fn($r)=>$r['accepted'])) === 1, 'Concurrent demotion removed administrator protection.');
    foreach ($outcomes as $outcome) { if (!$outcome['accepted']) { stageCheck(str_contains($outcome['reason'], 'At least one'), 'Unexpected administrator-race rejection.'); } }
    stageCheck(count(array_filter([$a,$b], static fn($id)=>UserAccess::isManager(UserAccess::account($id)))) === 1, 'Expected exactly one surviving test administrator.');
} catch (Throwable $e) {
    $failure = $e instanceof PDOException ? 'SQLSTATE '.$e->getCode().' / driver '.(int)($e->errorInfo[1] ?? 0) : $e->getMessage();
} finally {
    // Stop child writers before restoring the copied original accounts and removing fixtures.
    foreach ($children as $child) {
        if (!is_resource($child['process'])) { continue; }
        if (proc_get_status($child['process'])['running']) { proc_terminate($child['process']); }
        proc_close($child['process']);
    }
    if (isset($blocker) && $blocker->inTransaction()) { $blocker->rollBack(); }
    try {
        if (isset($stage)) {
            if ($stage->inTransaction()) { $stage->rollBack(); }
            $stage->beginTransaction();
            $restore = $stage->prepare('UPDATE users SET is_active=?, updated_at=? WHERE id=?');
            foreach ($originalManagers as $manager) { $restore->execute([$manager['is_active'],$manager['updated_at'],$manager['id']]); }
            $deleteUser = $stage->prepare('DELETE FROM users WHERE id=?');
            foreach ($fixtureUsers as $id) { $deleteUser->execute([$id]); }
            $deleteRole = $stage->prepare('DELETE FROM roles WHERE id=?');
            foreach ($fixtureRoles as $id) { $deleteRole->execute([$id]); }
            $stage->commit();
            if ($baseline !== null) { stageCheck(stageSnapshot($stage) === $baseline, 'Cleanup did not preserve the original staging records.'); }
            if ($schemaBefore !== null) { stageCheck(MigrationRunner::schema($stage, true) === $schemaBefore, 'Validation changed the staging schema.'); }
            if ($liveBefore !== null) { stageCheck(stageSnapshot($live) === $liveBefore && $liveRunner->inspect()['stage'] === '015_password_reset_security', 'Live data or schema changed.'); }
            if ($baseline !== null) { stageCheck($stageRunner->inspect() === $state, 'Staging migration tracking changed.'); }
        }
    } catch (Throwable $e) {
        if (isset($stage) && $stage->inTransaction()) { $stage->rollBack(); }
        $failure = ($failure ? $failure.'; ' : '').'Cleanup/integrity verification failed. Preserve staging and its backup; do not retry.';
    }
    if ($lockHeld) {
        try { $q = $stage->prepare('SELECT RELEASE_LOCK(?)'); $q->execute([$lock]); }
        catch (Throwable $e) { $failure = ($failure ? $failure.'; ' : '').'Could not release staging validation lock.'; }
    }
}
if ($failure !== null) {
    fwrite(STDERR, 'STOP ['.$phase.']: '.$failure.PHP_EOL); exit(1);
}
echo 'PASS: '.$checks.' MariaDB staging checks; role CRUD, assignments, middleware, sessions and administrator protection.'.PHP_EOL;
echo 'PASS: concurrent assignment/delete, row-lock serialization and last-administrator demotion.'.PHP_EOL;
echo 'PASS: original staging records restored; live data/schema unchanged; no migrations applied by tests.'.PHP_EOL;
echo 'Protected child results: '.$work.PHP_EOL;
