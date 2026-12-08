<?php

declare(strict_types=1);

require_once __DIR__ . '/../Services/IngredientCostService.php';
require_once __DIR__ . '/../Services/IngredientInputException.php';
require_once __DIR__ . '/../Services/RestockRequestService.php';

class Inventory
{
    public static function ingredients(string $search = '', bool $activeOnly = false): array
    {
        $sql = 'SELECT id, name, unit, current_quantity, minimum_quantity, is_active,
                    CASE
                        WHEN current_quantity <= 0 THEN \'out of stock\'
                        WHEN current_quantity <= minimum_quantity THEN \'low stock\'
                        ELSE \'in stock\'
                    END AS stock_status
                FROM ingredients
                WHERE (:search = \'\' OR name LIKE :name_search)';
        if ($activeOnly) {
            $sql .= ' AND is_active = 1';
        }
        $sql .= ' ORDER BY name COLLATE utf8mb4_unicode_ci, id';

        $stmt = get_db_connection()->prepare($sql);
        $term = trim($search);
        $stmt->execute([
            'search' => $term,
            'name_search' => '%' . $term . '%',
        ]);

        return $stmt->fetchAll();
    }

    public static function ingredient(int $id): ?array
    {
        $stmt = get_db_connection()->prepare('SELECT * FROM ingredients WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $id]);
        $ingredient = $stmt->fetch();

        return $ingredient ?: null;
    }

    public static function lowStock(): array
    {
        return get_db_connection()->query(
            'SELECT id, name, unit, current_quantity, minimum_quantity,
                CASE WHEN current_quantity <= 0 THEN \'out of stock\' ELSE \'low stock\' END AS stock_status
             FROM ingredients
             WHERE is_active = 1 AND current_quantity <= minimum_quantity
             ORDER BY current_quantity ASC, name'
        )->fetchAll();
    }

    public static function lowStockCount(): int
    {
        return (int) get_db_connection()->query(
            'SELECT COUNT(*) FROM ingredients
             WHERE is_active = 1 AND current_quantity <= minimum_quantity'
        )->fetchColumn();
    }

    /** Strict request boundary for Add Ingredient; validate every required field before any insert. */
    public static function createIngredient(array $input, int $userId): int
    {
        $errors = [];
        $values = [];
        $labels = ['name' => 'Ingredient Name', 'unit' => 'Unit',
            'current_quantity' => 'Initial Quantity', 'initial_purchase_cost' => 'Purchase Cost',
            'minimum_quantity' => 'Minimum Stock Threshold'];
        foreach ($labels as $key => $label) {
            $raw = $input[$key] ?? null;
            if ($raw === null || (is_string($raw) && trim($raw) === '')) {
                $errors[$key] = $key === 'unit' ? 'Please select a unit.' : $label . ' is required.';
                continue;
            }
            if (!is_string($raw)) {
                $errors[$key] = in_array($key, ['current_quantity','initial_purchase_cost','minimum_quantity'], true)
                    ? $label . ' must be 0 or greater.' : $label . ' is invalid.';
                continue;
            }
            $values[$key] = trim($raw);
        }
        if (isset($values['name']) && mb_strlen($values['name']) > 150) {
            $errors['name'] = 'Ingredient Name must be 150 characters or fewer.';
        }
        if (isset($values['unit']) && !in_array($values['unit'], ['g','kg','mL','L','pcs'], true)) {
            $errors['unit'] = 'Please select a valid unit.';
        }
        foreach (['current_quantity','minimum_quantity'] as $key) {
            if (!isset($values[$key])) { continue; }
            try { $values[$key] = self::quantity($values[$key], false, $labels[$key]); }
            catch (InvalidArgumentException $e) { $errors[$key] = $labels[$key] . ' must be 0 or greater, with at most 3 decimal places.'; }
        }
        if (isset($values['initial_purchase_cost'])) {
            try {
                // Validate cost format independently, even when quantity is missing/invalid.
                $values['initial_purchase_cost'] = IngredientCostService::purchase($values['initial_purchase_cost'], '1.000', true);
            } catch (InvalidArgumentException $e) {
                $errors['initial_purchase_cost'] = 'Purchase Cost must be 0 or greater, with at most 2 decimal places.';
            }
        }
        // An explicitly supplied numeric cost may be zero; missing cost is always rejected above.
        if (isset($values['current_quantity'], $values['initial_purchase_cost'])
            && !isset($errors['current_quantity']) && !isset($errors['initial_purchase_cost'])) {
            try { IngredientCostService::purchase($values['initial_purchase_cost'], $values['current_quantity'], true); }
            catch (InvalidArgumentException $e) { $errors['initial_purchase_cost'] = $e->getMessage(); }
        }
        if ($errors !== []) { throw new IngredientInputException($errors); }
        return self::saveIngredient(0, $values['name'], $values['unit'], $values['current_quantity'],
            $values['minimum_quantity'], $userId, $values['initial_purchase_cost'], true);
    }

    public static function saveIngredient(
        int $id,
        string $name,
        string $unit,
        string $currentQuantityInput,
        string $minimumQuantityInput,
        int $userId = 0,
        ?string $initialPurchaseCostInput = null,
        bool $allowZeroCost = false,
        ?string $currentStockCostInput = null,
        bool $allowZeroCurrentCost = false
    ): int {
        $name = trim($name);
        $unit = trim($unit);
        if ($name === '' || mb_strlen($name) > 150) {
            throw new InvalidArgumentException('Ingredient names must contain 1 to 150 characters.');
        }
        $supportedUnits = ['g', 'kg', 'mL', 'L', 'pcs'];
        if (!in_array($unit, $supportedUnits, true) && ($id < 1 || mb_strlen($unit) > 30 || $unit === '')) {
            throw new InvalidArgumentException('Choose a supported measurement unit: g, kg, mL, L, or pcs.');
        }
        $minimumQuantity = self::quantity($minimumQuantityInput, false, 'Minimum-stock threshold');

        $pdo = get_db_connection();
        if ($id > 0) {
            $pdo->beginTransaction();
            try {
                $existingQuery = $pdo->prepare('SELECT * FROM ingredients WHERE id = :id FOR UPDATE');
                $existingQuery->execute(['id' => $id]);
                $existing = $existingQuery->fetch();
                if (!$existing) {
                    throw new InvalidArgumentException('The selected ingredient was not found.');
                }
                self::assertUniqueIngredientName($pdo, $name, $id);
                $unit = self::assertSafeUnitChange($pdo, $id, $existing, $unit);

                $stmt = $pdo->prepare(
                    'UPDATE ingredients SET name = :name, unit = :unit, minimum_quantity = :minimum_quantity
                     WHERE id = :id'
                );
                $stmt->execute([
                    'name' => $name,
                    'unit' => $unit,
                    'minimum_quantity' => $minimumQuantity,
                    'id' => $id,
                ]);
                if ($currentStockCostInput !== null && trim($currentStockCostInput) !== '') {
                    // Reuse the audited cost service inside this ingredient-edit transaction.
                    IngredientCostService::setCurrentStockCost($id, $userId, $currentStockCostInput, $allowZeroCurrentCost);
                }
                $pdo->commit();

                return $id;
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $exception;
            }
        }

        if (!in_array($unit, $supportedUnits, true)) {
            throw new InvalidArgumentException('Choose a supported measurement unit: g, kg, mL, L, or pcs.');
        }
        $initialQuantity = self::quantity($currentQuantityInput, false, 'Initial quantity');
        // NULL is reserved for legacy internal callers; Admin forms require an explicit purchase amount.
        $purchaseCost = $initialPurchaseCostInput === null ? null
            : IngredientCostService::purchase($initialPurchaseCostInput, $initialQuantity, $allowZeroCost);
        $averageCost = IngredientCostService::average($initialQuantity, $purchaseCost);
        if ((float) $initialQuantity > 0 && $userId < 1) {
            throw new InvalidArgumentException('Sign in again before recording initial ingredient stock.');
        }

        $pdo->beginTransaction();
        try {
            self::assertUniqueIngredientName($pdo, $name);
            $stmt = $pdo->prepare(
                'INSERT INTO ingredients (name, unit, current_quantity, minimum_quantity, average_unit_cost)
                 VALUES (:name, :unit, :current_quantity, :minimum_quantity, :average_cost)'
            );
            $stmt->execute([
                'name' => $name,
                'unit' => $unit,
                'current_quantity' => $initialQuantity,
                'average_cost' => $averageCost,
                'minimum_quantity' => $minimumQuantity,
            ]);
            $ingredientId = (int) $pdo->lastInsertId();

            if ((float) $initialQuantity > 0) {
                $movement = $pdo->prepare(
                    'INSERT INTO ingredient_movements
                        (ingredient_id, movement_type, quantity, quantity_after, performed_by, notes, purchase_cost, unit_cost, total_cost)
                     VALUES (:ingredient_id, \'restock\', :quantity, :quantity_after, :performed_by, :notes, :purchase_cost, :unit_cost, :total_cost)'
                );
                $movement->execute([
                    'ingredient_id' => $ingredientId,
                    'quantity' => $initialQuantity,
                    'quantity_after' => $initialQuantity,
                    'performed_by' => $userId,
                    'notes' => 'Initial stock on ingredient creation',
                    'purchase_cost' => $purchaseCost,
                    'unit_cost' => $averageCost,
                    'total_cost' => $purchaseCost,
                ]);
            }
            $pdo->commit();

            return $ingredientId;
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    private static function assertUniqueIngredientName(PDO $pdo, string $name, ?int $excludeId = null): void
    {
        $query = $pdo->prepare(
            'SELECT id FROM ingredients
             WHERE LOWER(name) = LOWER(:name) AND (:exclude_id IS NULL OR id <> :exclude_id)
             LIMIT 1'
        );
        $query->execute([
            'name' => $name,
            'exclude_id' => $excludeId,
        ]);
        if ($query->fetchColumn()) {
            throw new InvalidArgumentException('An ingredient with this name already exists. Names are case-insensitive.');
        }
    }

    /** Called with the ingredient row already locked by saveIngredient's transaction. */
    private static function assertSafeUnitChange(PDO $pdo, int $ingredientId, array $existing, string $newUnit): string
    {
        $currentUnit = (string) $existing['unit'];
        $normalizedUnit = mb_strtolower(trim($newUnit));
        if (mb_strtolower(trim($currentUnit)) === $normalizedUnit) {
            // Keep the saved spelling: a case/whitespace alias must not rewrite history's unit label.
            return $currentUnit;
        }
        $supportedUnits = ['g'=>'g', 'kg'=>'kg', 'ml'=>'mL', 'l'=>'L', 'pcs'=>'pcs'];
        if (!isset($supportedUnits[$normalizedUnit])) {
            throw new InvalidArgumentException('Choose a supported measurement unit: g, kg, mL, L, or pcs.');
        }

        // Stock, thresholds and even a configured zero unit cost are unit-dependent saved values.
        $hasSavedValues = bccomp((string) $existing['current_quantity'], '0', 3) !== 0
            || bccomp((string) $existing['minimum_quantity'], '0', 3) !== 0
            || $existing['average_unit_cost'] !== null;
        $references = $pdo->prepare(
            'SELECT
                EXISTS (SELECT 1 FROM recipes WHERE ingredient_id = :recipe_id)
                OR EXISTS (SELECT 1 FROM addon_ingredients WHERE ingredient_id = :addon_id)
                OR EXISTS (SELECT 1 FROM ingredient_movements WHERE ingredient_id = :movement_id)
                OR EXISTS (SELECT 1 FROM ingredient_cost_adjustments WHERE ingredient_id = :cost_id)'
        );
        $references->execute([
            'recipe_id' => $ingredientId,
            'addon_id' => $ingredientId,
            'movement_id' => $ingredientId,
            'cost_id' => $ingredientId,
        ]);
        if ($hasSavedValues || (int) $references->fetchColumn() === 1) {
            throw new IngredientInputException([
                'unit' => 'Unit cannot be changed because this ingredient already has stock, recipe usage, or inventory history.'
            ]);
        }
        return $supportedUnits[$normalizedUnit];
    }

    public static function setIngredientActive(int $id, bool $active): void
    {
        if ($id < 1) {
            throw new InvalidArgumentException('The selected ingredient is invalid.');
        }
        $stmt = get_db_connection()->prepare('UPDATE ingredients SET is_active = :active WHERE id = :id');
        $stmt->execute(['active' => (int) $active, 'id' => $id]);
        if ($stmt->rowCount() === 0) {
            $exists = get_db_connection()->prepare('SELECT 1 FROM ingredients WHERE id = :id');
            $exists->execute(['id' => $id]);
            if (!$exists->fetchColumn()) {
                throw new InvalidArgumentException('The selected ingredient was not found.');
            }
        }
    }

    public static function restock(int $ingredientId, string $quantityInput, int $userId, string $notes, ?string $purchaseCostInput = null, bool $allowZeroCost = false, ?string $requestToken = null, ?string $sessionSecret = null): int
    {
        $quantity = self::quantity($quantityInput, true, 'Restock quantity');
        $purchaseCost = $purchaseCostInput === null ? null : IngredientCostService::purchase($purchaseCostInput, $quantity, $allowZeroCost);
        $incomingCost = IngredientCostService::average($quantity, $purchaseCost);
        $notes = trim($notes);
        if (mb_strlen($notes) > 255) {
            throw new InvalidArgumentException('Restock notes cannot exceed 255 characters.');
        }
        if ($ingredientId < 1 || $userId < 1) {
            throw new InvalidArgumentException('Select an ingredient and sign in again before restocking.');
        }

        $pdo = get_db_connection();
        // Older internal CLI callers remain supported; every HTTP mutation requires a token.
        if ($requestToken === null && PHP_SAPI !== 'cli') {
            throw new InvalidArgumentException('A restock request token is required.');
        }
        UserAccess::requirePermission($userId, 'inventory');
        $requestHash = $requestToken === null ? null : hash('sha256', $requestToken);
        $sessionHash = hash('sha256', $sessionSecret ?? '');
        $payloadHash = hash('sha256', json_encode([$ingredientId, $quantity, $purchaseCost, $notes], JSON_THROW_ON_ERROR));
        if ($requestToken !== null) {
            RestockRequestService::verify($requestToken, $sessionSecret ?? '', $userId);
        }
        $pdo->beginTransaction();
        try {
            if ($requestHash !== null) {
                // Unique-key insert waits for an in-flight identical request to commit/rollback.
                $claim = $pdo->prepare('INSERT INTO inventory_restock_requests
                    (request_token, actor_user_id, session_hash, payload_hash, ingredient_id)
                    VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE request_token = request_token');
                $claim->execute([$requestHash, $userId, $sessionHash, $payloadHash, $ingredientId]);
                $request = $pdo->prepare('SELECT * FROM inventory_restock_requests WHERE request_token = ? FOR UPDATE');
                $request->execute([$requestHash]);
                $savedRequest = $request->fetch();
                if ((int)$savedRequest['actor_user_id'] !== $userId || !hash_equals($savedRequest['session_hash'], $sessionHash)
                    || !hash_equals($savedRequest['payload_hash'], $payloadHash)) {
                    throw new InvalidArgumentException('Restock request token was already used for a different request.');
                }
                if ($savedRequest['result_movement_id'] !== null) {
                    $pdo->commit();
                    return (int)$savedRequest['result_movement_id'];
                }
            }
            $stmt = $pdo->prepare(
                'SELECT current_quantity, average_unit_cost FROM ingredients WHERE id = :id AND is_active = 1 FOR UPDATE'
            );
            $stmt->execute(['id' => $ingredientId]);
            $currentIngredient = $stmt->fetch();
            $currentQuantity = $currentIngredient['current_quantity'] ?? false;
            if ($currentQuantity === false) {
                throw new InvalidArgumentException('Select an active ingredient to restock.');
            }

            $currentMilli = self::milliunits((string) $currentQuantity);
            $restockMilli = self::milliunits($quantity);
            $updatedMilli = $currentMilli + $restockMilli;
            if ($updatedMilli > 999999999999) {
                throw new InvalidArgumentException('The resulting stock amount exceeds the supported limit.');
            }
            $updatedQuantity = self::formatMilliunits($updatedMilli);
            $averageCost = IngredientCostService::weighted((string)$currentQuantity, $currentIngredient['average_unit_cost'], $quantity, $purchaseCost);

            $update = $pdo->prepare(
                'UPDATE ingredients SET current_quantity = :quantity, average_unit_cost = :average_cost WHERE id = :id'
            );
            $update->execute([
                'quantity' => $updatedQuantity,
                'average_cost' => $averageCost,
                'id' => $ingredientId,
            ]);

            $movement = $pdo->prepare(
                'INSERT INTO ingredient_movements
                    (ingredient_id, movement_type, quantity, quantity_after, performed_by, notes, purchase_cost, unit_cost, total_cost)
                 VALUES (:ingredient_id, \'restock\', :quantity, :quantity_after, :performed_by, :notes, :purchase_cost, :unit_cost, :total_cost)'
            );
            $movement->execute([
                'ingredient_id' => $ingredientId,
                'quantity' => $quantity,
                'quantity_after' => $updatedQuantity,
                'performed_by' => $userId,
                'notes' => $notes !== '' ? $notes : null,
                'purchase_cost' => $purchaseCost,
                'unit_cost' => $incomingCost,
                'total_cost' => $purchaseCost,
            ]);
            $movementId = (int)$pdo->lastInsertId();
            if ($requestHash !== null) {
                $result = $pdo->prepare('UPDATE inventory_restock_requests SET result_movement_id = ? WHERE request_token = ?');
                $result->execute([$movementId, $requestHash]);
            }
            $pdo->commit();
            return $movementId;
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    public static function restockHistory(int $limit = 100, int $offset = 0, array $hiddenIds = []): array
    {
        $account = UserAccess::requirePermission((int)($_SESSION['user_id'] ?? 0), 'inventory');
        $ownRecords = !UserAccess::hasAllRecords($account);
        $limit = max(1, min($limit, 100));
        $offset = max(0, $offset);
        $visibility = $hiddenIds === [] ? '' : ' AND m.id NOT IN (' . implode(',', array_map('intval', $hiddenIds)) . ')';
        $stmt = get_db_connection()->prepare(
            'SELECT m.id, m.quantity, m.quantity_after, m.notes, m.created_at, m.purchase_cost, m.unit_cost,
                    i.name AS ingredient_name, i.unit, u.full_name AS performed_by_name
             FROM ingredient_movements m
             INNER JOIN ingredients i ON i.id = m.ingredient_id
             INNER JOIN users u ON u.id = m.performed_by
             WHERE m.movement_type = \'restock\'' . $visibility . ($ownRecords ? ' AND m.performed_by = :viewer_id' : '') . '
             ORDER BY m.created_at DESC, m.id DESC
             LIMIT :limit OFFSET :offset'
        );
        $stmt->bindValue('limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue('offset', $offset, PDO::PARAM_INT);
        if ($ownRecords) { $stmt->bindValue('viewer_id', (int)$account['id'], PDO::PARAM_INT); }
        $stmt->execute();

        return $stmt->fetchAll();
    }

    public static function restockCount(array $hiddenIds = []): int
    {
        $account = UserAccess::requirePermission((int)($_SESSION['user_id'] ?? 0), 'inventory');
        $ownRecords = !UserAccess::hasAllRecords($account);
        $visibility = $hiddenIds === [] ? '' : ' AND id NOT IN (' . implode(',', array_map('intval', $hiddenIds)) . ')';
        $query = get_db_connection()->prepare('SELECT COUNT(*) FROM ingredient_movements WHERE movement_type = \'restock\''
            . $visibility . ($ownRecords ? ' AND performed_by = ?' : ''));
        $query->execute($ownRecords ? [(int)$account['id']] : []);
        return (int)$query->fetchColumn();
    }

    public static function recipes(): array
    {
        return get_db_connection()->query(
            'SELECT r.variant_id, r.ingredient_id, r.quantity_per_serving,
                    i.name AS ingredient_name, i.unit, p.name AS product_name,
                    v.size, v.flavor
             FROM recipes r
             INNER JOIN ingredients i ON i.id = r.ingredient_id
             INNER JOIN product_variants v ON v.id = r.variant_id
             INNER JOIN products p ON p.id = v.product_id
             ORDER BY r.variant_id, i.name'
        )->fetchAll();
    }

    public static function recipeForVariant(int $variantId): array
    {
        $stmt = get_db_connection()->prepare(
            'SELECT r.ingredient_id, r.quantity_per_serving, i.name AS ingredient_name, i.unit
             FROM recipes r
             INNER JOIN ingredients i ON i.id = r.ingredient_id
             WHERE r.variant_id = :variant_id
             ORDER BY i.name'
        );
        $stmt->execute(['variant_id' => $variantId]);

        return $stmt->fetchAll();
    }

    public static function saveRecipe(
        int $variantId,
        array $ingredientInputs,
        bool $markComplete = false
    ): void
    {
        if ($variantId < 1) {
            throw new InvalidArgumentException('Select a product variant for this recipe.');
        }

        $components = [];
        foreach ($ingredientInputs as $ingredientId => $quantityInput) {
            if (!is_scalar($quantityInput)) {
                throw new InvalidArgumentException('Recipe ingredient quantities are invalid.');
            }
            if (trim((string) $quantityInput) === '') {
                continue;
            }
            $ingredientId = filter_var($ingredientId, FILTER_VALIDATE_INT);
            if (!$ingredientId || $ingredientId < 1) {
                throw new InvalidArgumentException('A recipe ingredient selection is invalid.');
            }
            $components[(int) $ingredientId] = self::quantity(
                (string) $quantityInput,
                true,
                'Recipe ingredient quantity'
            );
        }

        if ($markComplete && $components === []) {
            throw new InvalidArgumentException('A complete recipe must contain at least one ingredient.');
        }

        $pdo = get_db_connection();
        $pdo->beginTransaction();
        try {
            $variant = $pdo->prepare('SELECT 1 FROM product_variants WHERE id = :id FOR UPDATE');
            $variant->execute(['id' => $variantId]);
            if (!$variant->fetchColumn()) {
                throw new InvalidArgumentException('The selected product variant was not found.');
            }

            $ingredient = $pdo->prepare(
                'SELECT is_active FROM ingredients WHERE id = :id FOR UPDATE'
            );
            foreach ($components as $ingredientId => $quantity) {
                $ingredient->execute(['id' => $ingredientId]);
                $isActive = $ingredient->fetchColumn();
                if ($isActive === false) {
                    throw new InvalidArgumentException('One of the selected recipe ingredients was not found.');
                }
                if ($markComplete && (int) $isActive !== 1) {
                    throw new InvalidArgumentException('A complete recipe cannot use an inactive ingredient.');
                }
            }

            $delete = $pdo->prepare('DELETE FROM recipes WHERE variant_id = :variant_id');
            $delete->execute(['variant_id' => $variantId]);

            $insert = $pdo->prepare(
                'INSERT INTO recipes (variant_id, ingredient_id, quantity_per_serving)
                 VALUES (:variant_id, :ingredient_id, :quantity)'
            );
            foreach ($components as $ingredientId => $quantity) {
                $insert->execute([
                    'variant_id' => $variantId,
                    'ingredient_id' => $ingredientId,
                    'quantity' => $quantity,
                ]);
            }
            $updateVariant = $pdo->prepare(
                'UPDATE product_variants SET recipe_is_complete = :is_complete WHERE id = :id'
            );
            $updateVariant->execute([
                'is_complete' => (int) $markComplete,
                'id' => $variantId,
            ]);
            $pdo->commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    private static function quantity(string $value, bool $positive, string $label): string
    {
        $value = trim($value);
        if (!preg_match('/^\d{1,9}(?:\.\d{1,3})?$/D', $value)) {
            throw new InvalidArgumentException($label . ' must be a non-negative number with at most 3 decimal places.');
        }
        [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '');
        $whole = (string) (int) $whole;
        $fraction = str_pad($fraction, 3, '0');
        if ($positive && (int) ($whole . $fraction) === 0) {
            throw new InvalidArgumentException($label . ' must be greater than zero.');
        }

        return $whole . '.' . $fraction;
    }

    private static function milliunits(string $quantity): int
    {
        [$whole, $fraction] = explode('.', $quantity, 2);

        return ((int) $whole * 1000) + (int) $fraction;
    }

    private static function formatMilliunits(int $quantity): string
    {
        return intdiv($quantity, 1000) . '.' . str_pad((string) ($quantity % 1000), 3, '0', STR_PAD_LEFT);
    }
}
