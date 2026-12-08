<?php
declare(strict_types=1);

/** Shared lock prefix for pending drafts and paid-order deduction. No stock writes. */
final class CartRowLocks
{
    public static function acquire(PDO $pdo, array $items): void
    {
        if (!$pdo->inTransaction()) { throw new LogicException('Cart locks require a transaction.'); }
        $variants = []; $addons = [];
        foreach ($items as $item) {
            $id = (int)($item['variant_id'] ?? 0);
            if ($id > 0) { $variants[$id] = $id; }
            foreach ($item['addon_ids'] ?? array_column($item['addons'] ?? [], 'addon_id') as $id) {
                $id = (int)$id; if ($id > 0) { $addons[$id] = $id; }
            }
        }
        sort($variants, SORT_NUMERIC); sort($addons, SORT_NUMERIC);
        // Discover parent IDs without taking child locks in the opposite order.
        $lookup = $pdo->prepare('SELECT product_id FROM product_variants WHERE id=?');
        $parents = []; $expected = [];
        foreach ($variants as $id) {
            $lookup->execute([$id]); $parent = $lookup->fetchColumn();
            if ($parent !== false) { $parents[(int)$parent] = (int)$parent; $expected[$id] = (int)$parent; }
        }
        sort($parents, SORT_NUMERIC);
        $lockProduct = $pdo->prepare('SELECT id FROM products WHERE id=? FOR UPDATE');
        foreach ($parents as $id) { $lockProduct->execute([$id]); $lockProduct->fetchAll(); }
        $lockVariant = $pdo->prepare('SELECT product_id FROM product_variants WHERE id=? FOR UPDATE');
        foreach ($variants as $id) {
            $lockVariant->execute([$id]); $parent = $lockVariant->fetchColumn();
            if ($parent !== false && ($expected[$id] ?? null) !== (int)$parent) {
                throw new InvalidArgumentException('The catalog changed during review. Reload the order and try again.');
            }
        }
        $lockAddon = $pdo->prepare('SELECT id FROM addons WHERE id=? FOR UPDATE');
        foreach ($addons as $id) { $lockAddon->execute([$id]); $lockAddon->fetchAll(); }
        $ingredients = [];
        $recipe = $pdo->prepare('SELECT ingredient_id FROM recipes WHERE variant_id=? ORDER BY ingredient_id FOR UPDATE');
        foreach ($variants as $id) {
            $recipe->execute([$id]);
            foreach ($recipe->fetchAll(PDO::FETCH_COLUMN) as $ingredient) { $ingredients[(int)$ingredient] = (int)$ingredient; }
        }
        $extra = $pdo->prepare('SELECT ingredient_id FROM addon_ingredients WHERE addon_id=? ORDER BY ingredient_id FOR UPDATE');
        foreach ($addons as $id) {
            $extra->execute([$id]);
            foreach ($extra->fetchAll(PDO::FETCH_COLUMN) as $ingredient) { $ingredients[(int)$ingredient] = (int)$ingredient; }
        }
        sort($ingredients, SORT_NUMERIC);
        $stock = $pdo->prepare('SELECT id FROM ingredients WHERE id=? FOR UPDATE');
        foreach ($ingredients as $id) { $stock->execute([$id]); $stock->fetchAll(); }
        // Quantity aggregation/validation remains in the existing stock services.
        // Acquire stock before child-row ranges, which can otherwise block new-order inserts.
    }
}
