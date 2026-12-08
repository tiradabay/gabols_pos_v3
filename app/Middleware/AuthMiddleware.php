<?php
declare(strict_types=1);

class AuthMiddleware
{
    public static function requireLogin(): array
    {
        $json = str_contains(strtolower((string)($_SERVER['HTTP_ACCEPT'] ?? '')), 'application/json')
            || strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest';
        if (empty($_SESSION['user_id'])) {
            if (!$json) { redirect('/login'); }
            self::deny(401, 'Authentication required.', $json);
        }
        try { $account = SessionSecurity::currentAccount(); }
        catch (Throwable $e) {
            error_log('Current-account authorization lookup failed: ' . get_class($e));
            self::deny(503, 'Authorization is temporarily unavailable. Please try again.', $json);
        }
        if ($account === null) { self::deny(401, 'Your session is no longer valid. Please sign in again.', $json); }
        $path = DeploymentUrl::requestPath((string)($_SERVER['REQUEST_URI'] ?? '/'), APP_BASE_URL);
        if ($path === null || !UserAccess::allowsPath($account, $path)) { self::deny(403, 'Forbidden.', $json); }
        return $account;
    }

    private static function deny(int $status, string $message, bool $json): never
    {
        http_response_code($status); header('Cache-Control: no-store, private');
        header('Content-Type: ' . ($json ? 'application/json' : 'text/plain') . '; charset=UTF-8');
        echo $json ? json_encode(['error'=>$message], JSON_THROW_ON_ERROR) : $message;
        exit;
    }
}
