<?php
declare(strict_types=1);

// Development and maintenance scripts must never execute through the web server.
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}


const PHASE4A_006_ID = '006_phase4a_payment_state_hardening';

function phase4a006Require(bool $condition, string $message): void
{
    if (!$condition) { throw new RuntimeException($message); }
}

function phase4a006Plan(): array
{
    $path = __DIR__ . '/migrations/' . PHASE4A_006_ID . '.sql';
    $sql = file_get_contents($path);
    phase4a006Require(is_string($sql), 'Cannot read migration 006.');
    $statements = array_values(array_filter(array_map('trim', explode(';', preg_replace('/^--.*$/m', '', $sql)))));
    phase4a006Require(count($statements) === 2
        && str_starts_with($statements[0], 'ALTER TABLE cashier_payments')
        && preg_match('/ADD CONSTRAINT chk_cashier_payments_order_state_v2 CHECK \((.*)\)\s*$/s', $statements[0], $match) === 1
        && preg_match('/^ALTER TABLE cashier_payments\s+DROP CONSTRAINT chk_cashier_payments_order_state$/', $statements[1]) === 1,
        'Unexpected migration 006 structure; review required.');
    return ['path' => $path, 'sha256' => hash('sha256', $sql), 'statements' => $statements, 'expression' => $match[1]];
}

function phase4a006Schema(PDO $pdo): array
{
    $checks = $pdo->query("SELECT CONSTRAINT_NAME,CHECK_CLAUSE FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='cashier_payments' ORDER BY CONSTRAINT_NAME")->fetchAll(PDO::FETCH_KEY_PAIR);
    $indexes = $pdo->query('SHOW INDEX FROM cashier_payments')->fetchAll(PDO::FETCH_ASSOC);
    foreach ($indexes as &$row) { unset($row['Cardinality']); } unset($row);
    $foreign = $pdo->query("SELECT CONSTRAINT_NAME,COLUMN_NAME,REFERENCED_TABLE_NAME,REFERENCED_COLUMN_NAME,ORDINAL_POSITION FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='cashier_payments' AND REFERENCED_TABLE_NAME IS NOT NULL ORDER BY CONSTRAINT_NAME,ORDINAL_POSITION")->fetchAll(PDO::FETCH_ASSOC);
    $columns = $pdo->query('SHOW FULL COLUMNS FROM cashier_payments')->fetchAll(PDO::FETCH_ASSOC);
    return ['checks' => $checks, 'indexes' => $indexes, 'foreign_keys' => $foreign, 'columns' => $columns];
}

function phase4a006Snapshot(PDO $pdo): array
{
    phase4a006Require(!$pdo->inTransaction(), 'Snapshot needs its own transaction.');
    $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $pdo->exec('SET TRANSACTION READ ONLY');
    $pdo->beginTransaction();
    try {
        $result = [];
        foreach ($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table) {
            $quoted = '`' . str_replace('`', '``', $table) . '`';
            // The one intentional registry row is checked separately.
            $where = $table === 'schema_migrations' ? " WHERE migration_id <> '" . PHASE4A_006_ID . "'" : '';
            $rows = $pdo->query('SELECT * FROM ' . $quoted . $where)->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as &$row) { ksort($row); } unset($row);
            usort($rows, static fn ($a, $b) => strcmp(json_encode($a, JSON_THROW_ON_ERROR), json_encode($b, JSON_THROW_ON_ERROR)));
            $result[$table] = [
                'rows' => count($rows),
                'data_sha256' => hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR)),
                'schema_sha256' => hash('sha256', $pdo->query('SHOW CREATE TABLE ' . $quoted)->fetch(PDO::FETCH_NUM)[1]),
            ];
        }
        return $result;
    } finally { $pdo->rollBack(); }
}

function phase4a006Integrity(PDO $pdo): array
{
    $queries = [
        'invalid_new_states' => 'SELECT COUNT(*) FROM cashier_payments WHERE (' . phase4a006Plan()['expression'] . ') <> 1',
        'duplicate_successes' => "SELECT COUNT(*) FROM (SELECT order_id FROM cashier_payments WHERE status='Successful' GROUP BY order_id HAVING COUNT(*)>1) d",
        'duplicate_pending' => "SELECT COUNT(*) FROM (SELECT order_id FROM cashier_payments WHERE status='PendingVerification' GROUP BY order_id HAVING COUNT(*)>1) d",
        'payment_order_mismatches' => "SELECT COUNT(*) FROM cashier_payments p LEFT JOIN cashier_orders o ON o.id=p.order_id WHERE o.id IS NULL OR p.cashier_id<>o.cashier_id OR (p.status<>'Rejected' AND p.amount<>o.total) OR (p.status='Successful' AND o.status<>'Paid') OR (p.status='PendingVerification' AND o.status<>'Pending')",
        'paid_orders_without_one_payment' => "SELECT COUNT(*) FROM cashier_orders o WHERE o.status='Paid' AND (SELECT COUNT(*) FROM cashier_payments p WHERE p.order_id=o.id AND p.status='Successful')<>1",
        'paid_orders_without_claim' => "SELECT COUNT(*) FROM cashier_orders o WHERE o.status='Paid' AND NOT EXISTS (SELECT 1 FROM inventory_deduction_claims c WHERE c.order_reference=o.order_reference)",
        'paid_orders_without_movements' => "SELECT COUNT(*) FROM cashier_orders o WHERE o.status='Paid' AND NOT EXISTS (SELECT 1 FROM ingredient_movements m WHERE m.order_reference=o.order_reference AND m.movement_type='sale')",
        'negative_stock' => 'SELECT COUNT(*) FROM ingredients WHERE current_quantity<0',
    ];
    $counts = [];
    foreach ($queries as $name => $sql) { $counts[$name] = (int)$pdo->query($sql)->fetchColumn(); }
    return $counts;
}

function phase4a006Preflight(PDO $pdo, string $expectedDatabase = 'gabols_pos_v2'): array
{
    $database = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
    phase4a006Require($database === $expectedDatabase, 'Unexpected target database.');
    $version = (string)$pdo->query('SELECT VERSION()')->fetchColumn();
    phase4a006Require(str_starts_with($version, '10.4.32-MariaDB'), 'Only the tested MariaDB 10.4.32 is approved by this runner.');
    phase4a006Require((int)$pdo->query('SELECT @@session.check_constraint_checks')->fetchColumn() === 1
        && (int)$pdo->query('SELECT @@session.foreign_key_checks')->fetchColumn() === 1, 'Constraint enforcement must be enabled.');
    $migrations = $pdo->query('SELECT migration_id FROM schema_migrations ORDER BY migration_id')->fetchAll(PDO::FETCH_COLUMN);
    foreach (['002_phase2_products_inventory','003_inventory_deductions','004_cashier_pending_orders','005_phase4a_payments'] as $id) {
        phase4a006Require(in_array($id, $migrations, true), 'Required predecessor missing: ' . $id);
    }
    foreach ($migrations as $id) {
        phase4a006Require(strcmp($id, PHASE4A_006_ID) <= 0, 'Later/unknown migration registered; review ordering.');
    }
    $schema = phase4a006Schema($pdo);
    $old = isset($schema['checks']['chk_cashier_payments_order_state']);
    $new = isset($schema['checks']['chk_cashier_payments_order_state_v2']);
    $registered = in_array(PHASE4A_006_ID, $migrations, true);
    phase4a006Require((!$registered && $old && !$new) || ($registered && !$old && $new), 'Partial or inconsistent 006 schema/registry; manual recovery review required.');
    foreach (['chk_cashier_payments_amount','chk_cashier_payments_method_fields'] as $name) {
        phase4a006Require(isset($schema['checks'][$name]), 'Missing payment check ' . $name);
    }
    $unique = [];
    foreach ($schema['indexes'] as $index) {
        if ((int)$index['Non_unique'] === 0) { $unique[$index['Key_name']][] = $index['Column_name']; }
    }
    foreach (['request_token','gcash_reference','active_order_id','successful_order_id'] as $column) {
        $key = ['request_token'=>'request_token','gcash_reference'=>'gcash_reference','active_order_id'=>'active_order','successful_order_id'=>'successful_order'][$column];
        phase4a006Require(($unique['uq_cashier_payments_'.$key] ?? []) === [$column], 'Missing/changed unique index for ' . $column);
    }
    $fks = [];
    foreach ($schema['foreign_keys'] as $fk) { $fks[$fk['COLUMN_NAME']] = [$fk['REFERENCED_TABLE_NAME'],$fk['REFERENCED_COLUMN_NAME']]; }
    foreach (['order_id'=>['cashier_orders','id'],'cashier_id'=>['users','id'],'active_order_id'=>['cashier_orders','id'],'successful_order_id'=>['cashier_orders','id'],'verified_by'=>['users','id']] as $column=>$reference) {
        phase4a006Require(($fks[$column] ?? []) === $reference, 'Missing/changed foreign key for ' . $column);
    }
    $objects = $pdo->query('SHOW FULL TABLES')->fetchAll(PDO::FETCH_NUM);
    foreach ($objects as $object) { phase4a006Require($object[1] === 'BASE TABLE', 'Backup cannot handle views.'); }
    foreach (['TRIGGERS'=>'TRIGGER_SCHEMA','ROUTINES'=>'ROUTINE_SCHEMA','EVENTS'=>'EVENT_SCHEMA'] as $table=>$column) {
        phase4a006Require((int)$pdo->query('SELECT COUNT(*) FROM information_schema.'.$table.' WHERE '.$column.'=DATABASE()')->fetchColumn() === 0, 'Backup cannot handle '.$table.'.');
    }
    phase4a006Require((int)$pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND ENGINE<>'InnoDB'")->fetchColumn() === 0, 'All tables must use InnoDB.');
    $integrity = phase4a006Integrity($pdo);
    phase4a006Require(array_sum($integrity) === 0, 'Payment integrity violations: ' . json_encode($integrity));
    $plan = phase4a006Plan();
    return ['database'=>$database,'server'=>$version,'phase'=>$registered?'applied':'ready_unapplied','migrations'=>$migrations,'payment_rows'=>(int)$pdo->query('SELECT COUNT(*) FROM cashier_payments')->fetchColumn(),'integrity'=>$integrity,'migration_sha256'=>$plan['sha256'],'schema'=>$schema];
}

function phase4a006VerifySchema(PDO $pdo, array $before): void
{
    $after = phase4a006Schema($pdo);
    phase4a006Require(!isset($after['checks']['chk_cashier_payments_order_state'])
        && isset($after['checks']['chk_cashier_payments_order_state_v2']), '006 replacement check is not installed correctly.');
    foreach (['indexes','foreign_keys','columns'] as $key) { phase4a006Require($after[$key] === $before[$key], 'Payment '.$key.' changed unexpectedly.'); }
    foreach ($before['checks'] as $name=>$expression) {
        if ($name !== 'chk_cashier_payments_order_state') { phase4a006Require(($after['checks'][$name] ?? null) === $expression, 'Unrelated payment check changed.'); }
    }
    // Evaluate the installed expression, not just its name, across valid and invalid states.
    $q = $pdo->prepare('SELECT '.$after['checks']['chk_cashier_payments_order_state_v2'].' FROM (SELECT ? status,? method,1 order_id,? active_order_id,? successful_order_id,? verified_by,? verified_at) candidate');
    foreach (['PendingVerification','Successful','Rejected'] as $status) { foreach (['Cash','GCash'] as $method) {
        foreach ([null,1,2] as $active) { foreach ([null,1,2] as $success) { foreach ([null,1] as $verifier) { foreach ([null,'2026-10-31 14:00:00'] as $time) {
            $valid = ($status==='PendingVerification' && $method==='GCash' && $active===1 && $success===null && $verifier===null && $time===null)
                || ($status==='Successful' && $active===null && $success===1 && (($method==='Cash' && $verifier===null && $time===null)||($method==='GCash' && $verifier!==null && $time!==null)))
                || ($status==='Rejected' && $method==='GCash' && $active===null && $success===null && $verifier!==null && $time!==null);
            $q->execute([$status,$method,$active,$success,$verifier,$time]); $actual=$q->fetchColumn();
            phase4a006Require($actual!==null && (int)$actual===($valid?1:0), 'Installed check failed 216-case truth table.');
        } } } }
    } }
    phase4a006Require(array_sum(phase4a006Integrity($pdo)) === 0, 'Post-DDL integrity check failed.');
}

function phase4a006Preserved(array $before, array $after): void
{
    phase4a006Require(array_keys($before) === array_keys($after), 'Table list changed.');
    foreach ($before as $table=>$state) {
        if ($table === 'cashier_payments') { unset($state['schema_sha256'], $after[$table]['schema_sha256']); }
        phase4a006Require($state === $after[$table], 'Business data or unrelated schema changed: '.$table);
    }
}

function phase4a006Apply(PDO $pdo, string $backupDirectory, string $expectedDatabase = 'gabols_pos_v2'): array
{
    $lock = $expectedDatabase.':migration006';
    $q=$pdo->prepare('SELECT GET_LOCK(?,0)');$q->execute([$lock]);
    phase4a006Require((int)$q->fetchColumn() === 1, 'Another 006 deployer holds the advisory lock.');
    try {
        $preflight=phase4a006Preflight($pdo,$expectedDatabase);
        if ($preflight['phase'] === 'applied') {
            phase4a006VerifySchema($pdo,$preflight['schema']);
            return ['status'=>'already_applied','preflight'=>$preflight];
        }
        $before=phase4a006Snapshot($pdo);
        $backup=phase3WriteFullDatabaseBackup($pdo,$backupDirectory,$expectedDatabase,PHASE4A_006_ID);
        $backup['sha256']=hash_file('sha256',$backup['path']);
        $manifest=$backup['path'].'.manifest.json';
        $record=['migration'=>PHASE4A_006_ID,'preflight'=>$preflight,'before'=>$before,'backup'=>$backup];
        phase4a006Require(file_put_contents($manifest,json_encode($record,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR),LOCK_EX)!==false, 'Cannot write preservation manifest; no DDL applied.');
        echo 'Backup verified: '.json_encode($backup).PHP_EOL.'Preservation manifest: '.$manifest.PHP_EOL;
        phase4a006Require($backup['row_counts'] === array_map(static fn($v)=>$v['rows'],$before), 'Backup row counts changed; freeze writers before retrying.');
        phase4a006Preserved($before,phase4a006Snapshot($pdo));
        $again=phase4a006Preflight($pdo,$expectedDatabase);
        phase4a006Require($again===$preflight,'Preflight changed after backup.');
        $plan=phase4a006Plan();
        phase4a006Require($plan['sha256']===$preflight['migration_sha256'],'Migration file changed after preflight.');
        $pdo->exec('SET SESSION lock_wait_timeout=10');
        foreach($plan['statements'] as $statement){$pdo->exec($statement);}
        phase4a006VerifySchema($pdo,$preflight['schema']);
        phase4a006Preserved($before,phase4a006Snapshot($pdo));
        // DDL commits implicitly. Never register a partial or unverified migration.
        $pdo->prepare('INSERT INTO schema_migrations (migration_id) VALUES (?)')->execute([PHASE4A_006_ID]);
        phase4a006Require(phase4a006Preflight($pdo,$expectedDatabase)['phase']==='applied','Final registry verification failed.');
        phase4a006Preserved($before,phase4a006Snapshot($pdo));
        return ['status'=>'applied','backup'=>$backup,'manifest'=>$manifest];
    } finally {$pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]);}
}

function phase4a006Command(array $arguments): void
{
    phase4a006Require(PHP_SAPI==='cli','006 is CLI only.');
    $mode=$arguments[0]??'';
    phase4a006Require(in_array($mode,['--phase4a-006=preflight','--phase4a-006=verify','--phase4a-006=apply'],true),'Use --phase4a-006=preflight, verify, or apply. Unknown arguments refuse all migrations.');
    $apply=$mode==='--phase4a-006=apply';
    phase4a006Require($arguments===($apply?[$mode,'--writers-stopped']:[$mode]),'Apply requires --writers-stopped; other modes accept no extra arguments.');
    $pdo=get_db_connection();
    $root=dirname(__DIR__);
    phase4a006Require(str_contains((string)file_get_contents($root.'/storage/.htaccess'),'Require all denied'),'Protected backup storage rule missing.');
    $directory=$root.'/storage/backups/database';
    phase4a006Require(is_dir($directory) && is_writable($directory),'Backup directory must exist and be writable.');
    if($apply){
        echo json_encode(phase4a006Apply($pdo,$directory),JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR).PHP_EOL;
        return;
    }
    $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $pdo->exec('SET TRANSACTION READ ONLY');$pdo->beginTransaction();
    try {
        $preflight=phase4a006Preflight($pdo);
        if($mode==='--phase4a-006=verify'){
            phase4a006Require($preflight['phase']==='applied','Migration 006 is not deployed.');
            phase4a006VerifySchema($pdo,$preflight['schema']);
            // Baseline is the protected manifest from the approved deployment.
            $files=glob($directory.'/full-before-'.PHASE4A_006_ID.'-*.sql.manifest.json');
            phase4a006Require(count($files)===1,'Expected one 006 manifest; review ambiguity/missing evidence manually.');
            $manifest=json_decode(file_get_contents($files[0]),true,512,JSON_THROW_ON_ERROR);
            phase4a006Require($manifest['preflight']['database']==='gabols_pos_v2' && $manifest['migration']===PHASE4A_006_ID,'Manifest target mismatch.');
            phase4a006Require(hash_file('sha256',$manifest['backup']['path'])===$manifest['backup']['sha256'],'Backup hash mismatch.');
        }
    } finally {$pdo->rollBack();}
    $snapshot=phase4a006Snapshot($pdo);
    if(isset($manifest)){
        phase4a006VerifySchema($pdo,$manifest['preflight']['schema']);
        phase4a006Preserved($manifest['before'],$snapshot);
    }
    echo json_encode(['preflight'=>$preflight,'snapshot'=>$snapshot,'live_mutations'=>false],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR).PHP_EOL;
}
