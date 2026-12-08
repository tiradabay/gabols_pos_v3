<?php
declare(strict_types=1);

require_once __DIR__ . '/../Helpers/DeploymentUrl.php';
require_once __DIR__ . '/UserAccess.php';

final class SessionSecurity
{
    public const IDLE_TIMEOUT = 1800;
    public const ABSOLUTE_LIFETIME = 28800;

    public static function start(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) { return; }
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.use_trans_sid', '0');
        ini_set('session.gc_maxlifetime', (string)self::ABSOLUTE_LIFETIME);
        if (ini_get('session.use_strict_mode') !== '1') { throw new RuntimeException('Strict sessions are required.'); }
        $https = strtolower((string)($_SERVER['HTTPS'] ?? ''));
        // The configured public origin also covers TLS termination with an HTTP backend.
        $base = DeploymentUrl::baseUrl($_SERVER);
        $secure = strtolower((string)parse_url($base, PHP_URL_SCHEME)) === 'https'
            || ($https !== '' && $https !== 'off' && $https !== '0')
            || (string)($_SERVER['SERVER_PORT'] ?? '') === '443';
        // Do not trust client-supplied forwarding headers to decide cookie transport.
        session_set_cookie_params(['lifetime'=>0, 'path'=>'/', 'secure'=>$secure,
            'httponly'=>true, 'samesite'=>'Lax']);
        if (!session_start()) { throw new RuntimeException('A secure session could not be started.'); }
    }

    public static function establish(array $user, ?int $now = null): void
    {
        if (!self::validVersion($user['auth_version'] ?? null)) {
            throw new RuntimeException('The session security migration is required.');
        }
        self::start();
        if (!session_regenerate_id(true)) { throw new RuntimeException('A secure session could not be established.'); }
        $now ??= time();
        // Never retain a previous account's cart, review tokens, or pre-login CSRF token.
        $_SESSION = ['user_id'=>(int)$user['id'], 'user_role'=>$user['role'],
            'user_name'=>$user['full_name'], 'username'=>$user['username'],
            'auth_version'=>(string)$user['auth_version'], 'authenticated_at'=>$now,
            'last_authenticated_activity'=>$now, 'csrf_token'=>bin2hex(random_bytes(32))];
    }

    /** Always reads the current account; no request parameters or per-request role cache. */
    public static function currentAccount(?int $now = null): ?array
    {
        $now ??= time();
        $id = $_SESSION['user_id'] ?? null;
        $id = is_int($id) || is_string($id)
            ? filter_var($id, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]) : false;
        $issued = $_SESSION['authenticated_at'] ?? null;
        $activity = $_SESSION['last_authenticated_activity'] ?? null;
        $version = $_SESSION['auth_version'] ?? null;
        if ($id === false || !is_int($issued) || !is_int($activity) || $issued > $now || $activity > $now
            || $activity < $issued || $now - $activity >= self::IDLE_TIMEOUT
            || $now - $issued >= self::ABSOLUTE_LIFETIME || !self::validVersion($version)) {
            self::invalidate(); return null;
        }
        $account = UserAccess::account((int)$id);
        if (!$account || !empty($account['deleted_at']) || (int)$account['is_active'] !== 1
            || (UserAccess::ready() && !in_array($account['role_scope'] ?? '', ['all','own'], true))
            || !self::validVersion($account['auth_version']) || !hash_equals((string)$account['auth_version'], (string)$version)) {
            self::invalidate(); return null;
        }
        $_SESSION['user_role'] = $account['role'];
        $_SESSION['user_role_name'] = $account['role_name'] ?? 'Unassigned';
        $_SESSION['user_permissions'] = UserAccess::permissions($account);
        $_SESSION['last_authenticated_activity'] = $now;
        return $account;
    }

    private static function validVersion(mixed $version): bool
    {
        return (is_int($version) || is_string($version)) && preg_match('/^[1-9][0-9]{0,9}$/D', (string)$version) === 1;
    }

    public static function invalidate(): void
    {
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            if (!headers_sent() && ini_get('session.use_cookies')) {
                $cookie = session_get_cookie_params();
                setcookie(session_name(), '', ['expires'=>time()-42000, 'path'=>$cookie['path'],
                    'domain'=>$cookie['domain'], 'secure'=>$cookie['secure'], 'httponly'=>true, 'samesite'=>'Lax']);
            }
            session_destroy();
        }
        if (session_status() !== PHP_SESSION_ACTIVE) { session_id(''); }
    }
}
