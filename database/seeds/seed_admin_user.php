<?php

declare(strict_types=1);

// Development and maintenance scripts must never execute through the web server.
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

/** Create the first Admin only. Existing accounts are never updated. */
function provisionInitialAdmin(PDO $pdo, array $input): bool
{
    if ($pdo->inTransaction()) {
        throw new LogicException('Initial Admin provisioning needs its own transaction.');
    }

    $pdo->beginTransaction();
    try {
        // Match user-management lock order and serialize first-time provisioning.
        $managedRoles = $pdo->query("SHOW COLUMNS FROM users LIKE 'role_id'")->fetch(PDO::FETCH_ASSOC) !== false;
        $users = $pdo->query($managedRoles
            ? 'SELECT u.id, u.is_active, u.deleted_at, u.password_hash, r.permissions, r.scope FROM users u LEFT JOIN roles r ON r.id=u.role_id ORDER BY u.id FOR UPDATE'
            : 'SELECT id, role FROM users ORDER BY id FOR UPDATE')->fetchAll(PDO::FETCH_ASSOC);
        foreach ($users as $user) {
            $manager = $managedRoles
                ? (int)$user['is_active'] === 1 && empty($user['deleted_at']) && in_array('user_management', json_decode((string)$user['permissions'], true) ?: [], true) && password_get_info($user['password_hash'])['algoName'] !== 'unknown'
                : $user['role'] === 'admin'; // Compatibility before the role migration only.
            if ($manager) {
                $pdo->commit();
                return false;
            }
        }

        $username = $input['INITIAL_ADMIN_USERNAME'] ?? null;
        $password = $input['INITIAL_ADMIN_PASSWORD'] ?? null;
        $name = $input['INITIAL_ADMIN_FULL_NAME'] ?? 'Administrator';
        if (!is_string($username) || !is_string($password) || $username === '' || $password === '') {
            throw new InvalidArgumentException('No Admin exists. Set INITIAL_ADMIN_USERNAME and INITIAL_ADMIN_PASSWORD in the CLI environment, then rerun. No account was created.');
        }
        $username = trim($username);
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._@-]{2,79}$/D', $username)) {
            throw new InvalidArgumentException('INITIAL_ADMIN_USERNAME must contain 3 to 80 supported username characters.');
        }
        // Same length/control-character policy as the existing Security Settings UI.
        if (mb_strlen($password) < 12 || strlen($password) > 72 || trim($password) === '' || preg_match('/[\x00-\x1F\x7F]/', $password)) {
            throw new InvalidArgumentException('INITIAL_ADMIN_PASSWORD must have at least 12 characters, at most 72 bytes, and no control characters.');
        }
        if (!is_string($name) || trim($name) === '' || mb_strlen(trim($name)) > 150 || preg_match('/[\x00-\x1F\x7F]/', $name)) {
            throw new InvalidArgumentException('INITIAL_ADMIN_FULL_NAME must contain 1 to 150 characters without control characters.');
        }
        $roleId = null;
        $workspace = 'admin';
        if ($managedRoles) {
            foreach ($pdo->query('SELECT id, permissions, scope FROM roles ORDER BY id FOR UPDATE')->fetchAll(PDO::FETCH_ASSOC) as $role) {
                if (in_array('user_management', json_decode($role['permissions'], true) ?: [], true)) {
                    $roleId = (int)$role['id']; $workspace = $role['scope'] === 'all' ? 'admin' : 'cashier'; break;
                }
            }
            if ($roleId === null) { throw new InvalidArgumentException('A database role with User Management permission is required before provisioning.'); }
        }
        $statement = $pdo->prepare($managedRoles
            ? "INSERT INTO users(full_name, username, password_hash, role, role_id, is_active) VALUES(:full_name, :username, :password_hash, :workspace, :role_id, 1)"
            : "INSERT INTO users(full_name, username, password_hash, role, is_active) VALUES(:full_name, :username, :password_hash, 'admin', 1)");
        $parameters = [
            'full_name' => trim($name),
            'username' => $username,
            'password_hash' => password_hash($password, PASSWORD_DEFAULT),
        ];
        if ($managedRoles) { $parameters['role_id'] = $roleId; $parameters['workspace'] = $workspace; }
        $statement->execute($parameters);
        $pdo->commit();
        return true;
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

// Isolated CLI tests load the same implementation without dispatching the seed.
if (defined('GABOLS_ADMIN_SEED_LIBRARY_ONLY') && GABOLS_ADMIN_SEED_LIBRARY_ONLY === true) {
    return;
}

require_once __DIR__ . '/../../bootstrap.php';

try {
    $input = [];
    foreach (['INITIAL_ADMIN_USERNAME', 'INITIAL_ADMIN_PASSWORD', 'INITIAL_ADMIN_FULL_NAME'] as $key) {
        $value = getenv($key);
        if ($value !== false) {
            $input[$key] = $value;
        }
    }
    $created = provisionInitialAdmin(get_db_connection(), $input);
    echo $created ? 'Initial Admin created. Create Cashier accounts through User Management.' . PHP_EOL
        : 'An Admin already exists. All existing accounts were left unchanged.' . PHP_EOL;
} catch (InvalidArgumentException $exception) {
    fwrite(STDERR, $exception->getMessage() . PHP_EOL);
    exit(1);
} catch (Throwable $exception) {
    // Never print connection details, SQL parameters, password hashes, or secrets.
    fwrite(STDERR, 'Initial Admin provisioning failed. No account changes were committed; check database setup and username availability.' . PHP_EOL);
    exit(1);
}
