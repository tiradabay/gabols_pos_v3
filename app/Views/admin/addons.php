<?php
$selectedProductIds = array_map('intval', $editingAddon['product_ids'] ?? []);
$selectedCategoryIds = array_map('intval', $editingAddon['category_ids'] ?? []);
$ingredientQuantities = [];
foreach (($editingAddon['ingredients'] ?? []) as $ingredientRow) {
    $ingredientQuantities[(int) $ingredientRow['ingredient_id']] = $ingredientRow['quantity_per_serving'];
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e($title) ?> | <?= e(APP_NAME) ?></title>
    <link rel="stylesheet" href="<?= app_url('assets/css/global.css') ?>">
    <link rel="stylesheet" href="<?= app_url('assets/css/phase2.css') ?>">
</head>
<body class="dashboard-body admin-body">
    <?php require APP_ROOT . '/app/Views/components/app_shell_start.php'; ?>
        <header class="topbar">
            <div><p class="eyebrow">Menu setup</p><h1>Add-ons</h1></div>
            <div class="topbar-actions"><span class="tag"><?= (int) $lowStockCount ?> low-stock items</span><?php if (in_array('dashboard', $_SESSION['user_permissions'] ?? [], true)): ?><a class="small-button" href="<?= app_url(($_SESSION['user_role'] ?? 'admin').'/dashboard') ?>">Dashboard</a><?php endif; ?></div>
        </header>
        <div class="app-page-content">
        <?php require APP_ROOT . '/app/Views/components/flash.php'; ?>

        <section class="panel-section">
            <div class="panel-header"><h2><?= $editingAddon ? 'Edit add-on' : 'Create add-on' ?></h2></div>
            <form method="post" action="<?= app_url('admin/addons/save') ?>" class="stacked-form addon-form">
                <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                <input type="hidden" name="addon_id" value="<?= e((string) ($editingAddon['id'] ?? 0)) ?>">
                <div class="inline-form">
                    <label>Add-on name <input type="text" name="name" maxlength="120" required value="<?= e((string) ($editingAddon['name'] ?? '')) ?>"></label>
                    <label>Price <input type="number" name="price" min="0" max="99999999.99" step="0.01" required value="<?= e((string) ($editingAddon['price'] ?? '0.00')) ?>"></label>
                </div>
                <div class="selection-grid">
                    <fieldset>
                        <legend>Supported products</legend>
                        <?php foreach ($products as $product): ?>
                            <label class="check-option"><input type="checkbox" name="product_ids[]" value="<?= e((string) $product['id']) ?>" <?= in_array((int) $product['id'], $selectedProductIds, true) ? 'checked' : '' ?>> <?= e($product['name']) ?></label>
                        <?php endforeach; ?>
                        <?php if (!$products): ?><p class="muted-copy">Add products before assigning product support.</p><?php endif; ?>
                    </fieldset>
                    <fieldset>
                        <legend>Supported categories</legend>
                        <?php foreach ($categories as $category): ?>
                            <label class="check-option"><input type="checkbox" name="category_ids[]" value="<?= e((string) $category['id']) ?>" <?= in_array((int) $category['id'], $selectedCategoryIds, true) ? 'checked' : '' ?>> <?= e($category['name']) ?></label>
                        <?php endforeach; ?>
                        <?php if (!$categories): ?><p class="muted-copy">Add categories before assigning category support.</p><?php endif; ?>
                    </fieldset>
                </div>
                <fieldset>
                    <legend>Ingredient consumption per serving (optional)</legend>
                    <div class="table-shell">
                        <table class="data-table">
                            <thead><tr><th>Ingredient</th><th>Status</th><th>Available</th><th>Quantity per add-on</th></tr></thead>
                            <tbody>
                            <?php foreach ($ingredients as $ingredient): ?>
                                <tr>
                                    <td><?= e($ingredient['name']) ?> (<?= e($ingredient['unit']) ?>)</td>
                                    <td><?= (int) $ingredient['is_active'] === 1 ? 'Active' : 'Inactive' ?></td>
                                    <td><?= number_format((float) $ingredient['current_quantity'], 3) ?></td>
                                    <td><input type="number" name="ingredient_quantities[<?= e((string) $ingredient['id']) ?>]" min="0.001" max="999999999.999" step="0.001" aria-label="Consumption of <?= e($ingredient['name']) ?>" value="<?= e((string) ($ingredientQuantities[(int) $ingredient['id']] ?? '')) ?>"></td>
                                </tr>
                            <?php endforeach; ?>
                            <?php if (!$ingredients): ?><tr><td colspan="4">Create ingredients before configuring consumption.</td></tr><?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </fieldset>
                <div class="form-actions">
                    <button class="primary-button" type="submit"><?= $editingAddon ? 'Save add-on' : 'Create add-on' ?></button>
                    <?php if ($editingAddon): ?><a class="small-button" href="<?= app_url('admin/addons') ?>">Cancel</a><?php endif; ?>
                </div>
            </form>
        </section>

        <section class="panel-section">
            <div class="panel-header"><h2>Available add-ons</h2></div>
            <div class="table-shell">
                <table class="data-table">
                    <thead><tr><th>Name</th><th>Price</th><th>Product support</th><th>Category support</th><th>Status</th><th>Actions</th></tr></thead>
                    <tbody>
                    <?php foreach ($addons as $addon): ?>
                        <tr>
                            <td><?= e($addon['name']) ?></td>
                            <td>₱<?= number_format((float) $addon['price'], 2) ?></td>
                            <td><?= e(implode(', ', array_column($addon['products'], 'name'))) ?: 'None' ?></td>
                            <td><?= e(implode(', ', array_column($addon['categories'], 'name'))) ?: 'None' ?></td>
                            <td><span class="status-badge <?= (int) $addon['is_active'] === 1 ? 'status-active' : 'status-inactive' ?>"><?= (int) $addon['is_active'] === 1 ? 'Active' : 'Inactive' ?></span></td>
                            <td class="action-cell">
                                <a class="small-button" href="<?= app_url('admin/addons?edit=' . (int) $addon['id']) ?>">Edit</a>
                                <form method="post" action="<?= app_url('admin/addons/status') ?>">
                                    <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                                    <input type="hidden" name="addon_id" value="<?= e((string) $addon['id']) ?>">
                                    <input type="hidden" name="active" value="<?= (int) $addon['is_active'] === 1 ? '0' : '1' ?>">
                                    <button class="small-button" type="submit"><?= (int) $addon['is_active'] === 1 ? 'Deactivate' : 'Activate' ?></button>
                                </form>
                            </td>
                        </tr>
                        <tr><td colspan="6" class="table-detail">
                            <strong>Ingredients:</strong>
                            <?= $addon['ingredients']
                                ? e(implode(', ', array_map(
                                    static fn (array $ingredient): string =>
                                        $ingredient['name'] . ': ' . $ingredient['quantity_per_serving'] . ' ' . $ingredient['unit'],
                                    $addon['ingredients']
                                )))
                                : 'None configured' ?>
                        </td></tr>
                    <?php endforeach; ?>
                    <?php if (!$addons): ?><tr><td colspan="6">No add-ons configured.</td></tr><?php endif; ?>
                    </tbody>
                </table>
            </div>
        </section>
        </div>
    <?php require APP_ROOT . '/app/Views/components/app_shell_end.php'; ?>
</body>
</html>
