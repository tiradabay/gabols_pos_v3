<?php

declare(strict_types=1);

// Development and maintenance scripts must never execute through the web server.
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}


// Legacy helper tests retain their bootstrap; normal migrations do not start app sessions.
if (defined('GABOLS_MIGRATION_LIBRARY_ONLY') && GABOLS_MIGRATION_LIBRARY_ONLY === true) {
    require_once __DIR__ . '/../bootstrap.php';
}

function phase2WriteSchemaBackup(PDO $pdo, string $backupDirectory, string $migrationId): string
{
    $backup = [
        '-- Schema-only backup created before applying ' . $migrationId,
        '-- No table rows or business records are included.',
    ];
    foreach ($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table) {
        $quotedTable = '`' . str_replace('`', '``', (string) $table) . '`';
        $createStatement = $pdo->query('SHOW CREATE TABLE ' . $quotedTable)->fetch(PDO::FETCH_NUM);
        if (!$createStatement || !isset($createStatement[1])) {
            throw new RuntimeException('Unable to back up the structure for table ' . $table . '.');
        }
        $backup[] = $createStatement[1] . ';';
    }

    $backupPath = $backupDirectory . '/schema-before-' . $migrationId . '-' . date('Ymd-His') . '-' . bin2hex(random_bytes(3)) . '.sql';
    if (file_put_contents($backupPath, implode(PHP_EOL . PHP_EOL, $backup) . PHP_EOL, LOCK_EX) === false) {
        throw new RuntimeException('Unable to write the database schema backup.');
    }

    return $backupPath;
}

function phase2WriteDataBackup(PDO $pdo, string $backupDirectory, string $migrationId, array $tableNames): string
{
    $existingTables = array_map('strtolower', $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN));
    $backup = [
        '-- Data backup created before applying ' . $migrationId,
        '-- Contains only rows from: ' . implode(', ', $tableNames),
        '-- Review the schema backup before using these INSERT statements for recovery.',
    ];

    foreach ($tableNames as $table) {
        if (!in_array(strtolower($table), $existingTables, true)) {
            throw new RuntimeException('Unable to back up data; required table ' . $table . ' does not exist.');
        }
        $quotedTable = '`' . str_replace('`', '``', $table) . '`';
        $rows = $pdo->query('SELECT * FROM ' . $quotedTable)->fetchAll(PDO::FETCH_ASSOC);
        if (!$rows) {
            $backup[] = '-- No rows in ' . $table . '.';
            continue;
        }

        $columns = array_keys($rows[0]);
        $quotedColumns = implode(', ', array_map(
            static fn (string $column): string => '`' . str_replace('`', '``', $column) . '`',
            $columns
        ));
        foreach ($rows as $row) {
            $values = [];
            foreach ($columns as $column) {
                $values[] = $row[$column] === null ? 'NULL' : $pdo->quote((string) $row[$column]);
            }
            $backup[] = 'INSERT INTO ' . $quotedTable . ' (' . $quotedColumns . ') VALUES (' . implode(', ', $values) . ');';
        }
    }

    $backupPath = $backupDirectory . '/data-before-' . $migrationId . '-' . date('Ymd-His') . '-' . bin2hex(random_bytes(3)) . '.sql';
    if (file_put_contents($backupPath, implode(PHP_EOL, $backup) . PHP_EOL, LOCK_EX) === false) {
        throw new RuntimeException('Unable to write the affected-table data backup.');
    }

    return $backupPath;
}

function phase3WriteFullDatabaseBackup(
    PDO $pdo,
    string $backupDirectory,
    string $database,
    string $migrationId = '004_cashier_pending_orders'
): array
{
    $objects = $pdo->query('SHOW FULL TABLES')->fetchAll(PDO::FETCH_NUM);
    $tables = [];
    foreach ($objects as $object) {
        if (strtoupper((string) ($object[1] ?? '')) !== 'BASE TABLE') {
            throw new RuntimeException('The full SQL backup does not support database views; no migration was applied.');
        }
        $tables[] = (string) $object[0];
    }

    foreach ([
        'SELECT COUNT(*) FROM INFORMATION_SCHEMA.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE()',
        'SELECT COUNT(*) FROM INFORMATION_SCHEMA.ROUTINES WHERE ROUTINE_SCHEMA = DATABASE()',
        'SELECT COUNT(*) FROM INFORMATION_SCHEMA.EVENTS WHERE EVENT_SCHEMA = DATABASE()',
    ] as $query) {
        if ((int) $pdo->query($query)->fetchColumn() !== 0) {
            throw new RuntimeException('The full SQL backup requires manual handling of triggers, routines, or events; no migration was applied.');
        }
    }

    $backupPath = $backupDirectory . '/full-before-' . $migrationId . '-' . date('Ymd-His') . '-' . bin2hex(random_bytes(3)) . '.sql';
    $backupFile = fopen($backupPath, 'xb');
    if ($backupFile === false) {
        throw new RuntimeException('Unable to create the full database SQL backup.');
    }

    $write = static function ($file, string $contents): void {
        $length = strlen($contents);
        $written = 0;
        while ($written < $length) {
            $result = fwrite($file, substr($contents, $written));
            if ($result === false || $result === 0) {
                throw new RuntimeException('Unable to write the full database SQL backup.');
            }
            $written += $result;
        }
    };

    $rowCounts = [];
    $transactionStarted = false;
    try {
        $pdo->beginTransaction();
        $transactionStarted = true;
        $write($backupFile, '-- Full database backup before ' . $migrationId . PHP_EOL);
        $write($backupFile, 'CREATE DATABASE IF NOT EXISTS `' . str_replace('`', '``', $database) . '`;' . PHP_EOL);
        $write($backupFile, 'USE `' . str_replace('`', '``', $database) . '`;' . PHP_EOL);
        $write($backupFile, 'SET FOREIGN_KEY_CHECKS=0;' . PHP_EOL . PHP_EOL);

        foreach ($tables as $table) {
            $quotedTable = '`' . str_replace('`', '``', $table) . '`';
            $create = $pdo->query('SHOW CREATE TABLE ' . $quotedTable)->fetch(PDO::FETCH_NUM);
            if (!$create || !isset($create[1])) {
                throw new RuntimeException('Unable to back up the structure for table ' . $table . '.');
            }
            $write($backupFile, $create[1] . ';' . PHP_EOL . PHP_EOL);

            $rows = $pdo->query('SELECT * FROM ' . $quotedTable);
            $columns = [];
            $count = 0;
            while (($row = $rows->fetch(PDO::FETCH_ASSOC)) !== false) {
                if ($columns === []) {
                    $columns = array_keys($row);
                }
                $quotedColumns = implode(', ', array_map(
                    static fn (string $column): string => '`' . str_replace('`', '``', $column) . '`',
                    $columns
                ));
                $values = [];
                foreach ($row as $value) {
                    if ($value === null) {
                        $values[] = 'NULL';
                    } else {
                        $quotedValue = $pdo->quote((string) $value);
                        if ($quotedValue === false) {
                            throw new RuntimeException('Unable to encode a value from table ' . $table . ' in the SQL backup.');
                        }
                        $values[] = $quotedValue;
                    }
                }
                $write($backupFile, 'INSERT INTO ' . $quotedTable . ' (' . $quotedColumns . ') VALUES (' . implode(', ', $values) . ');' . PHP_EOL);
                $count++;
            }
            $rowCounts[$table] = $count;
            $write($backupFile, PHP_EOL);
        }

        $write($backupFile, 'SET FOREIGN_KEY_CHECKS=1;' . PHP_EOL);
        if (!fflush($backupFile)) {
            throw new RuntimeException('The full database SQL backup could not be verified.');
        }
        $pdo->commit();
        $transactionStarted = false;
    } catch (Throwable $exception) {
        if ($transactionStarted && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        fclose($backupFile);
        if (is_file($backupPath) && !unlink($backupPath)) {
            error_log('Unable to remove incomplete database backup ' . $backupPath);
        }
        throw $exception;
    }
    fclose($backupFile);
    clearstatcache(true, $backupPath);
    $backupBytes = filesize($backupPath);
    if ($backupBytes === false || $backupBytes < 1) {
        if (!unlink($backupPath)) {
            error_log('Unable to remove unverifiable database backup ' . $backupPath);
        }
        throw new RuntimeException('The full database SQL backup could not be verified.');
    }
    $backupFile = fopen($backupPath, 'rb');
    if ($backupFile === false) {
        throw new RuntimeException('The full database SQL backup could not be reopened for verification.');
    }
    $header = fread($backupFile, 4096);
    if (fseek($backupFile, max(0, $backupBytes - 256)) !== 0) {
        fclose($backupFile);
        throw new RuntimeException('The full database SQL backup could not be verified.');
    }
    $footer = stream_get_contents($backupFile);
    fclose($backupFile);
    if ($header === false || $footer === false
        || !str_contains($header, '-- Full database backup before ' . $migrationId)
        || !str_contains($header, 'USE `' . str_replace('`', '``', $database) . '`;')
        || !str_contains($header, 'SET FOREIGN_KEY_CHECKS=0;')
        || !str_contains($footer, 'SET FOREIGN_KEY_CHECKS=1;')
    ) {
        if (!unlink($backupPath)) {
            error_log('Unable to remove unverifiable database backup ' . $backupPath);
        }
        throw new RuntimeException('The full database SQL backup is incomplete; no migration was applied.');
    }

    return [
        'path' => $backupPath,
        'tables' => count($tables),
        'rows' => array_sum($rowCounts),
        'row_counts' => $rowCounts,
        'bytes' => $backupBytes,
    ];
}

function phase2MigrationApplied(PDO $pdo, string $migrationId): bool
{
    $check = $pdo->prepare(
        'SELECT 1 FROM schema_migrations WHERE migration_id = :migration_id LIMIT 1'
    );
    $check->execute(['migration_id' => $migrationId]);

    return (bool) $check->fetchColumn();
}

function phase2RunMigration(PDO $pdo, string $migrationId, string $migrationPath): void
{
    $migrationSql = file_get_contents($migrationPath);
    if ($migrationSql === false) {
        throw new RuntimeException('Unable to read migration ' . $migrationId . '.');
    }
    $statements = preg_split('/;\s*(?:\r?\n|$)/', trim($migrationSql));
    if ($statements === false) {
        throw new RuntimeException('Unable to parse migration ' . $migrationId . '.');
    }
    foreach ($statements as $statement) {
        if (trim($statement) !== '') {
            $pdo->exec($statement);
        }
    }

    $record = $pdo->prepare('INSERT INTO schema_migrations (migration_id) VALUES (:migration_id)');
    $record->execute(['migration_id' => $migrationId]);
}

// Allows isolated tests to load backup helpers without executing any migration.
if (defined('GABOLS_MIGRATION_LIBRARY_ONLY') && GABOLS_MIGRATION_LIBRARY_ONLY === true) {
    return;
}

// General CLI path: one approved registry, explicit maintenance credentials only.
require_once __DIR__ . '/MigrationRunner.php';
try {
    exit(MigrationRunner::command(array_slice($argv ?? [], 1), dirname(__DIR__), defined('GABOLS_INSTALL_EMPTY_ONLY')));
} catch (Throwable $exception) {
    $message = $exception instanceof PDOException
        ? 'Database operation failed (SQLSTATE ' . $exception->getCode() . '). Review the protected backup; no credentials were printed.'
        : ($exception instanceof RuntimeException ? $exception->getMessage() : 'Migration tooling failed: ' . get_class($exception) . ' at ' . basename($exception->getFile()) . ':' . $exception->getLine());
    fwrite(STDERR, 'Migration stopped: ' . $message . PHP_EOL);
    exit(1);
}
