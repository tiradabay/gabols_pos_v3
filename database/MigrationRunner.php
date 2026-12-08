<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }

/** Approved forward migrations only. Does not use the application's runtime PDO. */
final class MigrationRunner
{
    private array $metadata;
    private array $ids;

    public function __construct(private PDO $pdo, private string $root)
    {
        $this->metadata = json_decode((string)file_get_contents($root.'/database/schema/approved.json'), true, 512, JSON_THROW_ON_ERROR);
        $this->ids = array_keys($this->metadata['migrations']);
        $files = array_values(array_filter(glob($root.'/database/migrations/*.sql'), static fn($f) => !str_contains($f, '.rollback.')));
        $names = array_map(static fn($f) => pathinfo($f, PATHINFO_FILENAME), $files);
        sort($names, SORT_STRING);
        if ($names !== $this->ids) { throw new RuntimeException('Forward SQL inventory differs from the approved registry. Review it before migration.'); }
        foreach ($this->ids as $id) {
            $entry = $this->metadata['migrations'][$id];
            if (!preg_match('/^\d{3}_[a-z0-9_]+$/D', $id) || $entry['file'] !== $id.'.sql'
                || hash_file('sha256', $root.'/database/migrations/'.$entry['file']) !== $entry['sha256']) {
                throw new RuntimeException('Approved migration checksum mismatch: '.$id);
            }
        }
        $version = (string)$pdo->query('SELECT VERSION()')->fetchColumn();
        $legacy = str_starts_with($version, '10.4.') && str_contains($version, 'MariaDB');
        $maintained = preg_match('/^11\.4\.(\d+)-MariaDB(?:-|$)/D', $version, $patch) === 1
            && (int)$patch[1] >= 13;
        // Both verified engines produce the same approved schema at every forward stage.
        // Later 11.4 patches still have to pass every checksum/schema/drift check below.
        if (!$legacy && !$maintained) {
            throw new RuntimeException('This approved schema requires MariaDB 10.4.x (legacy) or MariaDB 11.4.13+ within 11.4.x. Review compatibility before using another server version.');
        }
    }

    public static function normalize(string $ddl): string
    {
        // Ignore only the next sequence value, never column AUTO_INCREMENT attributes.
        return trim((string)preg_replace('/ AUTO_INCREMENT=\d+\b/', '', str_replace("\r\n", "\n", $ddl)));
    }

    public static function schema(PDO $pdo, bool $includeRegistry = false): array
    {
        $schema = [];
        foreach ($pdo->query('SHOW FULL TABLES')->fetchAll(PDO::FETCH_NUM) as [$table, $kind]) {
            if ($kind !== 'BASE TABLE') { throw new RuntimeException('Unexpected view/object in migration target: '.$table); }
            if (!$includeRegistry && $table === 'schema_migrations') { continue; }
            $schema[$table] = self::normalize($pdo->query('SHOW CREATE TABLE '.self::quote($table))->fetch(PDO::FETCH_NUM)[1]);
        }
        ksort($schema, SORT_STRING);
        return $schema;
    }

    private static function quote(string $name): string { return '`'.str_replace('`', '``', $name).'`'; }
    private static function digest(array $schema): string
    {
        return hash('sha256', json_encode($schema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    public function inspect(): array
    {
        $schema = self::schema($this->pdo);
        $stage = null;
        foreach ($this->metadata['stages'] as $id => $definition) {
            if (self::digest($schema) === $definition['sha256']) { $stage = $id; break; }
        }
        if ($stage === null) { throw new RuntimeException('Target schema is partial, altered or unknown; no migration attempted. Compare with database/schema/current-approved.sql and restore/review the backup.'); }
        $position = $stage === '000' ? 0 : array_search($stage, $this->ids, true) + 1;
        $tables = $this->pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
        $registry = in_array('schema_migrations', $tables, true);
        $tracked = [];
        if ($registry) {
            $ddl = self::normalize($this->pdo->query('SHOW CREATE TABLE schema_migrations')->fetch(PDO::FETCH_NUM)[1]);
            if (hash('sha256', $ddl) !== $this->metadata['registry_sha256']) { throw new RuntimeException('Unexpected schema_migrations definition. No tracking/schema changes attempted.'); }
            $tracked = $this->pdo->query('SELECT migration_id FROM schema_migrations ORDER BY migration_id')->fetchAll(PDO::FETCH_COLUMN);
            foreach ($tracked as $id) {
                $index = array_search($id, $this->ids, true);
                if ($index === false || $index >= $position) { throw new RuntimeException('Tracking contradicts the actual schema: '.$id); }
            }
        }
        return ['database'=>(string)$this->pdo->query('SELECT DATABASE()')->fetchColumn(), 'stage'=>$stage,
            'position'=>$position, 'registry'=>$registry, 'tracked'=>$tracked,
            'untracked'=>array_values(array_diff(array_slice($this->ids, 0, $position), $tracked))];
    }

    private function requireMaintenancePrivileges(string $database): void
    {
        $account = (string)$this->pdo->query('SELECT CURRENT_USER()')->fetchColumn();
        if (explode('@', $account)[0] === 'gabols_pos_app') { throw new RuntimeException('The runtime account must not run migrations. Supply explicit maintenance credentials.'); }
        $allowed = [];
        foreach ($this->pdo->query('SHOW GRANTS')->fetchAll(PDO::FETCH_COLUMN) as $grant) {
            if (!preg_match('/^GRANT (.+?) ON (.+?) TO /', $grant, $m)) { continue; }
            if (!in_array($m[2], ['*.*', self::quote($database).'.*'], true)) { continue; }
            if ($m[1] === 'ALL PRIVILEGES') { return; }
            $allowed = array_merge($allowed, explode(', ', $m[1]));
        }
        foreach (['SELECT','INSERT','UPDATE','CREATE','ALTER','INDEX'] as $privilege) {
            if (!in_array($privilege, $allowed, true)) { throw new RuntimeException('Maintenance connection lacks required target privilege: '.$privilege); }
        }
    }

    /** Snapshot existing columns only: newly added metadata/defaults are permitted. */
    private function rows(): array
    {
        $rows = [];
        foreach (self::schema($this->pdo) as $table => $_) {
            $columns = $this->pdo->query('SHOW COLUMNS FROM '.self::quote($table))->fetchAll(PDO::FETCH_COLUMN);
            $rows[$table] = ['columns'=>$columns, 'hash'=>$this->rowHash($table, $columns)];
        }
        return $rows;
    }

    private function rowHash(string $table, array $columns): string
    {
        $records = $this->pdo->query('SELECT '.implode(',', array_map([self::class, 'quote'], $columns)).' FROM '.self::quote($table))->fetchAll(PDO::FETCH_ASSOC);
        $encoded = array_map(static fn($row) => json_encode($row, JSON_THROW_ON_ERROR), $records);
        sort($encoded, SORT_STRING);
        return hash('sha256', implode("\n", $encoded));
    }

    public function apply(?string $target = null, bool $adoptExisting = false, bool $writersStopped = false, bool $emptyOnly = false): array
    {
        if (!$writersStopped) { throw new RuntimeException('Apply requires --writers-stopped. Stop application writers and take the normal deployment precautions first.'); }
        $before = $this->inspect();
        $this->requireMaintenancePrivileges($before['database']);
        $target ??= end($this->ids);
        $targetIndex = array_search($target, $this->ids, true);
        if ($targetIndex === false) { throw new RuntimeException('Unknown migration target.'); }
        if ($targetIndex + 1 < $before['position']) { throw new RuntimeException('Downgrades are not supported.'); }
        if ($emptyOnly && ($before['position'] !== 0 || $before['registry'])) { throw new RuntimeException('init.php requires an empty database. Use migrate.php for upgrades; nothing was reset.'); }
        if ($before['untracked'] && !$adoptExisting) { throw new RuntimeException('Exact known schema has untracked versions: '.implode(', ', $before['untracked']).'. Review then use --adopt-existing to record only verified existing versions.'); }
        $lock = 'gabols:migrate:'.hash('sha256', $before['database']);
        $q = $this->pdo->prepare('SELECT GET_LOCK(?, 10)'); $q->execute([$lock]);
        if ((int)$q->fetchColumn() !== 1) { throw new RuntimeException('Another migration is running.'); }
        $backup = null;
        try {
            if ($this->inspect() !== $before) { throw new RuntimeException('Schema/tracking changed during preflight. Retry after review.'); }
            $needed = array_slice($this->ids, $before['position'], $targetIndex + 1 - $before['position']);
            if ($needed || $before['untracked']) {
                $directory = $this->root.'/storage/backups/database';
                if (!is_dir($directory) && !mkdir($directory, 0700, true)) { throw new RuntimeException('Cannot create protected migration backup directory.'); }
                if (!str_contains((string)file_get_contents($this->root.'/storage/.htaccess'), 'Require all denied')) { throw new RuntimeException('Protected backup storage is required.'); }
                if ($before['position'] > 0 || $before['registry']) {
                    $backup = phase3WriteFullDatabaseBackup($this->pdo, $directory, $before['database'], 'upgrade_to_'.$target);
                }
            }
            if (!$before['registry']) { $this->pdo->exec($this->metadata['registry_sql']); }
            foreach ($before['untracked'] as $id) {
                $this->pdo->prepare('INSERT INTO schema_migrations(migration_id) VALUES(?)')->execute([$id]);
                echo 'ADOPTED verified schema: '.$id.PHP_EOL;
            }
            foreach ($needed as $id) {
                $snapshot = $this->rows();
                $entry = $this->metadata['migrations'][$id];
                $file = $this->root.'/database/migrations/'.$entry['file'];
                if (hash_file('sha256', $file) !== $entry['sha256']) { throw new RuntimeException('Migration file changed after preflight: '.$id); }
                $sql = preg_replace('/^\s*--[^\r\n]*(?:\r?\n|$)/m', '', (string)file_get_contents($file));
                $statements = array_values(array_filter(preg_split('/;\s*(?:\r?\n|$)/', trim($sql)), static fn($s) => trim($s) !== ''));
                foreach ($statements as $index => $statement) {
                    try { $this->pdo->exec($statement); }
                    catch (PDOException $e) {
                        throw new RuntimeException($entry['file'].' statement '.($index + 1).' failed (SQLSTATE '.$e->getCode().', driver '.(int)($e->errorInfo[1] ?? 0).'). DDL may be partial; version was not recorded. Review protected backup before retrying.');
                    }
                }
                if (self::digest(self::schema($this->pdo)) !== $this->metadata['stages'][$id]['sha256']) { throw new RuntimeException('Post-migration schema mismatch: '.$id.'. Version was not recorded.'); }
                foreach ($snapshot as $table => $facts) {
                    if ($this->rowHash($table, $facts['columns']) !== $facts['hash']) { throw new RuntimeException('Pre-existing values changed in '.$table.' during '.$id.'. Version was not recorded; review backup.'); }
                }
                $this->pdo->prepare('INSERT INTO schema_migrations(migration_id) VALUES(?)')->execute([$id]);
                echo 'APPLIED: '.$id.PHP_EOL;
            }
            $after = $this->inspect();
            echo $needed ? 'Migration target reached: '.$target.PHP_EOL : 'Already applied; no pending schema operations.'.PHP_EOL;
            return ['before'=>$before, 'after'=>$after, 'applied'=>$needed, 'adopted'=>$before['untracked'], 'backup'=>$backup];
        } finally {
            $this->pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]);
        }
    }

    public static function command(array $arguments, string $root, bool $emptyOnly = false): int
    {
        if (!$arguments || $arguments === ['--help']) {
            echo "CLI: php database/migrate.php --database=NAME --status\n";
            echo "Apply: --database=NAME --apply --confirm=NAME --writers-stopped [--adopt-existing] [--to=MIGRATION_ID]\n";
            echo "Set DB_MAINTENANCE_USERNAME and DB_MAINTENANCE_PASSWORD (or private DB_MAINTENANCE_PASSWORD_FILE) in this CLI process. No runtime credential fallback.\n";
            return 0;
        }
        $options = [];
        foreach ($arguments as $argument) {
            if (!preg_match('/^--(database|confirm|to)=(.+)$/D', $argument, $m)) {
                if (!in_array($argument, ['--apply','--status','--writers-stopped','--adopt-existing'], true)) { throw new RuntimeException('Unknown migration argument. Use --help.'); }
                $m = [null, substr($argument, 2), true];
            }
            if (isset($options[$m[1]])) { throw new RuntimeException('Duplicate migration argument: '.$m[1]); }
            $options[$m[1]] = $m[2];
        }
        $database = $options['database'] ?? '';
        if (!preg_match('/^[A-Za-z][A-Za-z0-9_]{0,63}$/D', $database)) { throw new RuntimeException('An explicit valid --database=NAME is required.'); }
        $apply = isset($options['apply']);
        if ($apply === isset($options['status'])) { throw new RuntimeException('Choose exactly one of --status or --apply.'); }
        if ($apply && (($options['confirm'] ?? '') !== $database || !isset($options['writers-stopped']))) { throw new RuntimeException('Apply requires matching --confirm=NAME and --writers-stopped.'); }
        if (!$apply && (isset($options['confirm']) || isset($options['to']) || isset($options['writers-stopped']) || isset($options['adopt-existing']))) { throw new RuntimeException('Status accepts only --database and --status.'); }
        $username = getenv('DB_MAINTENANCE_USERNAME'); $password = getenv('DB_MAINTENANCE_PASSWORD');
        if ($password === false && getenv('DB_MAINTENANCE_PASSWORD_FILE') !== false) {
            $file = realpath((string)getenv('DB_MAINTENANCE_PASSWORD_FILE'));
            $public = realpath($root.'/public');
            $normalizedFile = str_replace('\\', '/', (string)$file);
            $normalizedPublic = str_replace('\\', '/', (string)$public);
            if (PHP_OS_FAMILY === 'Windows') { $normalizedFile = strtolower($normalizedFile); $normalizedPublic = strtolower($normalizedPublic); }
            if ($file === false || !is_file($file) || !is_readable($file)
                || ($public !== false && str_starts_with($normalizedFile, $normalizedPublic.'/'))) {
                throw new RuntimeException('Maintenance password file must be readable and outside public/.');
            }
            $password = file_get_contents($file);
        }
        if ($username === false || $username === '' || $password === false || $username === 'gabols_pos_app') { throw new RuntimeException('Explicit CLI maintenance credentials are required; do not use gabols_pos_app.'); }
        // Isolate included config variables from maintenance credentials in this scope.
        $runtime = (static fn(string $path): array => require $path)($root.'/config/database.php');
        $host = getenv('DB_MAINTENANCE_HOST') ?: $runtime['host'];
        $port = getenv('DB_MAINTENANCE_PORT') ?: $runtime['port'];
        if (!ctype_digit((string)$port)) { throw new RuntimeException('Invalid maintenance port.'); }
        try { $pdo = new PDO('mysql:host='.$host.';port='.$port.';dbname='.$database.';charset=utf8mb4', $username, $password,
            [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]); }
        catch (PDOException $e) { throw new RuntimeException('Maintenance connection failed (SQLSTATE '.$e->getCode().'). Credentials were not printed.'); }
        $runner = new self($pdo, $root);
        if (!$apply) {
            $state = $runner->inspect();
            echo 'Verified schema stage: '.$state['stage'].PHP_EOL;
            foreach ($runner->ids as $id) { echo (in_array($id, $state['tracked'], true) ? 'APPLIED' : (in_array($id, $state['untracked'], true) ? 'PRESENT_UNTRACKED' : 'PENDING')).': '.$id.PHP_EOL; }
            return 0;
        }
        $runner->apply($options['to'] ?? null, isset($options['adopt-existing']), true, $emptyOnly);
        return 0;
    }
}
