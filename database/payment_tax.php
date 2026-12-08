<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('GABOLS_MIGRATION_LIBRARY_ONLY', true);
require __DIR__ . '/migrate.php';
$pdo = get_db_connection();
if ($pdo->query('SELECT DATABASE()')->fetchColumn() !== 'gabols_pos_v2') {
    throw new RuntimeException('Payment tax migration is restricted to gabols_pos_v2.');
}
$id = '007_cash_checkout_tax';
if (phase2MigrationApplied($pdo, $id)) { echo "Already applied: $id\n"; exit; }
$app = require APP_ROOT . '/config/app.php';
if (($app['cash_checkout_enabled'] ?? false) !== false) {
    throw new RuntimeException('Disable Cash checkout during the tax schema change.');
}
$backup = phase3WriteFullDatabaseBackup($pdo, APP_ROOT . '/storage/backups/database', 'gabols_pos_v2', $id);
echo 'Backup: ' . $backup['path'] . PHP_EOL;
phase2RunMigration($pdo, $id, __DIR__ . '/migrations/' . $id . '.sql');
echo 'Applied: ' . $id . PHP_EOL;
