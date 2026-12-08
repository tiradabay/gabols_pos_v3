<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('GABOLS_MIGRATION_LIBRARY_ONLY', true);
require __DIR__ . '/migrate.php';
$pdo = get_db_connection();
if ($pdo->query('SELECT DATABASE()')->fetchColumn() !== 'gabols_pos_v2') { throw new RuntimeException('Wrong database.'); }
$id = '009_configurable_tax';
$mode = $argv[1] ?? '--check';
if (!in_array($mode, ['--check', '--apply'], true)) { throw new InvalidArgumentException('Use --check or --apply.'); }
if ((int)$pdo->query("SELECT GET_LOCK('gabols_pos_v2_tax_migration', 10)")->fetchColumn() !== 1) { throw new RuntimeException('Another tax migration is running.'); }
try {
    $columns = $pdo->query('SHOW COLUMNS FROM cashier_orders')->fetchAll(PDO::FETCH_UNIQUE);
    if (phase2MigrationApplied($pdo, $id)) {
        if (!isset($columns['tax_rate']) || strtolower($columns['tax_rate']['Type']) !== 'decimal(5,2) unsigned' || $columns['tax_rate']['Null'] !== 'NO') { throw new RuntimeException('Incomplete tax snapshot schema.'); }
        echo "Already applied: $id\n"; exit;
    }
    if (isset($columns['tax_rate'])) { throw new RuntimeException('Unregistered partial tax schema. Review the backup before retrying.'); }
    if (!phase2MigrationApplied($pdo, '007_cash_checkout_tax')) { throw new RuntimeException('Migration 007 is required.'); }
    if ((int)$pdo->query('SELECT COUNT(*) FROM cashier_orders WHERE total <> subtotal + tax_amount OR (tax_amount <> 0 AND tax_amount <> ROUND(subtotal * 0.12,2))')->fetchColumn() !== 0) { throw new RuntimeException('Legacy saved totals require review; no schema changed.'); }
    if ($mode === '--check') { echo "Ready to apply: $id\n"; exit; }
    $snapshot = static function(PDO $p): array {
        $out = [];
        foreach ($p->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table) {
            if ($table === 'schema_migrations') { continue; }
            $rows = $p->query('SELECT * FROM '.chr(96).$table.chr(96))->fetchAll();
            if ($table === 'cashier_orders') { foreach ($rows as &$row) { unset($row['tax_rate']); } unset($row); }
            $out[$table] = hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR));
        }
        return $out;
    };
    $before = $snapshot($pdo);
    $directory = APP_ROOT . '/storage/backups/database';
    if (!is_dir($directory)) { mkdir($directory, 0700, true); }
    if (!str_contains((string)file_get_contents(APP_ROOT.'/storage/.htaccess'), 'Require all denied')) { throw new RuntimeException('Backups must be private.'); }
    $backup = phase3WriteFullDatabaseBackup($pdo, $directory, 'gabols_pos_v2', $id);
    echo 'Verified full database backup: '.$backup['path'].PHP_EOL;
    phase2RunMigration($pdo, $id, __DIR__.'/migrations/'.$id.'.sql');
    $preserved = $snapshot($pdo) === $before;
    file_put_contents($directory.'/audit-'.$id.'.json', json_encode(['backup'=>$backup, 'all_existing_business_columns_preserved'=>$preserved], JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));
    if (!$preserved) { throw new RuntimeException('Business rows changed during migration. Review backup; no automatic data restoration attempted.'); }
    echo "Applied: $id; all existing business columns and timestamps preserved.\n";
} finally { $pdo->query("SELECT RELEASE_LOCK('gabols_pos_v2_tax_migration')"); }
