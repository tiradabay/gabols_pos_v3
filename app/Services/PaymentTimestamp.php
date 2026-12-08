<?php
declare(strict_types=1);

/** Successful-sale recognition time. MariaDB TIMESTAMP conversion happens once, at read time. */
final class PaymentTimestamp
{
    public const TIMEZONE = 'Asia/Manila';
    public const SQL = 'COALESCE(p.verified_at, p.created_at)';

    /** Preserve the archive index and its strictly-older-than boundary. Alias p is deliberate. */
    public static function olderThanRanges(): array
    {
        return ['p.verified_at IS NULL AND p.created_at < :cutoff', 'p.verified_at < :cutoff'];
    }

    /** Scope timezone conversion to this read; never alter storage, global settings or caller state. */
    public static function inManila(PDO $pdo, callable $read): mixed
    {
        $previous = (string)$pdo->query('SELECT @@session.time_zone')->fetchColumn();
        if ($previous === '+08:00') { return $read(); }
        try {
            $pdo->exec("SET SESSION time_zone = '+08:00'");
            return $read();
        } finally {
            $pdo->exec('SET SESSION time_zone = ' . $pdo->quote($previous));
        }
    }
}
