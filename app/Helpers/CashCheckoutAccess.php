<?php
declare(strict_types=1);

final class CashCheckoutAccess
{
    /** Session-selected operator and URL namespace; request fields never select another user or role. */
    public static function requireOperator(): array
    {
        return AuthMiddleware::requireLogin();
    }

    /** Shared workflow links retain the signed-in role's navigation namespace. */
    public static function route(string $page): string
    {
        $role = ($_SESSION['user_role'] ?? '') === 'admin' ? 'admin' : 'cashier';
        if ($role === 'admin' && ($page === 'orders' || str_starts_with($page, 'orders?'))) {
            $page = 'pending-orders' . substr($page, strlen('orders'));
        }
        return '/' . $role . '/' . ltrim($page, '/');
    }

    public static function enabled(): bool
    {
        return self::featureEnabled('cash_checkout_enabled', 'GABOLS_CASH_CHECKOUT_PREVIEW');
    }

    public static function gcashEnabled(): bool
    {
        return self::featureEnabled('gcash_payments_enabled', 'GABOLS_GCASH_PAYMENTS_PREVIEW');
    }

    private static function featureEnabled(string $key, string $previewVariable): bool
    {
        $path = APP_ROOT . '/config/app.php';
        if (!is_file($path) || !is_readable($path)) { return false; }
        // Config files return data; incidental output must never enter an HTML attribute.
        try {
            ob_start();
            try { $app = require $path; } finally { ob_end_clean(); }
        } catch (Throwable $e) { return false; }
        $enabled = is_array($app) ? self::normalizeBoolean($app[$key] ?? null) : null;
        // Missing or unrecognized configuration fails closed, even in preview.
        if ($enabled === null) { return false; }
        if ($enabled === true) { return true; }
        // A preview cannot be enabled for the business database by an environment flag.
        return getenv($previewVariable) === '1'
            && preg_match('/^gabols_stage4b_test_[a-f0-9]{16}$/D', get_database_config()['database']) === 1;
    }

    private static function normalizeBoolean(mixed $value): ?bool
    {
        if (is_bool($value)) { return $value; }
        if (!is_string($value)) { return null; }
        return match (strtolower(trim($value))) {
            'true' => true,
            'false' => false,
            default => null,
        };
    }
}
