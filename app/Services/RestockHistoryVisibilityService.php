<?php
declare(strict_types=1);

/** UI visibility only. Ingredient movements and their financial/idempotency links are never deleted. */
final class RestockHistoryVisibilityService
{
    private static function file(): string
    {
        return APP_ROOT . '/storage/settings/restock-history-hidden.json';
    }

    private static function read(): array
    {
        $file = self::file();
        if (!is_file($file)) { return []; }
        $bytes = @file_get_contents($file);
        if ($bytes === false) { throw new RuntimeException('Restock history preferences could not be read.'); }
        try { $data = json_decode($bytes, true, 512, JSON_THROW_ON_ERROR); }
        catch (JsonException $exception) { throw new RuntimeException('Restock history preferences are invalid.', 0, $exception); }
        if (!is_array($data) || ($data['version'] ?? null) !== 1 || !is_array($data['records'] ?? null)) {
            throw new RuntimeException('Restock history preferences are invalid.');
        }
        foreach ($data['records'] as $id => $record) {
            if (!ctype_digit((string) $id) || (int) $id < 1 || !is_array($record)
                || !is_string($record['fingerprint'] ?? null)
                || !preg_match('/^[a-f0-9]{64}$/D', $record['fingerprint'])) {
                throw new RuntimeException('Restock history preferences are invalid.');
            }
        }
        return $data['records'];
    }

    private static function fingerprint(array $row): string
    {
        ksort($row);
        return hash('sha256', json_encode($row, JSON_THROW_ON_ERROR));
    }

    private static function movements(array $ids, int $actorId): array
    {
        $rows = [];
        $account = UserAccess::requirePermission($actorId, 'inventory');
        $ownRecords = !UserAccess::hasAllRecords($account);
        // Bounded queries, no per-record lookup. Cast IDs never enter SQL as request text.
        foreach (array_chunk($ids, 500) as $batch) {
            $query = get_db_connection()->prepare('SELECT * FROM ingredient_movements WHERE movement_type = \'restock\' AND id IN (' . implode(',', array_fill(0, count($batch), '?')) . ')'.($ownRecords ? ' AND performed_by = ?' : ''));
            $query->execute($ownRecords ? [...$batch, $actorId] : $batch);
            foreach ($query->fetchAll() as $row) { $rows[(int) $row['id']] = $row; }
        }
        return $rows;
    }

    public static function hiddenIds(int $actorId): array
    {
        UserAccess::requirePermission($actorId, 'inventory');
        $records = self::read();
        $hidden = [];
        foreach (self::movements(array_map('intval', array_keys($records)), $actorId) as $id => $row) {
            // A restored database/reused ID must never hide a different ledger entry.
            if (hash_equals($records[$id]['fingerprint'], self::fingerprint($row))) { $hidden[] = $id; }
        }
        return $hidden;
    }

    public static function hide(array $input, int $actorId): array
    {
        UserAccess::requirePermission($actorId, 'inventory');
        if (!array_is_list($input) || $input === [] || count($input) > 100) {
            throw new InvalidArgumentException('Select between 1 and 100 visible restock records.');
        }
        $ids = [];
        foreach ($input as $value) {
            if ((!is_int($value) && !is_string($value)) || !ctype_digit((string) $value)
                || ($id = filter_var($value, FILTER_VALIDATE_INT)) === false || $id < 1) {
                throw new InvalidArgumentException('A selected restock record is invalid.');
            }
            $ids[$id] = $id;
        }
        $file = self::file();
        $directory = dirname($file);
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('Restock history preferences are unavailable.');
        }
        $lock = @fopen($file . '.lock', 'c+b');
        if (!$lock) { throw new RuntimeException('Restock history preferences could not be locked.'); }
        $temporary = null;
        try {
            if (!flock($lock, LOCK_EX)) { throw new RuntimeException('Restock history preferences could not be locked.'); }
            $records = self::read();
            $rows = self::movements(array_values($ids), $actorId);
            $hidden = 0;
            foreach ($rows as $id => $row) {
                $fingerprint = self::fingerprint($row);
                if (isset($records[$id]) && hash_equals($records[$id]['fingerprint'], $fingerprint)) { continue; }
                $records[$id] = ['fingerprint' => $fingerprint, 'hidden_by' => $actorId, 'hidden_at' => date(DATE_ATOM)];
                $hidden++;
            }
            if ($hidden > 0) {
                $json = json_encode(['version' => 1, 'records' => $records], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL;
                $temporary = @tempnam($directory, '.restock-history-');
                if ($temporary === false || @file_put_contents($temporary, $json, LOCK_EX) !== strlen($json)
                    || !@rename($temporary, $file)) {
                    throw new RuntimeException('Restock history preferences could not be saved.');
                }
                $temporary = null;
            }
            return ['hidden' => $hidden, 'skipped' => count($ids) - $hidden, 'ledger_preserved' => count($rows)];
        } finally {
            if (is_string($temporary) && is_file($temporary)) { unlink($temporary); }
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
