<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e($title) ?> | <?= e(APP_NAME) ?></title>
    <link rel="stylesheet" href="<?= app_url('assets/css/global.css') ?>">
    <link rel="stylesheet" href="<?= app_url('assets/css/phase2.css') ?>">
    <link rel="stylesheet" href="<?= app_url('assets/css/ingredient-costing.css?v=' . filemtime(APP_ROOT . '/public/assets/css/ingredient-costing.css')) ?>">
</head>
<body class="dashboard-body admin-body">
    <?php require APP_ROOT . '/app/Views/components/app_shell_start.php'; ?>
        <header class="topbar">
            <div><p class="eyebrow">Stock control</p><h1>Inventory Management</h1></div>
            <?php if (in_array('dashboard', $_SESSION['user_permissions'] ?? [], true)): ?><div class="topbar-actions"><a class="small-button" href="<?= app_url(($_SESSION['user_role'] ?? 'admin').'/dashboard') ?>">Dashboard</a></div><?php endif; ?>
        </header>
        <div class="app-page-content">
        <?php require APP_ROOT . '/app/Views/components/flash.php'; ?>

        <div class="restock-notice" data-restock-notice role="status" hidden></div>
        <section class="dashboard-grid inventory-summary" aria-label="Inventory status summary">
            <article class="stat-card">
                <span class="stat-label">Out of Stock</span>
                <p class="inventory-summary-count"><?= (int) $outOfStockCount ?></p>
                <p class="muted-copy"><?= (int) $rawOutOfStockCount ?> raw material(s), <?= (int) $finishedGoods['out_of_stock_count'] ?> finished good(s)</p>
            </article>
            <article class="stat-card">
                <span class="stat-label">Low Stock</span>
                <p class="inventory-summary-count"><?= (int) $lowStockCount ?></p>
                <p class="muted-copy"><?= (int) $rawLowStockCount ?> raw material(s), <?= (int) $finishedGoods['low_stock_count'] ?> finished good(s)</p>
            </article>
        </section>

        <section class="panel-section inventory-list-panel" id="raw-materials">
            <div class="panel-header">
                <div>
                    <h2>Ingredients</h2>
                  
                </div>
                <button class="primary-button" type="button" id="open-add-ingredient">Add Ingredient</button>
            </div>
            <form method="get" action="<?= app_url('admin/inventory') ?>" class="inline-form ingredient-search-form">
                <label for="ingredient-search">Search ingredients</label>
                <input id="ingredient-search" type="search" name="q" value="<?= e($ingredientSearch) ?>" placeholder="Search raw materials">
                <button class="small-button" type="submit">Search</button>
                <?php if ($ingredientSearch !== ''): ?><a class="small-button" href="<?= app_url('admin/inventory#raw-materials') ?>">Clear</a><?php endif; ?>
            </form>
            <p class="muted-copy" data-ingredient-count><?= count($ingredients) ?> ingredient(s)<?= $ingredientSearch !== '' ? ' matching “' . e($ingredientSearch) . '”' : '' ?></p>
            <div class="table-shell inventory-table-shell inventory-list-scroll" role="region" aria-label="Ingredients list" tabindex="0">
                <table class="data-table raw-materials-table">
                    <colgroup><col class="raw-col-name"><col class="raw-col-quantity"><col class="raw-col-unit"><col class="raw-col-minimum"><col><col><col class="raw-col-status"><col class="raw-col-actions"></colgroup>
                    <thead><tr><th>Material</th><th>Available Quantity</th><th>Unit</th><th>Minimum</th><th>Average Unit Cost</th><th>Inventory Value</th><th>Status</th><th>Actions</th></tr></thead>
                    <tbody>
                    <?php foreach ($ingredients as $ingredient): ?>
                        <tr>
                            <td><strong class="ingredient-name"><?= e($ingredient['name']) ?></strong></td>
                            <td><?= number_format((float) $ingredient['current_quantity'], 3) ?></td>
                            <td><?= e($ingredient['unit']) ?></td>
                            <td><?= number_format((float) $ingredient['minimum_quantity'], 3) ?></td>
                            <td><?= e(IngredientCostService::money($ingredientCosts[(int)$ingredient['id']]['average_unit_cost'],true)) ?><?php if ($ingredientCosts[(int)$ingredient['id']]['average_unit_cost']!==null): ?><span class="table-subtext">per <?= e($ingredient['unit']) ?></span><?php endif; ?></td>
                            <td><?= e(IngredientCostService::money($ingredientCosts[(int)$ingredient['id']]['inventory_value'])) ?></td>
                            <td><span class="status-badge <?= (int) $ingredient['is_active'] !== 1 || $ingredient['stock_status'] === 'out of stock' ? 'status-inactive' : ($ingredient['stock_status'] === 'low stock' ? 'status-warning' : 'status-active') ?>"><?= (int) $ingredient['is_active'] === 1 ? e($ingredient['stock_status']) : 'inactive' ?></span></td>
                            <td class="action-cell inventory-actions">
                                <a class="small-button" href="<?= app_url('admin/inventory?ingredient=' . (int) $ingredient['id'] . '&edit=1#raw-materials') ?>">Edit</a>
                                <?php if ((int)$ingredient['is_active'] === 1): ?><a class="small-button" href="<?= app_url('admin/inventory?restock='.(int)$ingredient['id'].'#restock-dialog') ?>" data-restock-ingredient="<?= (int) $ingredient['id'] ?>">Restock</a><?php endif; ?>
                                <form method="post" action="<?= app_url('admin/ingredients/status') ?>">
                                    <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                                    <input type="hidden" name="ingredient_id" value="<?= (int) $ingredient['id'] ?>">
                                    <input type="hidden" name="active" value="<?= (int) $ingredient['is_active'] === 1 ? '0' : '1' ?>">
                                    <button class="small-button" type="submit"><?= (int) $ingredient['is_active'] === 1 ? 'Deactivate' : 'Activate' ?></button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (!$ingredients): ?><tr><td colspan="8"><?= $ingredientSearch !== '' ? 'No ingredients match this search.' : 'No ingredients configured.' ?></td></tr><?php endif; ?>
                    </tbody>
                </table>
            </div>

            <?php
            $modalIngredientId = (int) ($ingredientFormValues['ingredient_id'] ?? $editingIngredient['id'] ?? 0);
            $modalIngredient = $editingIngredient ?? [];
            $modalName = $ingredientFormValues['name'] ?? $modalIngredient['name'] ?? '';
            $modalUnit = $ingredientFormValues['unit'] ?? $modalIngredient['unit'] ?? '';
            $modalQuantity = $ingredientFormValues['current_quantity'] ?? '';
            $modalMinimum = $ingredientFormValues['minimum_quantity'] ?? $modalIngredient['minimum_quantity'] ?? '';
            $ingredientFieldErrors = $ingredientFieldErrors ?? [];
            $ingredientErrorAttributes = static fn(string $field): string => 'aria-describedby="ingredient-error-' . $field . '" aria-invalid="' . (isset($ingredientFieldErrors[$field]) ? 'true' : 'false') . '"';
            $supportedUnits = ['g', 'kg', 'mL', 'L', 'pcs'];
            ?>
            <dialog class="ingredient-dialog" id="ingredient-dialog" data-open="<?= $ingredientModalOpen ? 'true' : 'false' ?>">
                <form method="post" action="<?= app_url('admin/ingredients/save') ?>" class="stacked-form ingredient-dialog-form" <?= $modalIngredientId === 0 ? 'novalidate' : '' ?>>
                    <div class="panel-header">
                        <h2 id="ingredient-dialog-title"><?= $modalIngredientId > 0 ? 'Edit Ingredient' : 'Add Ingredient' ?></h2>
                        <button class="small-button dialog-close" type="button" aria-label="Close dialog">×</button>
                    </div>
                    <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                    <input type="hidden" name="ingredient_id" value="<?= $modalIngredientId ?>">
                    <label>Ingredient Name
                        <input type="text" name="name" maxlength="150" required value="<?= e((string) $modalName) ?>" data-edit-name <?= $ingredientErrorAttributes('name') ?>>
                        <span class="ingredient-field-error" id="ingredient-error-name" data-ingredient-error="name" aria-live="polite"><?= e($ingredientFieldErrors['name'] ?? '') ?></span>
                    </label>
                    <label>Unit
                        <select name="unit" required data-edit-unit <?= $ingredientErrorAttributes('unit') ?>>
                            <option value="" <?= $modalUnit === '' ? 'selected' : '' ?>>Select a unit</option>
                            <?php if ($modalUnit !== '' && !in_array($modalUnit, $supportedUnits, true)): ?><option value="<?= e((string) $modalUnit) ?>" selected><?= e((string) $modalUnit) ?> (<?= $modalIngredientId > 0 ? 'existing unit' : 'invalid unit' ?>)</option><?php endif; ?>
                            <?php foreach ($supportedUnits as $unit): ?>
                                <option value="<?= e($unit) ?>" <?= $modalUnit === $unit ? 'selected' : '' ?>><?= e($unit) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <span class="ingredient-field-error" id="ingredient-error-unit" data-ingredient-error="unit" aria-live="polite"><?= e($ingredientFieldErrors['unit'] ?? '') ?></span>
                    </label>
                    <div class="initial-cost-fields" data-initial-quantity-field <?= $modalIngredientId > 0 ? 'hidden' : '' ?>>
                        <label>Initial Quantity<input type="text" inputmode="decimal" name="current_quantity" pattern="[0-9]{1,9}(\.[0-9]{1,3})?" value="<?= e((string) $modalQuantity) ?>" <?= $modalIngredientId > 0 ? 'disabled' : 'required' ?> <?= $ingredientErrorAttributes('current_quantity') ?>><span class="ingredient-field-error" id="ingredient-error-current_quantity" data-ingredient-error="current_quantity" aria-live="polite"><?= e($ingredientFieldErrors['current_quantity'] ?? '') ?></span></label>
                        <label>Purchase Cost (₱)<input type="text" inputmode="decimal" name="initial_purchase_cost" pattern="[0-9]{1,12}(\.[0-9]{1,2})?" value="<?= e((string)($ingredientFormValues['initial_purchase_cost'] ?? '')) ?>" <?= $modalIngredientId > 0 ? 'disabled' : 'required' ?> <?= $ingredientErrorAttributes('initial_purchase_cost') ?>><span class="ingredient-field-error" id="ingredient-error-initial_purchase_cost" data-ingredient-error="initial_purchase_cost" aria-live="polite"><?= e($ingredientFieldErrors['initial_purchase_cost'] ?? '') ?></span></label>
                        <p class="muted-copy">Enter the total paid for the initial quantity. With zero initial quantity, enter ₱0.00. Unit cost is calculated automatically.</p>
                    </div>
                    <div class="edit-stock-cost current-stock-note" data-current-stock-note <?= $modalIngredientId > 0 ? '' : 'hidden' ?>>
                        <label>Current Stock<input type="text" value="<?= e((string)($modalIngredient['current_quantity'] ?? '0.000').' '.(string)($modalIngredient['unit'] ?? $modalUnit)) ?>" readonly aria-describedby="ingredient-stock-help"></label>
                        <p class="muted-copy" id="ingredient-stock-help">Stock quantity is read-only here. Use Restock to add purchased stock and record its purchase cost.</p>
                        <label>Current Stock Total Cost (₱)<input type="number" name="current_stock_cost" min="0" max="999999999999.99" step="0.01" value="<?= e((string)($ingredientFormValues['current_stock_cost'] ?? '')) ?>" placeholder="Leave blank to keep current cost" aria-describedby="ingredient-cost-help"></label>
                        <p class="muted-copy" id="ingredient-cost-help">Current average: <?= e(IngredientCostService::money($modalIngredient['average_unit_cost'] ?? null,true)) ?> per <?= e((string)($modalIngredient['unit'] ?? $modalUnit)) ?>. Enter the real total value of stock on hand to configure or correct its cost. Leave blank to keep it unchanged. Historical sales and restock records are preserved.</p>
                    </div>
                    <label>Minimum Stock Threshold
                        <input type="<?= $modalIngredientId > 0 ? 'number' : 'text' ?>" inputmode="decimal" name="minimum_quantity" min="0" max="999999999.999" step="0.001" pattern="[0-9]{1,9}(\.[0-9]{1,3})?" value="<?= e((string) $modalMinimum) ?>" required <?= $ingredientErrorAttributes('minimum_quantity') ?>>
                        <span class="ingredient-field-error" id="ingredient-error-minimum_quantity" data-ingredient-error="minimum_quantity" aria-live="polite"><?= e($ingredientFieldErrors['minimum_quantity'] ?? '') ?></span>
                    </label>
                    <div class="form-actions">
                        <button class="primary-button" type="submit">Save</button>
                        <button class="small-button dialog-cancel" type="button">Cancel</button>
                    </div>
                </form>
            </dialog>

        </section>

        <section class="panel-section inventory-list-panel" id="finished-goods">
            <div class="panel-header">
                <div>
                    <h2>Finished Goods</h2>
                    <p class="muted-copy">Available servings are calculated from each active product variant's completed recipe. Finished-product stock is not manually maintained.</p>
                    <p class="muted-copy">Low stock warning: <?= (int) $finishedGoods['warning_threshold'] ?> or fewer available servings.</p>
                </div>
            </div>
            <div class="table-shell inventory-list-scroll" role="region" aria-label="Finished goods list" tabindex="0">
                <table class="data-table finished-goods-table">
                    <thead><tr><th>Product</th><th>Size / Flavor</th><th>Price</th><th>Recipe Ingredient Cost</th><th>Servings</th><th>Status</th><th>Actions</th></tr></thead>
                    <tbody>
                    <?php
                    // Group only the presentation; every variant keeps its existing values and recipe form.
                    $finishedProducts = [];
                    foreach ($finishedGoods['rows'] as $finishedGood) {
                        $finishedProducts[(int) $finishedGood['product_id']][] = $finishedGood;
                    }
                    $sizeOrder = ['' => 0, 'small' => 1, 'medium' => 2, 'large' => 3];
                    foreach ($finishedProducts as $finishedProductId => $productVariants):
                        usort($productVariants, static fn (array $a, array $b): int =>
                            [$sizeOrder[strtolower($a['size'])] ?? 4, $a['size'], $a['flavor'], (int) $a['id']]
                            <=> [$sizeOrder[strtolower($b['size'])] ?? 4, $b['size'], $b['flavor'], (int) $b['id']]
                        );
                        $finishedGood = $productVariants[0];
                    ?>
                        <?php
                        $availability = $finishedGood['availability'];
                        $variantLabel = $finishedGood['product_name'];
                        ?>
                        <tr data-finished-product="<?= (int) $finishedProductId ?>" data-finished-variant="<?= (int) $finishedGood['id'] ?>">
                            <td><strong><?= e($finishedGood['product_name']) ?></strong></td>
                            <td>
                                <select data-finished-picker aria-label="Size / Flavor for <?= e($finishedGood['product_name']) ?>">
                                    <?php foreach ($productVariants as $option): ?>
                                        <option value="<?= (int) $option['id'] ?>"
                                            data-price="₱<?= number_format((float) $option['price'], 2) ?>"
                                            data-cost="<?= e(IngredientCostService::money($recipeCosts[(int) $option['id']] ?? null)) ?>"
                                            data-servings="<?= $option['availability']['configured'] ? e((string) $option['availability']['available_servings']) : '—' ?>"
                                            data-status="<?= e($option['stock_status']) ?>"
                                            data-status-class="<?= $option['stock_status'] === 'out of stock' ? 'status-inactive' : ($option['stock_status'] === 'low stock' || $option['stock_status'] === 'recipe not configured' ? 'status-warning' : 'status-active') ?>"
                                        ><?= e($option['size'] !== '' ? $option['size'] : 'No size') ?><?= $option['flavor'] !== '' ? ' · ' . e($option['flavor']) : '' ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </td>
                            <td data-finished-price>₱<?= number_format((float) $finishedGood['price'], 2) ?></td>
                            <td><span data-finished-cost><?= e(IngredientCostService::money($recipeCosts[(int)$finishedGood['id']] ?? null)) ?></span><span class="table-subtext">per serving · current recipe</span></td>
                            <td data-finished-servings><?= $availability['configured'] ? e((string) $availability['available_servings']) : '—' ?></td>
                            <td><span data-finished-status class="status-badge <?= $finishedGood['stock_status'] === 'out of stock' ? 'status-inactive' : ($finishedGood['stock_status'] === 'low stock' || $finishedGood['stock_status'] === 'recipe not configured' ? 'status-warning' : 'status-active') ?>"><?= e($finishedGood['stock_status']) ?></span></td>
                            <td class="action-cell">
                                <?php foreach ($productVariants as $variantIndex => $finishedGood): ?>
                                <?php $availability = $finishedGood['availability']; ?>
                                <div data-finished-action="<?= (int) $finishedGood['id'] ?>" <?= $variantIndex !== 0 ? 'hidden' : '' ?>>
                                <button class="small-button" type="button" data-open-recipe="recipe-dialog-<?= (int) $finishedGood['id'] ?>">View / Edit Recipe</button>
                                <dialog class="recipe-dialog" id="recipe-dialog-<?= (int) $finishedGood['id'] ?>" aria-labelledby="recipe-dialog-title-<?= (int) $finishedGood['id'] ?>">
                                    <form method="post" action="<?= app_url('admin/recipes/save') ?>" class="recipe-dialog-form" data-recipe-form>
                                        <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                                        <input type="hidden" name="variant_id" value="<?= (int) $finishedGood['id'] ?>">
                                        <header class="recipe-dialog-header">
                                            <div>
                                                <p class="eyebrow">Finished goods recipe</p>
                                                <h2 id="recipe-dialog-title-<?= (int) $finishedGood['id'] ?>"><?= e($variantLabel) ?></h2>
                                                <p class="muted-copy"><?= e($finishedGood['size'] !== '' ? $finishedGood['size'] : 'Default') ?><?= $finishedGood['flavor'] !== '' ? ' · ' . e($finishedGood['flavor']) : '' ?></p>
                                            </div>
                                            <button class="small-button recipe-dialog-close" type="button" aria-label="Close recipe">×</button>
                                        </header>
                                        <div class="recipe-dialog-content">
                                            <?php $recipeComplete = $availability['configured']; ?>
                                            <p class="recipe-status <?= $recipeComplete ? 'status-active' : 'status-warning' ?>" data-recipe-status><?= $recipeComplete ? 'Complete' : 'Not Configured' ?></p>
                                            <?php if (!$recipeComplete && (int) $finishedGood['recipe_is_complete'] === 1): ?><p class="muted-copy">This recipe is incomplete. Check for missing or inactive ingredients and ensure every quantity is positive before marking it complete again.</p><?php endif; ?>
                                            <p class="recipe-dialog-error" data-recipe-error role="alert" hidden></p>
                                            <div class="table-shell recipe-table-shell">
                                                <table class="data-table recipe-components-table">
                                                    <thead><tr><th>Ingredient</th><th>Required quantity / serving</th><th>Action</th></tr></thead>
                                                    <tbody data-recipe-components>
                                                        <?php foreach ($availability['requirements'] as $component): ?>
                                                            <tr data-recipe-row data-ingredient-id="<?= (int) $component['ingredient_id'] ?>" data-ingredient-active="<?= $component['active'] ? 'true' : 'false' ?>">
                                                                <td><strong><?= e($component['name']) ?></strong><small><?= e($component['unit']) ?></small></td>
                                                                <td><input type="number" name="ingredient_quantities[<?= (int) $component['ingredient_id'] ?>]" min="0.001" max="999999999.999" step="0.001" aria-label="Required quantity per serving for <?= e($component['name']) ?>" value="<?= e((string) $component['required_per_serving']) ?>" required></td>
                                                                <td><button class="small-button recipe-remove-ingredient" type="button">Remove</button></td>
                                                            </tr>
                                                        <?php endforeach; ?>
                                                        <?php if ($availability['requirements'] === []): ?><tr data-recipe-empty><td colspan="3">No ingredients have been added to this recipe.</td></tr><?php endif; ?>
                                                    </tbody>
                                                </table>
                                            </div>
                                            <div class="recipe-add-ingredient">
                                                <label>Add ingredient
                                                    <select data-recipe-picker>
                                                        <option value="">Select an active ingredient</option>
                                                        <?php foreach ($activeIngredients as $ingredient): ?>
                                                            <option value="<?= (int) $ingredient['id'] ?>" data-name="<?= e($ingredient['name']) ?>" data-unit="<?= e($ingredient['unit']) ?>"><?= e($ingredient['name']) ?> (<?= e($ingredient['unit']) ?>)</option>
                                                        <?php endforeach; ?>
                                                    </select>
                                                </label>
                                                <button class="small-button" type="button" data-recipe-add>Add Ingredient</button>
                                            </div>
                                            <p class="muted-copy">Ingredients already in this variant's recipe are hidden here; the same raw materials can be used in other product recipes.</p>
                                            <p class="muted-copy">Recipe quantities use the ingredient's configured unit. Remove a row to remove that component.</p>
                                            <label class="recipe-complete-option">
                                                <input type="hidden" name="recipe_complete" value="0">
                                                <input type="checkbox" name="recipe_complete" value="1" data-recipe-complete <?= $recipeComplete ? 'checked' : '' ?>>
                                                Mark recipe complete and available for checkout
                                            </label>
                                        </div>
                                        <footer class="recipe-dialog-actions">
                                            <button class="primary-button" type="submit">Save Changes</button>
                                            <button class="small-button" type="button" data-recipe-cancel>Cancel</button>
                                        </footer>
                                    </form>
                                </dialog>
                                </div>
                                <?php endforeach; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (!$finishedGoods['rows']): ?><tr><td colspan="7">No active product variants are configured. Add products and variants in Product Management.</td></tr><?php endif; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <section class="panel-section inventory-list-panel" id="restock-history">
            <div class="panel-header">
                <h2>Restocking History <small class="table-subtext"><?= e((string) $historyCount) ?> record(s)</small></h2>
                <?php if ($historyPages > 1): ?>
                    <div class="form-actions">
                        <?php if ($historyPage > 1): ?><a class="small-button" href="<?= app_url('admin/inventory?history_page=' . ($historyPage - 1) . '#restock-history') ?>">Previous</a><?php endif; ?>
                        <span class="muted-copy">Page <?= e((string) $historyPage) ?> of <?= e((string) $historyPages) ?></span>
                        <?php if ($historyPage < $historyPages): ?><a class="small-button" href="<?= app_url('admin/inventory?history_page=' . ($historyPage + 1) . '#restock-history') ?>">Next</a><?php endif; ?>
                    </div>
                <?php endif; ?>
            </div>
            <p class="muted-copy restock-history-help">Delete Selected hides entries from this list only. </p>
            <form method="post" action="<?= app_url('admin/inventory/restock-history/hide') ?>" data-restock-history-form>
            <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
            <div class="restock-history-toolbar">
                <span data-restock-selection-count aria-live="polite">0 selected</span>
                <button class="small-button" type="submit" data-restock-delete-selected disabled>Delete Selected</button>
            </div>
            <p class="restock-history-message" data-restock-history-message role="status" hidden></p>
            <div class="table-shell inventory-list-scroll" role="region" aria-label="Restocking history list" tabindex="0">
                <table class="data-table">
                    <thead><tr><th class="restock-history-select"><input type="checkbox" data-restock-select-all aria-label="Select All Visible" <?= !$restockHistory ? 'disabled' : '' ?>></th><th>Date / time</th><th>Ingredient</th><th>Added</th><th>Quantity after</th><th>Purchase Cost</th><th>Incoming Unit Cost</th><th>Performed by</th><th>Notes</th></tr></thead>
                    <tbody>
                    <?php foreach ($restockHistory as $movement): ?>
                        <tr>
                            <td class="restock-history-select"><input type="checkbox" name="movement_ids[]" value="<?= (int) $movement['id'] ?>" data-restock-select aria-label="Select restock movement <?= (int) $movement['id'] ?>"></td>
                            <td><?= e($movement['created_at']) ?><span class="table-subtext">Movement #<?= (int)$movement['id'] ?></span></td>
                            <td><?= e($movement['ingredient_name']) ?></td>
                            <td>+<?= number_format((float) $movement['quantity'], 3) ?> <?= e($movement['unit']) ?></td>
                            <td><?= number_format((float) $movement['quantity_after'], 3) ?> <?= e($movement['unit']) ?></td>
                            <td><?= e(IngredientCostService::money($movement['purchase_cost'])) ?></td>
                            <td><?= e(IngredientCostService::money($movement['unit_cost'],true)) ?></td>
                            <td><?= e($movement['performed_by_name']) ?></td>
                            <td><?= e((string) ($movement['notes'] ?? '—')) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (!$restockHistory): ?><tr><td colspan="9">No restock transactions recorded.</td></tr><?php endif; ?>
                    </tbody>
                </table>
            </div>
            </form>
        </section>
        </div>
    <?php require APP_ROOT . '/app/Views/components/app_shell_end.php'; ?>
    <dialog class="restock-dialog restock-history-confirm" id="restock-history-confirm" aria-labelledby="restock-history-confirm-title">
        <div class="restock-confirm-body">
            <header class="restock-dialog-header">
                <h2 id="restock-history-confirm-title">Remove selected restock history?</h2>
                <button class="small-button dialog-close" type="button" data-restock-history-close aria-label="Close confirmation">&times;</button>
            </header>
            <p><strong data-restock-confirm-count>0</strong> selected record(s) will be hidden from this list. The authoritative inventory ledger will not be deleted.</p>
            <p class="muted-copy">Stock, average unit cost, valuation, idempotency and linked payment or adjustment records remain unchanged. Invalid selections will be skipped.</p>
            <p class="restock-form-message" data-restock-confirm-error role="alert" hidden></p>
            <footer class="restock-dialog-actions">
                <button class="small-button" type="button" data-restock-history-close>Cancel</button>
                <button class="primary-button" type="button" data-restock-history-confirm>Hide Selected</button>
            </footer>
        </div>
    </dialog>
    <dialog class="restock-dialog" id="restock-dialog" aria-labelledby="restock-dialog-title" data-initial-ingredient="<?= (int) $restockIngredientId ?>">
        <form method="post" action="<?= app_url('admin/ingredients/restock') ?>" class="restock-modal-form" novalidate>
            <header class="restock-dialog-header">
                <div><p class="eyebrow">Inventory</p><h2 id="restock-dialog-title">Restock Ingredient</h2></div>
                <button class="small-button dialog-close" type="button" data-restock-close aria-label="Close restock">&times;</button>
            </header>
            <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
            <input type="hidden" name="restock_request_token" value="<?= e($restockRequestToken) ?>">
            <input type="hidden" name="ingredient_id">
            <p class="restock-form-message" data-restock-message role="alert" hidden></p>
            <label>Ingredient name<input type="text" data-restock-name readonly></label>
            <label>Current stock<input type="text" data-restock-stock readonly></label>
            <label>Quantity to Add
                <input type="number" name="quantity" min="0.001" max="999999999.999" step="0.001" required aria-describedby="restock-error-quantity">
                <span class="ingredient-field-error" id="restock-error-quantity" data-restock-error="quantity"></span>
            </label>
            <label>Purchase Cost (&#8369;)
                <input type="number" name="purchase_cost" min="0" max="999999999999.99" step="0.01" required aria-describedby="restock-error-purchase_cost">
                <span class="ingredient-field-error" id="restock-error-purchase_cost" data-restock-error="purchase_cost"></span>
            </label>
            <label>Notes (optional)
                <textarea name="notes" maxlength="255" rows="2" aria-describedby="restock-error-notes"></textarea>
                <span class="ingredient-field-error" id="restock-error-notes" data-restock-error="notes"></span>
            </label>
            <footer class="restock-dialog-actions">
                <button class="small-button" type="button" data-restock-close>Cancel</button>
                <button class="primary-button" type="submit">Record Restock</button>
            </footer>
        </form>
    </dialog>
    <script src="<?= app_url('assets/js/restock-modal.js?v=' . filemtime(APP_ROOT . '/public/assets/js/restock-modal.js')) ?>" defer></script>
    <script src="<?= app_url('assets/js/finished-goods.js?v=' . filemtime(APP_ROOT . '/public/assets/js/finished-goods.js')) ?>" defer></script>
    <script src="<?= app_url('assets/js/restock-history.js?v=' . filemtime(APP_ROOT . '/public/assets/js/restock-history.js')) ?>" defer></script>
    <script src="<?= app_url('assets/js/ingredient-validation.js?v=' . filemtime(APP_ROOT . '/public/assets/js/ingredient-validation.js')) ?>" defer></script>
</body>
</html>
