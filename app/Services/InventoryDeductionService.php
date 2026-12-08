<?php

declare(strict_types=1);

require_once __DIR__ . '/IngredientCostService.php';
require_once __DIR__ . '/CartRowLocks.php';

class InventoryDeductionService
{
    private const MAX_MILLIUNITS = 999999999999;
    private const MAX_LINE_QUANTITY = 1000000;

    /**
     * Call only after server-side order/payment validation, inside the payment transaction.
     * Any failure rolls that transaction back so payment and stock cannot partially commit.
     */
    public static function deductPaidOrder(
        PDO $pdo,
        string $orderReference,
        array $items,
        int $performedBy
    ): array {
        if (!$pdo->inTransaction()) {
            throw new LogicException('Inventory deduction requires the active payment transaction.');
        }

        try {
            $orderReference = trim($orderReference);
            if (!preg_match('/^[A-Za-z0-9._:-]{1,100}$/D', $orderReference)) {
                throw new InvalidArgumentException('A valid order reference is required for inventory deduction.');
            }
            if ($performedBy < 1) {
                throw new InvalidArgumentException('A valid cashier account is required for inventory deduction.');
            }
            if ($items === []) {
                throw new InvalidArgumentException('An order must contain at least one product.');
            }

            CartRowLocks::acquire($pdo, $items);
            $requirements = [];
            foreach ($items as $item) {
                if (!is_array($item)) {
                    throw new InvalidArgumentException('An order item is invalid.');
                }
                $variantId = self::positiveInteger($item['variant_id'] ?? null, 'product variant');
                $quantity = self::positiveInteger($item['quantity'] ?? null, 'product quantity');
                if ($quantity > self::MAX_LINE_QUANTITY) {
                    throw new InvalidArgumentException('The product quantity exceeds the supported limit.');
                }
                $addonIds = $item['addon_ids'] ?? [];
                if (!is_array($addonIds) || !array_is_list($addonIds)) {
                    throw new InvalidArgumentException('Selected add-ons are invalid.');
                }
                $normalizedAddonIds = [];
                foreach ($addonIds as $addonId) {
                    $id = self::positiveInteger($addonId, 'add-on');
                    if (isset($normalizedAddonIds[$id])) {
                        throw new InvalidArgumentException('An order line cannot select the same add-on more than once.');
                    }
                    $normalizedAddonIds[$id] = $id;
                }

                $variantQuery = $pdo->prepare(
                    'SELECT v.id, v.product_id, v.recipe_is_complete, v.is_active AS variant_active,
                            p.category_id, p.is_active AS product_active
                     FROM product_variants v
                     INNER JOIN products p ON p.id = v.product_id
                     WHERE v.id = :variant_id
                     FOR UPDATE'
                );
                $variantQuery->execute(['variant_id' => $variantId]);
                $variant = $variantQuery->fetch();
                if (!$variant
                    || (int) $variant['variant_active'] !== 1
                    || (int) $variant['product_active'] !== 1
                ) {
                    throw new InvalidArgumentException('An order contains an inactive or missing product variant.');
                }

                $recipeQuery = $pdo->prepare(
                    'SELECT ingredient_id, quantity_per_serving
                     FROM recipes
                     WHERE variant_id = :variant_id
                     ORDER BY ingredient_id
                     FOR UPDATE'
                );
                $recipeQuery->execute(['variant_id' => $variantId]);
                $recipe = $recipeQuery->fetchAll();
                if ((int) $variant['recipe_is_complete'] !== 1 || $recipe === []) {
                    throw new InvalidArgumentException('Checkout is blocked because a product recipe is missing or incomplete.');
                }
                foreach ($recipe as $component) {
                    self::addRequirement(
                        $requirements,
                        (int) $component['ingredient_id'],
                        (string) $component['quantity_per_serving'],
                        $quantity
                    );
                }

                foreach ($normalizedAddonIds as $addonId) {
                    $addonLock = $pdo->prepare(
                        'SELECT id FROM addons WHERE id = :addon_id AND is_active = 1 FOR UPDATE'
                    );
                    $addonLock->execute(['addon_id' => $addonId]);
                    if (!$addonLock->fetchColumn()) {
                        throw new InvalidArgumentException('An order contains an inactive or missing add-on.');
                    }

                    $support = $pdo->prepare(
                        'SELECT a.id
                         FROM addons a
                         WHERE a.id = :addon_id
                           AND (
                               EXISTS (SELECT 1 FROM addon_products ap
                                       WHERE ap.addon_id = a.id AND ap.product_id = :product_id)
                               OR (:category_id_check IS NOT NULL AND EXISTS (
                                   SELECT 1 FROM addon_categories ac
                                   WHERE ac.addon_id = a.id AND ac.category_id = :category_id_match
                               ))
                           )'
                    );
                    $support->execute([
                        'addon_id' => $addonId,
                        'product_id' => $variant['product_id'],
                        'category_id_check' => $variant['category_id'],
                        'category_id_match' => $variant['category_id'],
                    ]);
                    if (!$support->fetchColumn()) {
                        throw new InvalidArgumentException('An add-on is not supported by its selected product.');
                    }

                    $addonRecipe = $pdo->prepare(
                        'SELECT ingredient_id, quantity_per_serving
                         FROM addon_ingredients
                         WHERE addon_id = :addon_id
                         ORDER BY ingredient_id
                         FOR UPDATE'
                    );
                    $addonRecipe->execute(['addon_id' => $addonId]);
                    foreach ($addonRecipe->fetchAll() as $component) {
                        self::addRequirement(
                            $requirements,
                            (int) $component['ingredient_id'],
                            (string) $component['quantity_per_serving'],
                            $quantity
                        );
                    }
                }
            }

            if ($requirements === []) {
                throw new InvalidArgumentException('The order has no configured ingredient requirements.');
            }
            ksort($requirements, SORT_NUMERIC);

            $claim = $pdo->prepare(
                'INSERT INTO inventory_deduction_claims (order_reference, performed_by)
                 VALUES (:order_reference, :performed_by)'
            );
            $claim->execute([
                'order_reference' => $orderReference,
                'performed_by' => $performedBy,
            ]);

            $lockedIngredients = [];
            $lockIngredient = $pdo->prepare(
                'SELECT name, unit, current_quantity, is_active, average_unit_cost
                 FROM ingredients
                 WHERE id = :ingredient_id
                 FOR UPDATE'
            );
            foreach ($requirements as $ingredientId => $requiredMilliunits) {
                $lockIngredient->execute(['ingredient_id' => $ingredientId]);
                $ingredient = $lockIngredient->fetch();
                if (!$ingredient || (int) $ingredient['is_active'] !== 1) {
                    throw new InvalidArgumentException('An order recipe contains an inactive or missing ingredient.');
                }
                $availableMilliunits = self::milliunits((string) $ingredient['current_quantity']);
                if ($availableMilliunits < $requiredMilliunits) {
                    throw new InvalidArgumentException(
                        'Insufficient stock for ' . $ingredient['name'] . '. The order was not paid or deducted.'
                    );
                }
                $lockedIngredients[$ingredientId] = [
                    'name' => $ingredient['name'],
                    'unit' => $ingredient['unit'],
                    'available' => $availableMilliunits,
                    'average_unit_cost' => $ingredient['average_unit_cost'],
                ];
            }

            $update = $pdo->prepare(
                'UPDATE ingredients
                 SET current_quantity = :quantity
                 WHERE id = :ingredient_id AND current_quantity >= :minimum_quantity'
            );
            $movement = $pdo->prepare(
                'INSERT INTO ingredient_movements
                    (ingredient_id, movement_type, quantity, quantity_after, performed_by, notes, order_reference, unit_cost, total_cost)
                 VALUES (:ingredient_id, \'sale\', :quantity, :quantity_after, :performed_by, :notes, :order_reference, :unit_cost, :total_cost)'
            );

            $result = [];
            $ingredientCost = '0.000000000000000';
            $completeCost = true;
            foreach ($requirements as $ingredientId => $requiredMilliunits) {
                $quantityAfter = $lockedIngredients[$ingredientId]['available'] - $requiredMilliunits;
                $quantityText = self::formatMilliunits($requiredMilliunits);
                $afterText = self::formatMilliunits($quantityAfter);
                $unitCost = $lockedIngredients[$ingredientId]['average_unit_cost'];
                $usedCost = IngredientCostService::used($quantityText, $unitCost);
                if ($usedCost === null) { $completeCost = false; }
                else { $ingredientCost = bcadd($ingredientCost, $usedCost, 15); }
                $update->execute([
                    'quantity' => $afterText,
                    'ingredient_id' => $ingredientId,
                    'minimum_quantity' => $quantityText,
                ]);
                if ($update->rowCount() !== 1) {
                    throw new RuntimeException('Inventory changed unexpectedly while deducting a paid order.');
                }

                $movement->execute([
                    'ingredient_id' => $ingredientId,
                    'quantity' => $quantityText,
                    'quantity_after' => $afterText,
                    'performed_by' => $performedBy,
                    'notes' => 'Paid order inventory deduction',
                    'unit_cost' => $unitCost,
                    'total_cost' => $usedCost,
                    'order_reference' => $orderReference,
                ]);
                $result[] = [
                    'ingredient_id' => $ingredientId,
                    'name' => $lockedIngredients[$ingredientId]['name'],
                    'unit' => $lockedIngredients[$ingredientId]['unit'],
                    'quantity' => $quantityText,
                    'quantity_after' => $afterText,
                ];
            }

            // Same claim/transaction as stock and payment: retries cannot insert another snapshot.
            $snapshot = $pdo->prepare('UPDATE inventory_deduction_claims SET ingredient_cost=?, cost_recorded_at=CURRENT_TIMESTAMP WHERE order_reference=? AND cost_recorded_at IS NULL');
            $snapshot->execute([$completeCost ? $ingredientCost : null, $orderReference]);
            if ($snapshot->rowCount() !== 1) { throw new RuntimeException('Ingredient cost snapshot could not be finalized.'); }

            return $result;
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    private static function addRequirement(
        array &$requirements,
        int $ingredientId,
        string $perServingInput,
        int $servings
    ): void {
        $perServing = self::milliunits($perServingInput);
        if ($ingredientId < 1 || $perServing < 1 || $perServing > intdiv(self::MAX_MILLIUNITS, $servings)) {
            throw new InvalidArgumentException('A recipe ingredient quantity is invalid or exceeds the supported limit.');
        }
        $total = $perServing * $servings;
        $current = $requirements[$ingredientId] ?? 0;
        if ($current > self::MAX_MILLIUNITS - $total) {
            throw new InvalidArgumentException('The order ingredient total exceeds the supported stock limit.');
        }
        $requirements[$ingredientId] = $current + $total;
    }

    private static function positiveInteger(mixed $value, string $label): int
    {
        $integer = filter_var($value, FILTER_VALIDATE_INT);
        if ($integer === false || $integer < 1) {
            throw new InvalidArgumentException('A valid ' . $label . ' is required.');
        }

        return $integer;
    }

    private static function milliunits(string $quantity): int
    {
        if (!preg_match('/^\d{1,9}(?:\.\d{1,3})?$/D', $quantity)) {
            throw new InvalidArgumentException('A recipe quantity has an invalid format.');
        }
        [$whole, $fraction] = array_pad(explode('.', $quantity, 2), 2, '');

        return ((int) $whole * 1000) + (int) str_pad($fraction, 3, '0');
    }

    private static function formatMilliunits(int $quantity): string
    {
        return intdiv($quantity, 1000) . '.' . str_pad((string) ($quantity % 1000), 3, '0', STR_PAD_LEFT);
    }
}
