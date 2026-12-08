<?php

declare(strict_types=1);

require_once __DIR__ . '/CartRowLocks.php';

class StockAvailabilityService
{
    public const LOW_SERVING_WARNING_THRESHOLD = 5;
    private const MAX_STOCK_MILLIUNITS = 999999999999;

    public static function forVariant(int $variantId, array $addonIds = []): array
    {
        $pdo = get_db_connection();
        $variantQuery = $pdo->prepare(
            'SELECT v.id, v.product_id, v.is_active AS variant_active,
                    v.recipe_is_complete, p.name AS product_name, p.category_id,
                    p.is_active AS product_active
             FROM product_variants v
             INNER JOIN products p ON p.id = v.product_id
             WHERE v.id = :id'
        );
        $variantQuery->execute(['id' => $variantId]);
        $variant = $variantQuery->fetch();
        if (!$variant) {
            throw new InvalidArgumentException('The selected product variant was not found.');
        }

        $recipeQuery = $pdo->prepare(
            'SELECT r.ingredient_id, r.quantity_per_serving, i.name, i.unit,
                    i.current_quantity, i.is_active, i.id AS ingredient_exists
             FROM recipes r
             LEFT JOIN ingredients i ON i.id = r.ingredient_id
             WHERE r.variant_id = :variant_id'
        );
        $recipeQuery->execute(['variant_id' => $variantId]);
        $requirements = [];
        $validRequirements = true;
        foreach ($recipeQuery->fetchAll() as $row) {
            $component = self::availabilityComponent($row);
            $validRequirements = $validRequirements && $component['valid'];
            unset($component['valid']);
            $requirements[(int) $row['ingredient_id']] = $component;
        }
        $configured = (int) $variant['recipe_is_complete'] === 1
            && $requirements !== [] && $validRequirements;

        $selectedAddonIds = [];
        foreach ($addonIds as $addonId) {
            $parsedId = filter_var($addonId, FILTER_VALIDATE_INT);
            if ($parsedId === false || $parsedId < 1) {
                throw new InvalidArgumentException('One of the selected add-ons is invalid.');
            }
            if (isset($selectedAddonIds[$parsedId])) {
                throw new InvalidArgumentException('A selected add-on cannot be included more than once per serving.');
            }
            $selectedAddonIds[$parsedId] = $parsedId;
        }

        foreach ($selectedAddonIds as $addonId) {
            $addonQuery = $pdo->prepare(
                'SELECT a.id
                 FROM addons a
                 WHERE a.id = :addon_id AND a.is_active = 1
                   AND (
                       EXISTS (SELECT 1 FROM addon_products ap
                               WHERE ap.addon_id = a.id AND ap.product_id = :product_id)
                       OR (:category_id_check IS NOT NULL AND EXISTS (
                           SELECT 1 FROM addon_categories ac
                           WHERE ac.addon_id = a.id AND ac.category_id = :category_id_match
                       ))
                   )'
            );
            $addonQuery->execute([
                'addon_id' => $addonId,
                'product_id' => $variant['product_id'],
                'category_id_check' => $variant['category_id'],
                'category_id_match' => $variant['category_id'],
            ]);
            if (!$addonQuery->fetchColumn()) {
                throw new InvalidArgumentException('A selected add-on is inactive or not supported by this product.');
            }

            $addonRequirements = $pdo->prepare(
                'SELECT ai.ingredient_id, ai.quantity_per_serving, i.name, i.unit,
                        i.current_quantity, i.is_active, i.id AS ingredient_exists
                 FROM addon_ingredients ai
                 LEFT JOIN ingredients i ON i.id = ai.ingredient_id
                 WHERE ai.addon_id = :addon_id'
            );
            $addonRequirements->execute(['addon_id' => $addonId]);
            foreach ($addonRequirements->fetchAll() as $row) {
                $ingredientId = (int) $row['ingredient_id'];
                $component = self::availabilityComponent($row);
                $configured = $configured && $component['valid'];
                unset($component['valid']);
                if (!isset($requirements[$ingredientId])) {
                    $requirements[$ingredientId] = $component;
                    $requirements[$ingredientId]['required_milliunits'] = 0;
                }
                $combinedMilliunits = $requirements[$ingredientId]['required_milliunits']
                    + $component['required_milliunits'];
                if ($combinedMilliunits > self::MAX_STOCK_MILLIUNITS) { $configured = false; }
                $requirements[$ingredientId]['required_milliunits'] = min(
                    self::MAX_STOCK_MILLIUNITS + 1, $combinedMilliunits
                );
                $requirements[$ingredientId]['required_per_serving'] = self::formatMilliunits(
                    $requirements[$ingredientId]['required_milliunits']
                );
            }
        }

        $active = (int) $variant['variant_active'] === 1 && (int) $variant['product_active'] === 1;
        $availableServings = null;
        $unavailableIngredients = [];

        if ($configured) {
            $servingLimits = [];
            foreach ($requirements as &$requirement) {
                $quantityMilli = $requirement['required_milliunits'];
                $availableMilli = self::milliunits($requirement['available_quantity']);
                if ($quantityMilli < 1) {
                    throw new RuntimeException('A recipe contains a non-positive ingredient quantity.');
                }
                $possibleServings = $requirement['active']
                    ? intdiv($availableMilli, $quantityMilli)
                    : 0;
                $servingLimits[] = $possibleServings;
                $requirement['available_servings'] = $possibleServings;

                if (!$requirement['active'] || $availableMilli < $quantityMilli) {
                    $unavailable = $requirement;
                    unset($unavailable['required_milliunits']);
                    $unavailableIngredients[] = $unavailable;
                }
                unset($requirement['required_milliunits']);
            }
            unset($requirement);
            $availableServings = min($servingLimits);
        } else {
            foreach ($requirements as &$requirement) {
                unset($requirement['required_milliunits']);
            }
            unset($requirement);
        }

        return [
            'variant_id' => $variantId,
            'product_name' => $variant['product_name'],
            'configured' => $configured,
            'active' => $active,
            'available' => $active && $configured && $availableServings !== null && $availableServings > 0,
            'available_servings' => $availableServings,
            'requirements' => array_values($requirements),
            'unavailable_ingredients' => $unavailableIngredients,
        ];
    }

    /** Read-only ingredient mappings for eligible POS add-ons; no prices or cost data. */
    public static function cartAddonRequirements(): array
    {
        $rows = get_db_connection()->query(
            'SELECT ai.addon_id, ai.ingredient_id, ai.quantity_per_serving, i.name, i.unit,
                    i.current_quantity, i.is_active, i.id AS ingredient_exists
             FROM addon_ingredients ai
             INNER JOIN addons a ON a.id = ai.addon_id AND a.is_active = 1
             LEFT JOIN ingredients i ON i.id = ai.ingredient_id
             ORDER BY ai.addon_id, ai.ingredient_id'
        )->fetchAll();
        $requirements = [];
        foreach ($rows as $row) {
            $requirements[(int) $row['addon_id']][] = self::availabilityComponent($row);
        }
        return $requirements;
    }

    public static function finishedGoods(
        int $warningThreshold = self::LOW_SERVING_WARNING_THRESHOLD
    ): array {
        if ($warningThreshold < 0) {
            throw new InvalidArgumentException('The low-stock serving threshold cannot be negative.');
        }

        $rows = [];
        $outOfStockCount = 0;
        $lowStockCount = 0;
        foreach (Catalog::variants(null, true) as $variant) {
            $availability = self::forVariant((int) $variant['id']);
            if (!$availability['configured']) {
                $status = 'recipe not configured';
            } elseif ((int) $availability['available_servings'] === 0) {
                $status = 'out of stock';
                $outOfStockCount++;
            } elseif ((int) $availability['available_servings'] <= $warningThreshold) {
                $status = 'low stock';
                $lowStockCount++;
            } else {
                $status = 'in stock';
            }

            $rows[] = $variant + [
                'availability' => $availability,
                'stock_status' => $status,
            ];
        }

        return [
            'rows' => $rows,
            'out_of_stock_count' => $outOfStockCount,
            'low_stock_count' => $lowStockCount,
            'warning_threshold' => $warningThreshold,
        ];
    }

    public static function validateOrderItems(array $items, ?PDO $pdo = null): array
    {
        $pdo ??= get_db_connection();
        if (!$pdo->inTransaction()) {
            throw new LogicException('Order stock validation requires an active transaction.');
        }
        if ($items === [] || count($items) > 50 || !array_is_list($items)) {
            throw new InvalidArgumentException('An order must contain between 1 and 50 product lines.');
        }

        $normalizedItems = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                throw new InvalidArgumentException('An order line is invalid.');
            }
            $variantId = filter_var($item['variant_id'] ?? null, FILTER_VALIDATE_INT);
            $quantity = filter_var($item['quantity'] ?? null, FILTER_VALIDATE_INT);
            if ($variantId === false || $variantId < 1 || $quantity === false || $quantity < 1 || $quantity > 99) {
                throw new InvalidArgumentException('A product or quantity in the order is invalid.');
            }
            $addonIds = $item['addon_ids'] ?? [];
            if (!is_array($addonIds) || !array_is_list($addonIds) || count($addonIds) > 25) {
                throw new InvalidArgumentException('Selected add-ons are invalid.');
            }
            $normalizedAddonIds = [];
            foreach ($addonIds as $addonId) {
                $addonId = filter_var($addonId, FILTER_VALIDATE_INT);
                if ($addonId === false || $addonId < 1 || isset($normalizedAddonIds[$addonId])) {
                    throw new InvalidArgumentException('A selected add-on is invalid or duplicated.');
                }
                $normalizedAddonIds[$addonId] = (int) $addonId;
            }
            sort($normalizedAddonIds, SORT_NUMERIC);
            $normalizedItems[] = [
                'variant_id' => (int) $variantId,
                'quantity' => (int) $quantity,
                'addon_ids' => $normalizedAddonIds,
            ];
        }
        usort(
            $normalizedItems,
            static fn (array $left, array $right): int =>
                [$left['variant_id'], $left['addon_ids']] <=> [$right['variant_id'], $right['addon_ids']]
        );

        CartRowLocks::acquire($pdo, $normalizedItems);
        $requirements = [];
        $variantQuery = $pdo->prepare(
            'SELECT v.id, v.product_id, v.recipe_is_complete, v.is_active AS variant_active,
                    p.category_id, p.is_active AS product_active
             FROM product_variants v
             INNER JOIN products p ON p.id = v.product_id
             WHERE v.id = :variant_id FOR UPDATE'
        );
        $recipeQuery = $pdo->prepare(
            'SELECT r.ingredient_id, r.quantity_per_serving, i.name, i.unit, i.is_active
             FROM recipes r
             LEFT JOIN ingredients i ON i.id = r.ingredient_id
             WHERE r.variant_id = :variant_id
             ORDER BY r.ingredient_id FOR UPDATE'
        );
        $addonSupportQuery = $pdo->prepare(
            'SELECT a.id
             FROM addons a
             WHERE a.id = :addon_id AND a.is_active = 1
               AND (
                   EXISTS (SELECT 1 FROM addon_products ap
                           WHERE ap.addon_id = a.id AND ap.product_id = :product_id)
                   OR (:category_id_check IS NOT NULL AND EXISTS (
                       SELECT 1 FROM addon_categories ac
                       WHERE ac.addon_id = a.id AND ac.category_id = :category_id_match
                   ))
               )'
        );
        $addonRecipeQuery = $pdo->prepare(
            'SELECT ai.ingredient_id, ai.quantity_per_serving, i.name, i.unit, i.is_active
             FROM addon_ingredients ai
             LEFT JOIN ingredients i ON i.id = ai.ingredient_id
             WHERE ai.addon_id = :addon_id
             ORDER BY ai.ingredient_id FOR UPDATE'
        );

        foreach ($normalizedItems as $item) {
            $variantQuery->execute(['variant_id' => $item['variant_id']]);
            $variant = $variantQuery->fetch();
            if (!$variant
                || (int) $variant['variant_active'] !== 1
                || (int) $variant['product_active'] !== 1
            ) {
                throw new InvalidArgumentException('An order contains an inactive or missing product variant.');
            }
            $recipeQuery->execute(['variant_id' => $item['variant_id']]);
            $recipe = $recipeQuery->fetchAll();
            if ((int) $variant['recipe_is_complete'] !== 1 || $recipe === []) {
                throw new InvalidArgumentException('An order contains a product with a missing or incomplete recipe.');
            }
            foreach ($recipe as $component) {
                if ((int) $component['is_active'] !== 1) {
                    throw new InvalidArgumentException('A product recipe is incomplete or uses a missing or inactive ingredient.');
                }
                self::addOrderRequirement(
                    $requirements,
                    (int) $component['ingredient_id'],
                    (string) $component['name'],
                    (string) $component['unit'],
                    (string) $component['quantity_per_serving'],
                    $item['quantity']
                );
            }

            foreach ($item['addon_ids'] as $addonId) {
                $addonSupportQuery->execute([
                    'addon_id' => $addonId,
                    'product_id' => $variant['product_id'],
                    'category_id_check' => $variant['category_id'],
                    'category_id_match' => $variant['category_id'],
                ]);
                if (!$addonSupportQuery->fetchColumn()) {
                    throw new InvalidArgumentException('An order contains an inactive add-on or one not supported by its product.');
                }
                $addonRecipeQuery->execute(['addon_id' => $addonId]);
                foreach ($addonRecipeQuery->fetchAll() as $component) {
                    if ((int) $component['is_active'] !== 1) {
                        throw new InvalidArgumentException('A selected add-on uses a missing or inactive ingredient.');
                    }
                    self::addOrderRequirement(
                        $requirements,
                        (int) $component['ingredient_id'],
                        (string) $component['name'],
                        (string) $component['unit'],
                        (string) $component['quantity_per_serving'],
                        $item['quantity']
                    );
                }
            }
        }

        if ($requirements === []) {
            throw new InvalidArgumentException('The order does not contain any configured ingredient requirements.');
        }
        ksort($requirements, SORT_NUMERIC);
        $lockIngredient = $pdo->prepare(
            'SELECT current_quantity, is_active FROM ingredients WHERE id = :ingredient_id FOR UPDATE'
        );
        foreach ($requirements as $ingredientId => &$requirement) {
            $lockIngredient->execute(['ingredient_id' => $ingredientId]);
            $stock = $lockIngredient->fetch();
            if (!$stock || (int) $stock['is_active'] !== 1) {
                throw new InvalidArgumentException('A required ingredient is no longer active.');
            }
            $availableMilliunits = self::milliunits((string) $stock['current_quantity']);
            if ($availableMilliunits < $requirement['required_milliunits']) {
                throw new InvalidArgumentException(
                    'Insufficient stock for ' . $requirement['name'] . ': '
                    . self::formatMilliunits($availableMilliunits) . ' ' . $requirement['unit']
                    . ' available, ' . self::formatMilliunits($requirement['required_milliunits']) . ' '
                    . $requirement['unit'] . ' required.'
                );
            }
            $requirement['available_quantity'] = self::formatMilliunits($availableMilliunits);
            $requirement['required_quantity'] = self::formatMilliunits($requirement['required_milliunits']);
            unset($requirement['required_milliunits']);
        }
        unset($requirement);

        return array_values($requirements);
    }

    private static function addOrderRequirement(
        array &$requirements,
        int $ingredientId,
        string $name,
        string $unit,
        string $quantityPerServing,
        int $servings
    ): void {
        try { $perServing = self::milliunits($quantityPerServing); }
        catch (RuntimeException $e) {
            throw new InvalidArgumentException('A product recipe contains an invalid ingredient quantity.');
        }
        if ($ingredientId < 1 || $perServing < 1) {
            throw new InvalidArgumentException('A product recipe is incomplete or contains an invalid ingredient quantity.');
        }
        $required = $perServing * $servings;
        if ($required > self::MAX_STOCK_MILLIUNITS) {
            throw new InvalidArgumentException('The order requires more ingredient stock than the supported limit.');
        }
        if (!isset($requirements[$ingredientId])) {
            $requirements[$ingredientId] = [
                'ingredient_id' => $ingredientId,
                'name' => $name,
                'unit' => $unit,
                'required_milliunits' => 0,
            ];
        }
        $combined = $requirements[$ingredientId]['required_milliunits'] + $required;
        if ($combined > self::MAX_STOCK_MILLIUNITS) {
            throw new InvalidArgumentException('The order requires more ingredient stock than the supported limit.');
        }
        $requirements[$ingredientId]['required_milliunits'] = $combined;
    }

    /** Keep invalid/missing components visible to Admins while making availability fail closed. */
    private static function availabilityComponent(array $row): array
    {
        $valid = true;
        $required = $available = 0;
        try {
            $required = self::milliunits((string) $row['quantity_per_serving']);
            $available = self::milliunits((string) ($row['current_quantity'] ?? ''));
        } catch (RuntimeException $e) { $valid = false; }
        $active = $row['ingredient_exists'] !== null && (int) $row['is_active'] === 1;
        return [
            'ingredient_id' => (int) $row['ingredient_id'],
            'name' => $row['name'] ?? 'Missing ingredient #' . (int) $row['ingredient_id'],
            'unit' => $row['unit'] ?? '—',
            'required_per_serving' => (string) $row['quantity_per_serving'],
            'required_milliunits' => $required,
            'available_quantity' => self::formatMilliunits($available),
            'active' => $active,
            'valid' => $valid && $active && (int) $row['ingredient_id'] > 0 && $required > 0,
        ];
    }

    private static function milliunits(string $quantity): int
    {
        if (!preg_match('/^\d{1,9}(?:\.\d{1,3})?$/D', $quantity)) {
            throw new RuntimeException('A stored ingredient quantity has an invalid format.');
        }
        [$whole, $fraction] = array_pad(explode('.', $quantity, 2), 2, '');

        return ((int) $whole * 1000) + (int) str_pad($fraction, 3, '0');
    }

    private static function formatMilliunits(int $quantity): string
    {
        return intdiv($quantity, 1000) . '.' . str_pad((string) ($quantity % 1000), 3, '0', STR_PAD_LEFT);
    }
}
