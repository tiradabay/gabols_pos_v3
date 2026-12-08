<?php
declare(strict_types=1);

require_once __DIR__ . '/PaymentTimestamp.php';
require_once __DIR__ . '/TransactionRetry.php';

/** Visibility metadata only. Never calls payment, costing or inventory services. */
final class PaidOrderArchiveService
{
    private const BATCH_SIZE = 500;
    private const CHECK_INTERVAL = 60;

    public static function runDue(PDO $pdo, int $viewerId, string $role, bool $orderHistory = false): int
    {
        self::authorize($pdo, $viewerId, $role);
        $directory = APP_ROOT . '/storage/maintenance';
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('Unable to initialize paid-order archive maintenance.');
        }
        $key = hash('sha256', (string)$pdo->query('SELECT DATABASE()')->fetchColumn() . ':' . $role . ':' . $viewerId . ($orderHistory ? ':orders' : ''));
        $lock = fopen($directory . '/paid-order-archive-' . $key . '.lock', 'c+');
        if ($lock === false) { throw new RuntimeException('Unable to open paid-order archive maintenance.'); }
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) { return 0; }
            rewind($lock);
            $lastRun = (int)stream_get_contents($lock);
            if ($lastRun > 0 && time() - $lastRun < self::CHECK_INTERVAL) { return 0; }
            // Orders history is scoped to the creator; Payment History to the payment operator.
            $count = self::archiveBatch($pdo, $role === 'cashier' && !$orderHistory ? $viewerId : null, null, self::BATCH_SIZE,
                $role === 'cashier' && $orderHistory ? $viewerId : null);
            // A full batch may have more work: allow the next list request to continue.
            rewind($lock);
            if (!ftruncate($lock, 0) || fwrite($lock, (string)($count === self::BATCH_SIZE ? 0 : time())) === false || !fflush($lock)) {
                throw new RuntimeException('Unable to record paid-order archive maintenance.');
            }
            return $count;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** Authenticated manual/service call, also used by deterministic isolated age tests. */
    public static function archiveForViewer(PDO $pdo, int $viewerId, string $role, ?DateTimeImmutable $now = null, int $limit = self::BATCH_SIZE): int
    {
        self::authorize($pdo, $viewerId, $role);
        return self::archiveBatch($pdo, $role === 'cashier' ? $viewerId : null, $now, $limit);
    }

    /** Local CLI maintenance is intentionally store-wide, with no browser endpoint. */
    public static function maintain(PDO $pdo, int $maxBatches = 20): int
    {
        if (PHP_SAPI !== 'cli') { throw new RuntimeException('Archive maintenance requires CLI.'); }
        if ($maxBatches < 1 || $maxBatches > 100) { throw new InvalidArgumentException('Invalid archive batch count.'); }
        $total = 0;
        for ($n = 0; $n < $maxBatches; ++$n) {
            $count = self::archiveBatch($pdo, null, null, self::BATCH_SIZE);
            $total += $count;
            if ($count < self::BATCH_SIZE) { break; }
        }
        return $total;
    }

    private static function authorize(PDO $pdo, int $viewerId, string $role): void
    {
        if ($viewerId < 1 || !in_array($role, ['admin', 'cashier'], true)) {
            throw new InvalidArgumentException('A valid archive account is required.');
        }
        $account = UserAccess::requirePermission($viewerId, ['payments','orders']);
        if (UserAccess::workspace($account) !== $role) { throw new InvalidArgumentException('The requested record scope is not available.'); }
    }

    /** Manual visibility change only; the paid transaction and its snapshots stay immutable. */
    public static function setArchived(PDO $pdo, int $adminId, int $orderId, string $reference, bool $archived): void
    {
        self::authorize($pdo, $adminId, 'admin');
        if ($orderId < 1 || $reference === '' || strlen($reference) > 40) {
            throw new InvalidArgumentException('A valid paid order is required.');
        }
        TransactionRetry::run($pdo, static function () use ($pdo, $orderId, $reference, $archived): void {
            try {
                $pdo->beginTransaction();
                $q = $pdo->prepare('SELECT order_reference, status, is_archived FROM cashier_orders WHERE id = ? FOR UPDATE');
                $q->execute([$orderId]); $order = $q->fetch();
                if (!$order || $order['order_reference'] !== $reference || $order['status'] !== 'Paid') {
                    throw new InvalidArgumentException('Only a saved Paid order can be archived or restored.');
                }
                $q = $pdo->prepare("SELECT id FROM cashier_payments WHERE order_id = ? AND status = 'Successful' LIMIT 1 FOR UPDATE");
                $q->execute([$orderId]);
                if (!$q->fetchColumn()) { throw new InvalidArgumentException('A successful saved payment is required.'); }
                if ((bool)$order['is_archived'] !== $archived) {
                    // Keep the last archive timestamp on restore: retention maintenance must
                    // respect an explicit Admin restore instead of immediately archiving it again.
                    $q = $pdo->prepare('UPDATE cashier_orders SET is_archived = ?, archived_at = '
                        . ($archived ? '?' : 'archived_at') . ', updated_at = updated_at WHERE id = ?');
                    $values = [(int)$archived];
                    if ($archived) { $values[] = (new DateTimeImmutable('now', new DateTimeZone(PaymentTimestamp::TIMEZONE)))->format('Y-m-d H:i:s'); }
                    $values[] = $orderId; $q->execute($values);
                }
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) { $pdo->rollBack(); }
                throw $e;
            }
        });
    }

    private static function archiveBatch(PDO $pdo, ?int $operatorId, ?DateTimeImmutable $now, int $limit, ?int $creatorId = null): int
    {
        if ($limit < 1 || $limit > 1000) { throw new InvalidArgumentException('Invalid archive batch size.'); }
        if ($pdo->inTransaction()) { throw new RuntimeException('Archive maintenance requires its own transaction.'); }
        $tz = new DateTimeZone(PaymentTimestamp::TIMEZONE);
        $now = ($now ?? new DateTimeImmutable('now', $tz))->setTimezone($tz);
        $cutoff = $now->modify('-30 days')->format('Y-m-d H:i:s');
        return PaymentTimestamp::inManila($pdo, static function () use ($pdo, $operatorId, $creatorId, $cutoff, $now, $limit): int {
            try {
                $pdo->beginTransaction();
                $ids = [];
                // Separate indexable ranges implement COALESCE(verified_at, created_at) < cutoff.
                foreach (PaymentTimestamp::olderThanRanges() as $age) {
                    $sql = "SELECT o.id FROM cashier_payments p FORCE INDEX (idx_cashier_payments_archive_age)
                        INNER JOIN cashier_orders o ON o.id = p.order_id
                        INNER JOIN users u ON u.id = p.cashier_id
                        WHERE p.status = 'Successful' AND o.status = 'Paid' AND o.is_archived = 0 AND o.archived_at IS NULL
                          AND " . $age . ($operatorId === null ? '' : ' AND p.cashier_id = :operator_id')
                            . ($creatorId === null ? '' : ' AND o.cashier_id = :creator_id') . "
                          AND NOT EXISTS (SELECT 1 FROM cashier_payments earlier
                              WHERE earlier.order_id = p.order_id AND earlier.status = 'Successful' AND earlier.id < p.id
                                AND EXISTS (SELECT 1 FROM users actor WHERE actor.id = earlier.cashier_id))
                        ORDER BY p.verified_at, p.created_at, p.order_id LIMIT " . $limit . ' FOR UPDATE';
                    $q = $pdo->prepare($sql);
                    $parameters = ['cutoff' => $cutoff];
                    if ($operatorId !== null) { $parameters['operator_id'] = $operatorId; }
                    if ($creatorId !== null) { $parameters['creator_id'] = $creatorId; }
                    $q->execute($parameters);
                    foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $id) { $ids[(int)$id] = (int)$id; }
                }
                $ids = array_slice(array_values($ids), 0, $limit);
                $count = 0;
                if ($ids) {
                    // updated_at has ON UPDATE CURRENT_TIMESTAMP: preserve it explicitly.
                    $q = $pdo->prepare("UPDATE cashier_orders SET is_archived = 1, archived_at = ?, updated_at = updated_at
                        WHERE status = 'Paid' AND is_archived = 0 AND id IN (" . implode(',', array_fill(0, count($ids), '?')) . ')');
                    $q->execute(array_merge([$now->format('Y-m-d H:i:s')], $ids));
                    $count = $q->rowCount();
                }
                $pdo->commit();
                return $count;
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) { $pdo->rollBack(); }
                throw $e;
            }
        });
    }
}
