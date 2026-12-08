<?php
declare(strict_types=1);

/** Database roles authorize access; workspace names only select existing views/record scope. */
final class UserAccess
{
    public const PERMISSIONS = [
        'dashboard'=>'Dashboard', 'pos'=>'Point of Sale', 'orders'=>'Pending Orders',
        'payments'=>'Payment History', 'reports'=>'Sales Report', 'products'=>'Products',
        'inventory'=>'Inventory', 'settings'=>'Settings', 'user_management'=>'User Management',
    ];

    public static function ready(): bool
    {
        static $ready;
        if ($ready === null) {
            $q = get_db_connection()->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND ((TABLE_NAME='users' AND COLUMN_NAME IN ('role_id','deleted_at','recovery_invalidated_at')) OR (TABLE_NAME='roles' AND COLUMN_NAME IN ('id','slug','permissions','is_system','scope')))");
            $ready = (int)$q->fetchColumn() === 8;
        }
        return $ready;
    }

    public static function selectUsers(): string
    {
        if (!self::ready()) { return 'SELECT u.* FROM users u'; }
        return 'SELECT u.*, r.name AS role_name, r.slug AS role_slug, r.permissions AS role_permissions, r.scope AS role_scope FROM users u LEFT JOIN roles r ON r.id=u.role_id';
    }

    public static function account(int $id): array|false
    {
        $q = get_db_connection()->prepare(self::selectUsers().' WHERE u.id=? LIMIT 1');
        $q->execute([$id]);
        $account = $q->fetch();
        if ($account) { $account['role'] = self::workspace($account); }
        return $account;
    }

    /** The original protected account, not a custom role with administrative permissions. */
    public static function protectedAdministrator(): array|false
    {
        if (!self::ready()) { return false; }
        return get_db_connection()->query(self::selectUsers()." WHERE r.is_system=1 AND r.slug='admin' AND u.is_active=1 AND u.deleted_at IS NULL ORDER BY u.id LIMIT 1")->fetch();
    }

    public static function isManager(array $user): bool
    {
        return in_array('user_management', self::permissions($user), true);
    }

    public static function hasAllRecords(array $user): bool
    {
        return self::ready() ? ($user['role_scope'] ?? '') === 'all' : ($user['role'] ?? '') === 'admin';
    }

    public static function workspace(array $user): string
    {
        // Compatibility with the unmigrated installation only. No managed role uses its name/key here.
        if (!self::ready()) { return (string)$user['role']; }
        return ($user['role_scope'] ?? '') === 'all' ? 'admin' : 'cashier';
    }

    public static function requirePermission(int $id, string|array $permissions): array
    {
        $account = self::account($id);
        if (!$account || !array_intersect((array)$permissions, self::permissions($account))) { throw new InvalidArgumentException('An active account with the required permission is required.'); }
        return $account;
    }

    public static function requireAccount(int $id): array
    {
        $account = self::account($id);
        if (!$account || !empty($account['deleted_at']) || (int)$account['is_active'] !== 1 || (self::ready() && empty($account['role_scope']))) { throw new InvalidArgumentException('An active account is required.'); }
        return $account;
    }

    public static function permissions(array $user): array
    {
        if (!empty($user['deleted_at']) || (int)$user['is_active'] !== 1) { return []; }
        // Temporary bridge for schema 015 while the database upgrade awaits approval.
        if (!self::ready()) { return $user['role'] === 'admin' ? array_keys(self::PERMISSIONS) : ['dashboard','pos','orders','payments']; }
        if (empty($user['role_slug'])) { return []; } // Broken assignments fail closed.
        $permissions = json_decode((string)$user['role_permissions'], true);
        if (!is_array($permissions) || array_filter($permissions, static fn($p) => !is_string($p) || !isset(self::PERMISSIONS[$p]))) { return []; }
        return array_values(array_unique($permissions));
    }

    private static function isSelfServicePath(string $path): bool
    {
        return in_array(trim($path, '/'), ['account/security', 'account/security/password',
            'admin/settings/security', 'admin/settings/security/password',
            'account/profile', 'account/profile/save', 'account/profile/picture',
            'cashier/profile', 'cashier/profile/save', 'cashier/profile/picture',
            'admin/settings/profile', 'admin/settings/profile/save', 'admin/settings/profile/picture'], true);
    }

    public static function permissionForPath(string $path): ?string
    {
        $path = trim($path, '/');
        if (self::isSelfServicePath($path)) { return null; }
        if (preg_match('~^(admin|cashier)/(?:settings/security(?:/password)?|profile(?:/save|/picture)?)$~D', $path)) { return null; }
        $parts = explode('/', $path);
        if (!in_array($parts[0] ?? '', ['admin','cashier'], true)) { return '__denied'; }
        if (($parts[1] ?? '') === 'settings') {
            return in_array($parts[2] ?? '', ['users','roles'], true) ? 'user_management' : 'settings';
        }
        return match ($parts[1] ?? '') {
            'dashboard','notifications' => 'dashboard',
            'pos','checkout' => 'pos',
            'orders','pending-orders' => 'orders',
            'payments','receipt' => 'payments',
            'reports' => 'reports',
            'products' => 'products',
            'inventory','ingredients','recipes','addons' => 'inventory',
            default => '__denied',
        };
    }

    public static function allowsPath(array $user, string $path): bool
    {
        if (self::isSelfServicePath($path)) {
            return !empty($user['id']) && empty($user['deleted_at']) && (int)($user['is_active'] ?? 0) === 1;
        }
        $permission = self::permissionForPath($path);
        $prefix = explode('/', trim($path, '/'))[0] ?? '';
        if ($permission === null) {
            // Shared Settings embeds the same session-owned profile/security forms.
            return $prefix === self::workspace($user)
                || ($prefix === 'admin' && in_array('settings', self::permissions($user), true));
        }
        if ($prefix !== self::moduleWorkspace($user, $permission)) { return false; }
        return in_array($permission, self::permissions($user), true);
    }

    /** Shared management modules retain their existing routes; URL names grant no record scope. */
    public static function moduleWorkspace(array $user, ?string $permission): string
    {
        return in_array($permission, ['reports','products','inventory','settings','user_management'], true)
            ? 'admin' : self::workspace($user);
    }

    public static function modulePath(array $user, string $permission): string
    {
        $workspace = self::moduleWorkspace($user, $permission);
        $page = match ($permission) {
            'orders' => $workspace === 'admin' ? 'pending-orders' : 'orders',
            'settings' => 'settings/store', 'user_management' => 'settings/users',
            default => $permission,
        };
        return '/'.$workspace.'/'.$page;
    }

    public static function landing(array $user): string
    {
        foreach (array_keys(self::PERMISSIONS) as $permission) {
            if (in_array($permission, self::permissions($user), true)) { return self::modulePath($user, $permission); }
        }
        return '/account/security';
    }
}
