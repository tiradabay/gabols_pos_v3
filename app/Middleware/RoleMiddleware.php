<?php

declare(strict_types=1);

class RoleMiddleware
{
    public static function requireAccess(): void
    {
        $account = AuthMiddleware::requireLogin();

        // AuthMiddleware checks current database permissions and record scope.
        $_SESSION['user_role'] = UserAccess::workspace($account);
    }

    private static function expectsJson(): bool
    {
        return str_contains(strtolower((string)($_SERVER['HTTP_ACCEPT'] ?? '')), 'application/json')
            || strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest';
    }

    private static function deny(int $status, string $message): never
    {
        http_response_code($status);
        header('Cache-Control: no-store, private');
        if (self::expectsJson()) {
            header('Content-Type: application/json; charset=UTF-8');
            echo json_encode(['error' => $message], JSON_THROW_ON_ERROR);
        } else {
            header('Content-Type: text/plain; charset=UTF-8');
            echo $message;
        }
        exit;
    }
}
