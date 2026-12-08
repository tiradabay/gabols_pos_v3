<?php
declare(strict_types=1);

/** Selling-price eligibility only; add-on prices, costing and tax arithmetic are unchanged. */
final class ProductPrice
{
    public const ERROR = 'Price not configured. Selling price must be greater than ₱0.00.';

    public static function isPositive(string $price): bool
    {
        return preg_match('/^\d{1,10}(?:\.\d{1,2})?$/D', $price) === 1
            && (int)str_replace('.', '', $price) > 0;
    }

    public static function requirePositive(string $price): void
    {
        if (!self::isPositive($price)) { throw new InvalidArgumentException(self::ERROR); }
    }

    public static function normalize(string $input): string
    {
        $input = trim($input);
        if (!preg_match('/^\d{1,8}(?:\.\d{1,2})?$/D', $input)) {
            throw new InvalidArgumentException('Selling price must be greater than ₱0.00, with at most two decimal places.');
        }
        self::requirePositive($input);
        [$whole, $fraction] = array_pad(explode('.', $input, 2), 2, '');
        return (string)(int)$whole . '.' . str_pad($fraction, 2, '0');
    }

    /** Validate saved and current prices before a new payment is inserted. Never rewrite snapshots. */
    public static function assertCheckout(PDO $pdo, array $order): void
    {
        if (!$pdo->inTransaction()) { throw new LogicException('Price verification requires the payment transaction.'); }
        $ids = [];
        foreach ($order['items'] as $item) {
            self::requirePositive((string)$item['unit_price_snapshot']);
            $ids[(int)$item['variant_id']] = (int)$item['variant_id'];
        }
        sort($ids, SORT_NUMERIC);
        $q = $pdo->prepare('SELECT price FROM product_variants WHERE id = ? FOR UPDATE');
        foreach ($ids as $id) {
            $q->execute([$id]); $price = $q->fetchColumn();
            if ($price === false) { throw new InvalidArgumentException('A selected product variant is no longer available.'); }
            self::requirePositive((string)$price);
        }
    }
}
