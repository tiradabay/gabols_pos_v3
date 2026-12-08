<?php

declare(strict_types=1);

require_once __DIR__ . '/LoginThrottle.php';

class AuthenticationService
{
    public function login(string $username, string $password): array
    {
        $username = sanitize_input($username);
        $password = (string) $password;

        try {
            // Match the actual users.username collation, including case/accent-equivalent aliases.
            // This computes a key without looking up an account or exposing whether it exists.
            $keyQuery = get_db_connection()->prepare('SELECT HEX(WEIGHT_STRING(CONVERT(? USING utf8mb4) COLLATE utf8mb4_unicode_ci))');
            $keyQuery->execute([$username]);
            $identifier = (string)$keyQuery->fetchColumn();
            $result = (new LoginThrottle())->attempt($identifier, (string)($_SERVER['REMOTE_ADDR'] ?? ''),
                static function () use ($username, $password): array {
                    $user = User::findByUsername($username);
                    // Missing and inactive accounts take the same password-verification path and message.
                    $hash = $user['password_hash'] ?? '$2y$10$1Qt2tRV3QVjZteCDSqYtKO3GTinGDCMyOKFxcolrqYOsqPErCVVfK';
                    $verified = password_verify($password, $hash);
                    if (!$user || !$verified || !empty($user['deleted_at']) || (int)$user['is_active'] !== 1 || $username === '' || $password === '') {
                        return ['success'=>false, 'message'=>'Invalid username or password.'];
                    }
                    return ['success'=>true, 'user'=>$user];
                });
        } catch (Throwable $exception) {
            // Never bypass throttling on storage errors; do not log submitted identifiers or credentials.
            error_log('Login protection unavailable: ' . get_class($exception));
            return ['success'=>false, 'message'=>'Login is temporarily unavailable. Please try again.'];
        }
        if (!$result['success']) { return $result; }
        $user = $result['user'];

        try {
            SessionSecurity::establish($user);
        } catch (Throwable $exception) {
            error_log('Secure login session failed: ' . get_class($exception));
            SessionSecurity::invalidate(); SessionSecurity::start();
            return ['success'=>false, 'message'=>'Login is temporarily unavailable. Please try again.'];
        }

        try {
            $pdo = get_db_connection();
            // Login is tracked in last_login_at; it does not modify the profile.
            // Explicitly preserve updated_at to suppress its ON UPDATE behavior.
            $stmt = $pdo->prepare('UPDATE users SET last_login_at = NOW(), updated_at = updated_at WHERE id = :id');
            $stmt->execute(['id' => $user['id']]);
        } catch (Throwable $exception) {
            error_log('Failed to update login timestamp: ' . $exception->getMessage());
        }

        return ['success' => true, 'user' => $user];
    }

    public function logout(): void
    {
        SessionSecurity::invalidate();
        // A fresh anonymous session preserves the existing logout flash message.
        SessionSecurity::start();
    }
}
