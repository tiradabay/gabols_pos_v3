<?php

declare(strict_types=1);

class User
{
    public static function findByUsername(string $username): ?array
    {
        try {
            $pdo = get_db_connection();
            $stmt = $pdo->prepare('SELECT * FROM users WHERE username = :username LIMIT 1');
            $stmt->execute(['username' => $username]);
            $user = $stmt->fetch();

            return $user ?: null;
        } catch (Throwable $exception) {
            error_log('User lookup failed: ' . $exception->getMessage());
            return null;
        }
    }

    public static function findById(int $id): ?array
    {
        try {
            $pdo = get_db_connection();
            $stmt = $pdo->prepare('SELECT * FROM users WHERE id = :id LIMIT 1');
            $stmt->execute(['id' => $id]);
            $user = $stmt->fetch();

            return $user ?: null;
        } catch (Throwable $exception) {
            error_log('User lookup by id failed: ' . $exception->getMessage());
            return null;
        }
    }
}
