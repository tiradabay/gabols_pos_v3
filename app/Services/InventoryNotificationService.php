<?php
declare(strict_types=1);

require_once __DIR__ . '/../Models/User.php';
require_once __DIR__ . '/../Models/Catalog.php';
require_once __DIR__ . '/../Models/Inventory.php';
require_once __DIR__ . '/StockAvailabilityService.php';

/** Read-only active inventory conditions; no notification or business records are written. */
final class InventoryNotificationService
{
    public static function snapshot(int $adminId, ?array $lowStock = null, ?DateTimeImmutable $checkedAt = null): array
    {
        UserAccess::requirePermission($adminId, ['dashboard','inventory']);
        $items = self::messages($lowStock ?? Inventory::lowStock(), StockAvailabilityService::finishedGoods()['rows']);
        $checkedAt = ($checkedAt ?? new DateTimeImmutable('now'))->setTimezone(new DateTimeZone('Asia/Manila'));
        return ['items' => $items, 'count' => count($items),
            'checked_at' => $checkedAt->format(DATE_ATOM),
            'checked_label' => $checkedAt->format('M j, g:i A') . ' PHT'];
    }

    /** Format existing stock statuses and servings, without recalculating availability. */
    public static function messages(array $ingredients, array $variants): array
    {
        $items = [];
        foreach ($variants as $variant) {
            $status = $variant['stock_status'];
            if (empty($variant['availability']['configured']) || !in_array($status, ['low stock', 'out of stock'], true)) continue;
            $name = trim(implode(' ', array_filter([$variant['product_name'], $variant['size'], $variant['flavor']],
                static fn($part): bool => trim((string)$part) !== '')));
            $servings = (int)$variant['availability']['available_servings'];
            $id = 'variant-' . (int)$variant['id'];
            $items[$id] = ['id' => $id, 'status' => $status,
                'message' => $status === 'out of stock' ? $name . ' is out of stock.'
                    : $name . ' is low stock — ' . $servings . ' serving' . ($servings === 1 ? '' : 's') . ' left.',
                'url' => app_url('admin/inventory#finished-goods')];
        }
        foreach ($ingredients as $ingredient) {
            $status = $ingredient['stock_status'];
            if (!in_array($status, ['low stock', 'out of stock'], true)
                || (isset($ingredient['is_active']) && (int)$ingredient['is_active'] !== 1)) continue;
            $quantity = (string)$ingredient['current_quantity'];
            if (str_contains($quantity, '.')) $quantity = rtrim(rtrim($quantity, '0'), '.');
            $id = 'ingredient-' . (int)$ingredient['id'];
            $items[$id] = ['id' => $id, 'status' => $status,
                'message' => $status === 'out of stock' ? $ingredient['name'] . ' is out of stock.'
                    : $ingredient['name'] . ' is low stock — ' . $quantity . ' ' . $ingredient['unit'] . ' remaining.',
                'url' => app_url('admin/inventory?q=' . rawurlencode($ingredient['name']) . '#raw-materials')];
        }
        // A stable entity key replaces a low-stock condition when it becomes out of stock.
        $items = array_values($items);
        usort($items, static fn(array $a, array $b): int =>
            (($a['status'] === 'out of stock' ? 0 : 1) <=> ($b['status'] === 'out of stock' ? 0 : 1))
            ?: strnatcasecmp($a['message'], $b['message']));
        return $items;
    }
}
