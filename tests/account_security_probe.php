<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || !str_starts_with($probe ?? '', '--security-')) { http_response_code(404); exit; }
define('APP_NAME', 'Account Security verification');
function validate_csrf_token(string $token): void { if ($token !== 'synthetic-csrf') { throw new InvalidArgumentException('Invalid token'); } }
function flash_message(string $type, string $message): void {}
class AuthenticationService { public function logout(): void { SessionSecurity::invalidate(); } }
require APP_ROOT.'/app/Controllers/AdminSettingsController.php';
$role = AdminSettingsService::saveRole(1,0,['name'=>'Security only','permissions'=>[], 'scope'=>$probe === '--security-page-all' ? 'all' : 'own']);
AdminSettingsService::saveUser(1,3,profile('cashier.one','security-only'));
sessionFor(3);
$other = UserAccess::account(1); $own = UserAccess::account(3);
$newPassword = bin2hex(random_bytes(16));
$pdo->exec('INSERT INTO password_reset_otps(user_id,is_consumed) VALUES(3,0)');
register_shutdown_function(static function () use ($other,$own,$newPassword): void {
    $current = UserAccess::account(3);
    echo 'ownChanged=',(int)password_verify($newPassword,$current['password_hash']),
        '; otherUnchanged=',(int)(UserAccess::account(1) === $other),
        '; ownUnchanged=',(int)($current === $own),
        '; tokenConsumed=',(int)get_db_connection()->query('SELECT is_consumed FROM password_reset_otps WHERE user_id=3')->fetchColumn(),
        '; sessionCleared=',(int)empty($_SESSION['user_id']),PHP_EOL;
});
$page = in_array($probe, ['--security-page','--security-page-all','--security-legacy','--security-query'], true);
$_SERVER['REQUEST_URI'] = $probe === '--security-legacy' ? '/admin/settings/security' : ($page ? '/account/security' : '/account/security/password');
$_SERVER['REQUEST_METHOD'] = $page || $probe === '--security-method' ? 'GET' : 'POST';
$_GET = $probe === '--security-query' ? ['user_id'=>'1'] : [];
$_POST = $page ? [] : ['csrf_token'=>$probe === '--security-csrf' ? 'invalid' : 'synthetic-csrf',
    'current_password'=>$probe === '--security-bad-current' ? 'incorrect' : $password,
    'password'=>$newPassword, 'password_confirmation'=>$probe === '--security-confirmation' ? 'different confirmation' : $newPassword];
if ($probe === '--security-target') { $_POST['user_id'] = '1'; }
if ($probe === '--security-privileged') { $_POST['role_id'] = '1'; $_POST['is_active'] = '0'; }
if ($probe === '--security-anonymous') { $_SESSION = []; $_SERVER['HTTP_ACCEPT'] = 'application/json'; }
if ($probe === '--security-inactive') { $pdo->exec('UPDATE users SET is_active=0 WHERE id=3'); }
$controller = new AdminSettingsController();
if ($page) { $controller->security(); } else { $controller->changePassword(); }
