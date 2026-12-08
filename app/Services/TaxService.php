<?php
declare(strict_types=1);

/** Exact percentage/centavo math and the single current tax-setting source. */
final class TaxService
{
    public const DEFAULT_RATE = '12.00';
    private static ?StoreInformationService $settings = null;

    public static function normalizeRate($value): string
    {
        if (!is_string($value) || !preg_match('/^\d{1,3}(?:\.\d{1,2})?$/D', trim($value))) {
            throw new InvalidArgumentException('Tax Rate must be a number from 0 to 100 with up to 2 decimal places.');
        }
        [$whole, $fraction] = array_pad(explode('.', trim($value), 2), 2, '');
        $basisPoints = (int)$whole * 100 + (int)str_pad($fraction, 2, '0');
        if ($basisPoints > 10000) {
            throw new InvalidArgumentException('Tax Rate must be between 0 and 100%.');
        }
        return intdiv($basisPoints, 100) . '.' . str_pad((string)($basisPoints % 100), 2, '0', STR_PAD_LEFT);
    }

    public static function currentRate(): string
    {
        require_once __DIR__ . '/StoreInformationService.php';
        return (self::$settings ??= new StoreInformationService())->taxRate();
    }

    public static function taxCents(int $subtotalCents, string $rate): int
    {
        if ($subtotalCents < 0 || $subtotalCents > 999999999999) {
            throw new InvalidArgumentException('The order subtotal exceeds the supported amount.');
        }
        $basisPoints = (int)str_replace('.', '', self::normalizeRate($rate));
        return intdiv($subtotalCents * $basisPoints + 5000, 10000);
    }

    public static function savedRate(array $order): string
    {
        // Compatibility for pre-migration in-memory snapshots only; saved rows now always include tax_rate.
        return self::normalizeRate(array_key_exists('tax_rate', $order) ? $order['tax_rate']
            : ((string)$order['tax_amount'] === '0.00' ? '0.00' : self::DEFAULT_RATE));
    }

    public static function label(string $rate): string
    {
        return rtrim(rtrim(self::normalizeRate($rate), '0'), '.');
    }
}
