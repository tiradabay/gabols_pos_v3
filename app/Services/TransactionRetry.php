<?php
declare(strict_types=1);

final class TransactionRetry
{
    /** Retry the entire operation only after a confirmed InnoDB deadlock rollback. */
    public static function run(PDO $pdo, callable $operation): mixed
    {
        if ($pdo->inTransaction()) { throw new LogicException('A retryable operation must own its transaction.'); }
        for ($attempt = 0; ; ++$attempt) {
            try { return $operation(); }
            catch (PDOException $error) {
                $deadlock = (int)($error->errorInfo[1] ?? 0) === 1213 || (string)$error->getCode() === '40001';
                if ($pdo->inTransaction()) { $pdo->rollBack(); }
                if (!$deadlock) { throw $error; }
                if ($attempt >= 2) {
                    error_log('POS transaction deadlock: retry limit reached; operation rolled back.');
                    throw $error;
                }
                // Diagnostic only, after rollback; never include SQL, credentials or customer data.
                error_log('POS transaction deadlock: retrying rolled-back operation (' . ($attempt + 1) . '/2).');
                usleep(random_int(10000, 30000) * ($attempt + 1));
            }
        }
    }
}
