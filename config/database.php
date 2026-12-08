<?php

// Local XAMPP secrets stay outside public/ and are excluded from version control.
// Explicit process environment values take precedence for CLI maintenance/hosting.
$localPath = __DIR__ . '/database.local.php';
$local = is_file($localPath) ? require $localPath : [];
if (!is_array($local)) {
    throw new RuntimeException('Invalid local database configuration.');
}
$password = getenv('DB_PASSWORD');

return [
    'host' => getenv('DB_HOST') ?: ($local['host'] ?? '127.0.0.1'),
    'port' => getenv('DB_PORT') ?: ($local['port'] ?? '3306'),
    'database' => getenv('DB_DATABASE') ?: ($local['database'] ?? 'gabols_pos_v2'),
    'username' => getenv('DB_USERNAME') ?: ($local['username'] ?? 'gabols_pos_app'),
    'password' => $password !== false ? $password : ($local['password'] ?? ''),
    'charset' => 'utf8mb4',
];
