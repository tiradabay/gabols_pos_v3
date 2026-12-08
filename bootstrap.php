<?php

declare(strict_types=1);

require_once __DIR__ . '/app/Helpers/HttpErrorHandling.php';
require_once __DIR__ . '/app/Services/SessionSecurity.php';
SessionSecurity::start();

date_default_timezone_set('Asia/Manila');

$appConfig = require __DIR__ . '/config/app.php';
$dbConfig = require __DIR__ . '/config/database.php';

define('APP_ROOT', __DIR__);
define('APP_NAME', $appConfig['app_name']);
define('APP_TIMEZONE', $appConfig['timezone']);
define('APP_CURRENCY', $appConfig['currency']);
define('APP_BASE_URL', $appConfig['base_url']);

function app_url(string $path = ''): string
{
    return DeploymentUrl::to(APP_BASE_URL, $path);
}

function e(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

function get_database_config(): array
{
    return require __DIR__ . '/config/database.php';
}

function get_db_connection(): PDO
{
    static $pdo = null;

    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $config = get_database_config();

    $dsn = 'mysql:host=' . $config['host']
        . ';port=' . $config['port']
        . ';dbname=' . $config['database']
        . ';charset=' . $config['charset'];

    $connection = new PDO(
        $dsn,
        $config['username'],
        $config['password'],
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            (class_exists(\Pdo\Mysql::class) ? \Pdo\Mysql::ATTR_INIT_COMMAND : PDO::MYSQL_ATTR_INIT_COMMAND)
                => 'SET NAMES ' . $config['charset'],
        ]
    );

    // Manila is UTC+08:00. A numeric offset also works without host timezone tables.
    // Set this before caching/using the connection so TIMESTAMP reads, NOW() and
    // CURRENT_TIMESTAMP share PHP's business timezone without rewriting stored rows.
    $connection->exec("SET SESSION time_zone = '+08:00'");
    $pdo = $connection;

    return $pdo;
}

function redirect(string $path): void
{
    header('Location: ' . app_url($path));
    exit;
}

function generate_csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf_token'];
}

function validate_csrf_token(string $token): void
{
    if (empty($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $token)) {
        throw new InvalidArgumentException('Invalid security token. Please try again.');
    }
}
