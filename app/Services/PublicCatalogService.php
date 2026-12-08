<?php

declare(strict_types=1);

require_once __DIR__ . '/../Models/Catalog.php';
require_once __DIR__ . '/StockAvailabilityService.php';

/** Read-only, explicitly public projection. Never return the internal POS catalog. */
final class PublicCatalogService
{
    public static function menu(): array
    {
        $categories = Catalog::categories(true);
        $categoryNames = array_column($categories, 'name', 'id');
        $variants = [];
        foreach (Catalog::variants(null, true) as $variant) {
            if (!ProductPrice::isPositive((string) $variant['price'])) {
                continue;
            }
            $availability = StockAvailabilityService::forVariant((int) $variant['id']);
            if (!$availability['configured'] || !$availability['active']) {
                continue;
            }
            $variants[(int) $variant['product_id']][] = [
                'label' => trim(implode(' · ', array_filter([
                    (string) $variant['size'], (string) $variant['flavor'],
                ], static fn(string $value): bool => $value !== ''))) ?: 'Regular',
                'price' => (string) $variant['price'],
                'available' => (bool) $availability['available'],
            ];
        }

        $products = [];
        foreach (Catalog::products('', true) as $product) {
            $id = (int) $product['id'];
            $categoryId = (int) ($product['category_id'] ?? 0);
            if (empty($variants[$id]) || ($categoryId !== 0 && !isset($categoryNames[$categoryId]))) {
                continue;
            }
            $options = $variants[$id];
            usort($options, static fn(array $a, array $b): int => (float) $a['price'] <=> (float) $b['price']);
            $products[] = [
                'id' => $id,
                'name' => (string) $product['name'],
                'description' => (string) ($product['description'] ?? ''),
                'category_id' => $categoryId,
                'category' => (string) ($categoryNames[$categoryId] ?? ''),
                'image' => self::image((string) ($product['image_path'] ?? '')),
                'price' => $options[0]['price'],
                'variants' => $options,
                'available' => in_array(true, array_column($options, 'available'), true),
            ];
        }

        // EXISTS counts each paid order's items once, even if a legacy order has
        // multiple successful payment rows. No operator or financial data leaves here.
        $ranking = get_db_connection()->query(
            "SELECT v.product_id, SUM(i.quantity) AS sold
             FROM cashier_order_items i
             INNER JOIN cashier_orders o ON o.id = i.order_id
             INNER JOIN product_variants v ON v.id = i.variant_id
             WHERE o.status = 'Paid' AND EXISTS (
                 SELECT 1 FROM cashier_payments p
                 INNER JOIN users u ON u.id = p.cashier_id
                 WHERE p.order_id = o.id AND p.status = 'Successful'
             )
             GROUP BY v.product_id ORDER BY sold DESC, v.product_id"
        )->fetchAll();
        $rank = array_flip(array_map('intval', array_column($ranking, 'product_id')));
        $featured = array_values(array_filter($products, static fn(array $p): bool => $p['available']));
        usort($featured, static fn(array $a, array $b): int =>
            ($rank[$a['id']] ?? PHP_INT_MAX) <=> ($rank[$b['id']] ?? PHP_INT_MAX)
            ?: strcasecmp($a['name'], $b['name']));
        $hasBestSellers = !empty($featured) && isset($rank[$featured[0]['id']]);
        if ($hasBestSellers) {
            $featured = array_values(array_filter($featured, static fn(array $p): bool => isset($rank[$p['id']])));
        }
        // Hide empty category controls; do not invent a category for uncategorized products.
        $used = array_column($products, 'category_id');
        $categories = array_values(array_filter($categories, static fn(array $c): bool => in_array((int) $c['id'], $used, true)));
        return ['products' => $products, 'categories' => $categories,
            'featured' => array_slice($featured, 0, 5), 'best_sellers' => $hasBestSellers];
    }

    private static function image(string $path): string
    {
        // Same local upload source as POS. Missing/invalid photos use the branded fallback.
        if (preg_match('~^uploads/products/[a-zA-Z0-9_-]+\.(?:jpg|jpeg|png|webp)$~D', $path)
            && is_file(APP_ROOT . '/public/' . $path)) {
            return app_url($path);
        }
        return '';
    }
}
