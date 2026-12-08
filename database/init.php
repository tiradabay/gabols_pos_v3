<?php
declare(strict_types=1);
// Fresh install only. Never reset an existing database or create default accounts.
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
define('GABOLS_INSTALL_EMPTY_ONLY', true);
require __DIR__ . '/migrate.php';
