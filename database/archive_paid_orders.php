<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require_once __DIR__ . '/../bootstrap.php';
require_once APP_ROOT . '/app/Services/PaidOrderArchiveService.php';
$pdo = get_db_connection();
$database = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
if ($database !== 'gabols_pos_v2' && (!preg_match('/^gabols_m7_test_[a-f0-9]{24}$/D', $database) || $database !== (string)getenv('GABOLS_M7_DATABASE'))) {
    throw new RuntimeException('Archive maintenance is restricted to this project database.');
}
echo 'Paid orders archived: ' . PaidOrderArchiveService::maintain($pdo) . PHP_EOL;
