<?php
declare(strict_types=1);
require_once __DIR__ . '/UserAccess.php';
require_once __DIR__ . '/LoginThrottle.php';

final class AdminSettingsService
{
    private const PUBLIC_FIELDS = 'id, full_name, username, role, is_active, last_login_at, created_at, updated_at';
    public const ROLE_PERMISSIONS = UserAccess::PERMISSIONS;

    public static function canAssignRoleToNewUser(array $role): bool
    {
        return !((int)($role['is_system'] ?? 0) === 1 && ($role['slug'] ?? '') === 'admin');
    }

    public static function requireManager(int $actorId): array
    {
        $actor = UserAccess::requirePermission($actorId, 'user_management');
        if (!UserAccess::isManager($actor)) { throw new InvalidArgumentException('User Management permission is required.'); }
        return $actor;
    }

    private static function requireRoleSchema(): void
    {
        if (!UserAccess::ready()) { throw new InvalidArgumentException('Role assignment and deletion require database migrations 016 and 017.'); }
    }

    public static function roles(int $actorId): array
    {
        self::requireManager($actorId);
        self::requireRoleSchema();
        return get_db_connection()->query('SELECT id, name, slug, permissions, scope, is_system FROM roles ORDER BY name, id')->fetchAll();
    }

    public static function saveRole(int $actorId, int $id, array $input): array
    {
        self::requireManager($actorId);
        self::requireRoleSchema();
        $name = $input['name'] ?? '';
        $slug = $input['slug'] ?? '';
        if ($id === 0 && $slug === '' && is_string($name)) { $slug = substr(trim((string)preg_replace('/[^a-z0-9]+/', '-', strtolower(trim($name))), '-'), 0, 40); }
        if ($id === 0 && is_string($slug) && (strlen($slug) < 2 || !preg_match('/^[a-z]/', $slug))) { $slug = 'role-'.($slug !== '' ? $slug : bin2hex(random_bytes(4))); }
        $permissions = $input['permissions'] ?? [];
        $scope = $input['scope'] ?? 'all';
        if (!in_array($scope, ['all','own'], true)) { throw new InvalidArgumentException('Choose a valid access scope.'); }
        if (!is_string($name) || trim($name) === '' || mb_strlen(trim($name)) > 80 || preg_match('/[\x00-\x1F\x7F]/', $name)) {
            throw new InvalidArgumentException('Role name is required and must be at most 80 characters.');
        }
        if (!is_string($slug) || !preg_match('/^[a-z][a-z0-9_-]{1,39}$/D', $slug)) {
            throw new InvalidArgumentException('Role key must use 2–40 lowercase letters, numbers, underscores, or hyphens.');
        }
        if (!is_array($permissions) || array_filter($permissions, static fn($permission) => !is_string($permission) || !array_key_exists($permission, self::ROLE_PERMISSIONS))) {
            throw new InvalidArgumentException('Choose valid role permissions.');
        }
        $permissions = array_values(array_unique($permissions)); sort($permissions);
        if ($id < 0) { throw new InvalidArgumentException('Choose a valid role.'); }
        try {
            return self::mutate($actorId, static function (PDO $pdo, array $users) use ($actorId, $name, $slug, $permissions, $scope, $id): array {
            if ($id > 0) {
                $find = $pdo->prepare('SELECT * FROM roles WHERE id=? FOR UPDATE'); $find->execute([$id]); $existing = $find->fetch();
                if (!$existing) { throw new InvalidArgumentException('The selected role was not found.'); }
                $q = $pdo->prepare('UPDATE roles SET name=?, slug=?, permissions=?, scope=? WHERE id=?');
                $q->execute([trim($name), $slug, json_encode($permissions, JSON_THROW_ON_ERROR), $scope, $id]);
                $oldPermissions = json_decode($existing['permissions'], true) ?: []; sort($oldPermissions);
                if ($oldPermissions !== $permissions || $existing['scope'] !== $scope) {
                    $workspace = $scope === 'all' ? 'admin' : 'cashier';
                    $pdo->prepare('UPDATE users SET role=?, auth_version=auth_version+1 WHERE role_id=?')->execute([$workspace, $id]);
                }
            } else {
                $q = $pdo->prepare('INSERT INTO roles (name, slug, permissions, scope, is_system) VALUES (?, ?, ?, ?, 0)');
                $q->execute([trim($name), $slug, json_encode($permissions, JSON_THROW_ON_ERROR), $scope]); $id = (int)$pdo->lastInsertId();
            }
            return ['id'=>$id, 'name'=>trim($name), 'slug'=>$slug, 'permissions'=>$permissions, 'scope'=>$scope, 'actor_reauth'=>isset($existing) && ($oldPermissions !== $permissions || $existing['scope'] !== $scope) && (int)($users[$actorId]['role_id'] ?? 0)===$id];
            });
        } catch (InvalidArgumentException $e) {
            if ($e->getMessage() === 'This username is already in use.') { throw new InvalidArgumentException('That role name or key is already in use.'); }
            throw $e;
        }
    }

    public static function deleteRole(int $actorId, int $id): void
    {
        self::requireManager($actorId);
        self::requireRoleSchema();
        if ($id < 1) { throw new InvalidArgumentException('Choose a valid role.'); }
        self::mutate($actorId, static function (PDO $pdo, array $users) use ($id): array {
        foreach ($users as $user) { if ((int)($user['role_id'] ?? 0) === $id) { throw new InvalidArgumentException('Reassign all accounts using this role before deleting it.'); } }
        $q = $pdo->prepare('DELETE FROM roles WHERE id=?'); $q->execute([$id]);
        if ($q->rowCount() !== 1) { throw new InvalidArgumentException('The selected role was not found or is protected.'); }
        return [];
        });
    }

    public static function users(int $actorId): array
    {
        self::requireManager($actorId);
        $rows = get_db_connection()->query(UserAccess::selectUsers().(UserAccess::ready() ? ' WHERE u.deleted_at IS NULL' : '').' ORDER BY u.full_name, u.id')->fetchAll();
        return array_map([self::class, 'publicUser'], $rows);
    }

    public static function user(int $actorId, int $id): array
    {
        self::requireManager($actorId);
        $row = UserAccess::account($id);
        if ($id < 1 || !$row || !empty($row['deleted_at'])) { throw new InvalidArgumentException('The selected user was not found.'); }
        return self::publicUser($row);
    }

    private static function publicUser(array $row): array
    {
        $public = array_intersect_key($row, array_flip(explode(', ', self::PUBLIC_FIELDS . ', role_id, role_name, role_scope, deleted_at')));
        return $public;
    }

    private static function text(array $input, string $field): string
    {
        $value = $input[$field] ?? '';
        if (!is_string($value)) { throw new InvalidArgumentException('A user form value is invalid.'); }
        return $value;
    }

    private static function profile(array $input): array
    {
        $name = trim(self::text($input, 'full_name'));
        $username = trim(self::text($input, 'username'));
        $role = filter_var(self::text($input, 'role_id'), FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
        $active = self::text($input, 'is_active');
        if ($name === '' || mb_strlen($name) > 150 || preg_match('/[\x00-\x1F\x7F]/', $name)) {
            throw new InvalidArgumentException('Full name is required and must be at most 150 characters.');
        }
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._@-]{2,79}$/D', $username)) {
            throw new InvalidArgumentException('Username must be 3–80 characters using letters, numbers, dots, underscores, @ or hyphens.');
        }
        if ($role === false || !in_array($active, ['0', '1'], true)) {
            throw new InvalidArgumentException('Choose a valid role and account status.');
        }
        return ['full_name' => $name, 'username' => $username, 'role_id' => $role, 'is_active' => (int)$active];
    }

    private static function newPassword(string $password, string $confirmation): string
    {
        if (mb_strlen($password) < 12 || strlen($password) > 72 || preg_match('/[\x00-\x1F\x7F]/', $password)) {
            throw new InvalidArgumentException('Use a password with at least 12 characters, at most 72 bytes, and no control characters.');
        }
        if (!hash_equals($password, $confirmation)) { throw new InvalidArgumentException('The new password and confirmation do not match.'); }
        return password_hash($password, PASSWORD_DEFAULT);
    }

    /** Serialize user mutations in ID order, including the last usable Admin check. */
    private static function mutate(int $actorId, callable $action, bool $manager = true): array
    {
        $pdo = get_db_connection(); $pdo->beginTransaction();
        try {
            $rows = $pdo->query(UserAccess::selectUsers().' ORDER BY u.id FOR UPDATE')->fetchAll();
            $users = array_column($rows, null, 'id');
            $actor = $users[$actorId] ?? null;
            if (!$actor || (int)$actor['is_active'] !== 1 || !empty($actor['deleted_at']) || ($manager && !UserAccess::isManager($actor))) {
                throw new InvalidArgumentException('An active account with User Management permission is required.');
            }
            $result = $action($pdo, $users, $actor);
            if ($manager && UserAccess::ready()) {
                $remaining = $pdo->query(UserAccess::selectUsers().' ORDER BY u.id FOR UPDATE')->fetchAll();
                if (!array_filter($remaining, static fn($user) => UserAccess::isManager($user) && password_get_info($user['password_hash'])['algoName'] !== 'unknown')) { throw new InvalidArgumentException('At least one usable active administrator with User Management permission must remain.'); }
            }
            $pdo->commit();
            return $result;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            if ($e instanceof PDOException && (int)($e->errorInfo[1] ?? 0) === 1062) {
                throw new InvalidArgumentException('This username is already in use.');
            }
            throw $e;
        }
    }

    public static function saveUser(int $actorId, int $id, array $input): array
    {
        self::requireRoleSchema();
        if ($id < 0) { throw new InvalidArgumentException('Choose a valid user.'); }
        $profile = self::profile($input);
        $hash = $id === 0 ? self::newPassword(self::text($input, 'password'), self::text($input, 'password_confirmation')) : null;
        $hasEmail = array_key_exists('recovery_email', $input);
        $emailInput = $hasEmail ? self::text($input, 'recovery_email') : '';
        $result = self::mutate($actorId, static function (PDO $pdo, array $users) use ($actorId, $id, $profile, $hash, $hasEmail, $emailInput): array {
            $email = null;
            if ($hasEmail) {
                self::recoveryEmailActor($actorId, $id);
                $email = self::recoveryEmailAddress($emailInput);
                foreach ($users as $user) {
                    if ((int)$user['id'] !== $id && strtolower((string)($user['recovery_email'] ?? '')) === $email) {
                        throw new InvalidArgumentException('This recovery email is already assigned to another account.');
                    }
                }
            }
            $q = $pdo->prepare('SELECT id, scope, slug, is_system FROM roles WHERE id=? FOR UPDATE');
            $q->execute([$profile['role_id']]); $role = $q->fetch();
            if (!$role) { throw new InvalidArgumentException('Choose a valid role.'); }
            if ($id === 0 && !self::canAssignRoleToNewUser($role)) {
                throw new InvalidArgumentException('Additional Admin accounts cannot be created. Choose another role.');
            }
            $workspace = $role['scope'] === 'all' ? 'admin' : 'cashier';
            $revoke = false;
            if ($id > 0) {
                $target = $users[$id] ?? null;
                if (!$target || !empty($target['deleted_at'])) { throw new InvalidArgumentException('The selected user was not found.'); }
                $q->execute([$target['role_id']]); $currentRole = $q->fetch();
                if ($currentRole && !self::canAssignRoleToNewUser($currentRole)
                    && ($profile['role_id'] !== (int)$target['role_id'] || $profile['is_active'] !== 1)) {
                    throw new InvalidArgumentException('The administrator must retain the Admin role and remain Active.');
                }
                $revoke = (int)$target['is_active'] !== $profile['is_active'] || (int)$target['role_id'] !== $profile['role_id'] || $target['username'] !== $profile['username'];
                $q = $pdo->prepare('UPDATE users SET full_name=?, username=?, role=?, role_id=?, is_active=?, auth_version=auth_version+? WHERE id=?');
                $q->execute([$profile['full_name'], $profile['username'], $workspace, $profile['role_id'], $profile['is_active'], (int)$revoke, $id]);
                if ($revoke) { self::invalidateRecovery($pdo, $id); }
                $savedId = $id;
            } else {
                $q = $pdo->prepare('INSERT INTO users(full_name, username, password_hash, role, role_id, is_active) VALUES(?, ?, ?, ?, ?, ?)');
                $q->execute([$profile['full_name'], $profile['username'], $hash, $workspace, $profile['role_id'], $profile['is_active']]);
                $savedId = (int)$pdo->lastInsertId();
            }
            $cutoff = null;
            if ($hasEmail && ($users[$id]['recovery_email'] ?? null) !== $email) {
                // Saving an address does not claim that its mailbox was verified.
                $pdo->prepare('UPDATE users SET recovery_email=?,recovery_email_verified_at=NULL WHERE id=?')->execute([$email, $id]);
                $pdo->exec('UPDATE password_reset_otps SET is_consumed=1 WHERE is_consumed=0');
                $pdo->exec('UPDATE users SET recovery_invalidated_at=NOW(6)');
                $cutoff = (int)$pdo->query('SELECT UNIX_TIMESTAMP(recovery_invalidated_at)*1000000 FROM users WHERE id='.$id)->fetchColumn();
            }
            return ['id'=>$savedId, 'actor_reauth'=>$id === $actorId && $revoke, 'recovery_cutoff'=>$cutoff] + $profile;
        });
        if ($result['recovery_cutoff'] !== null) {
            try { (new PasswordRecoveryQueue())->invalidatePasswordRequestsBefore($result['recovery_cutoff']); }
            catch (Throwable $exception) { error_log('Administrator recovery email queue cleanup failed: '.get_class($exception)); }
        }
        unset($result['recovery_cutoff']);
        return $result;
    }
    public static function resetPassword(int $actorId, int $targetId, string $currentPassword, string $password, string $confirmation): array
    {
        if ($targetId < 1 || $currentPassword === '' || strlen($currentPassword) > 4096) {
            throw new InvalidArgumentException('Your current password and a valid user are required.');
        }
        return self::mutate($actorId, static function (PDO $pdo, array $users, array $actor) use ($targetId, $currentPassword, $password, $confirmation): array {
            self::confirmPassword($actor, $currentPassword);
            $hash = self::newPassword($password, $confirmation);
            $target = $users[$targetId] ?? null;
            if (!$target || !empty($target['deleted_at'])) { throw new InvalidArgumentException('The selected user was not found.'); }
            if (password_verify($password, $target['password_hash'])) { throw new InvalidArgumentException('Choose a different new password.'); }
            $q = $pdo->prepare('UPDATE users SET password_hash = ?, auth_version = auth_version + 1 WHERE id = ?');
            $q->execute([$hash, $targetId]);
            self::invalidateRecovery($pdo, $targetId);
            return ['id' => $targetId];
        }, $actorId !== $targetId);
    }

    public static function recoveryEmailAdministrator(int $actorId): ?array
    {
        self::requireManager($actorId);
        $administrator = UserAccess::protectedAdministrator();
        return $administrator && (int)$administrator['id'] === $actorId ? array_intersect_key($administrator,
            array_flip(['id', 'recovery_email'])) : null;
    }

    private static function recoveryEmailActor(int $actorId, int $targetId): array
    {
        $actor = self::requireManager($actorId);
        $administrator = UserAccess::protectedAdministrator();
        if (!$administrator || $actorId !== $targetId || $targetId !== (int)$administrator['id']) {
            throw new InvalidArgumentException('Only the protected Administrator can change their recovery email.');
        }
        return $actor;
    }

    private static function recoveryEmailAddress(string $email): string
    {
        $email = strtolower(trim($email));
        if (strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException('Enter a valid recovery email address.');
        }
        return $email;
    }

    private static function confirmPassword(array $actor, string $password): void
    {
        $directory = getenv('APP_ADMIN_CONFIRM_THROTTLE_DIR') ?: APP_ROOT . '/storage/security/admin-confirm';
        $result = (new LoginThrottle($directory))->attempt('admin-confirm:'.$actor['id'], (string)($_SERVER['REMOTE_ADDR'] ?? ''),
            static fn(): array => ['success'=>password_verify($password, $actor['password_hash'])]);
        if (!$result['success']) { throw new InvalidArgumentException(isset($result['message']) ? 'Too many password confirmation attempts. Please try again later.' : 'Your current password is incorrect.'); }
    }

    private static function invalidateRecovery(PDO $pdo, int $id): void
    {
        $pdo->prepare("UPDATE password_reset_otps SET is_consumed=1 WHERE user_id=? AND is_consumed=0")->execute([$id]);
        if (UserAccess::ready()) { $pdo->prepare('UPDATE users SET recovery_invalidated_at=NOW(6) WHERE id=?')->execute([$id]); }
    }

    public static function deleteUser(int $actorId, int $targetId, string $currentPassword): void
    {
        self::requireRoleSchema();
        if ($actorId === $targetId) { throw new InvalidArgumentException('You cannot delete your own account.'); }
        self::mutate($actorId, static function (PDO $pdo, array $users, array $actor) use ($targetId, $currentPassword): array {
            self::confirmPassword($actor, $currentPassword);
            $target = $users[$targetId] ?? null;
            if (!$target || !empty($target['deleted_at'])) { throw new InvalidArgumentException('The selected user was not found.'); }
            $q = $pdo->prepare('SELECT slug, is_system FROM roles WHERE id=? FOR UPDATE');
            $q->execute([$target['role_id']]); $role = $q->fetch();
            if ($role && !self::canAssignRoleToNewUser($role)) {
                throw new InvalidArgumentException('The protected Administrator account cannot be deleted.');
            }
            $pdo->prepare('UPDATE users SET deleted_at=NOW(), role_id=NULL, is_active=0, auth_version=auth_version+1 WHERE id=?')->execute([$targetId]);
            self::invalidateRecovery($pdo, $targetId);
            return [];
        });
    }

    public static function changePassword(int $actorId, string $currentPassword, string $password, string $confirmation): void
    {
        self::resetPassword($actorId, $actorId, $currentPassword, $password, $confirmation);
    }
}
