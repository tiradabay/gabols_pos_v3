<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e($title) ?> | <?= e(APP_NAME) ?></title>
    <link rel="stylesheet" href="<?= app_url('assets/css/global.css') ?>">
    <link rel="stylesheet" href="<?= app_url('assets/css/phase2.css') ?>">
    <link rel="stylesheet" href="<?= app_url('assets/css/product-modal.css?v=' . filemtime(APP_ROOT . '/public/assets/css/product-modal.css')) ?>">
</head>
<body class="dashboard-body admin-body">
    <?php require APP_ROOT . '/app/Views/components/app_shell_start.php'; ?>
        <header class="topbar">
            <div>
                <p class="eyebrow">Menu setup</p>
                <h1>Products</h1>
            </div>
            <div class="topbar-actions">
                <span class="tag"><?= (int) $lowStockCount ?> low-stock items</span>
                <?php if (in_array('dashboard', $_SESSION['user_permissions'] ?? [], true)): ?><a class="small-button" href="<?= app_url(($_SESSION['user_role'] ?? 'admin').'/dashboard') ?>">Dashboard</a><?php endif; ?>
            </div>
        </header>

        <div class="app-page-content" data-product-page-content>
        <?php require APP_ROOT . '/app/Views/components/flash.php'; ?>

        <?php if ($editingProduct): ?>
        <article class="panel-section management-form products-edit-panel">
                <div class="panel-header"><h2>Edit product</h2></div>
                <form method="post" action="<?= app_url('admin/products/save') ?>" enctype="multipart/form-data" class="stacked-form">
                    <?php $productFormValues = $editingProduct; require APP_ROOT . '/app/Views/admin/components/product_form_fields.php'; ?>
                    <div class="form-actions"><button class="primary-button" type="submit">Save changes</button><a class="small-button" href="<?= app_url('admin/products') ?>">Cancel</a></div>
                </form>

        </article>
        <?php endif; ?>

        <section class="management-grid products-overview-grid">
            <section class="panel-section management-list">
                <div class="panel-header">
                    <h2>Product list</h2><button type="button" class="primary-button" data-open-add-product>Add Product</button>
                    <form method="get" action="<?= app_url('admin/products') ?>" class="inline-form search-form">
                        <label class="sr-only" for="product-search">Search products</label>
                        <input id="product-search" name="q" type="search" value="<?= e($search) ?>" placeholder="Search products">
                        <button class="small-button" type="submit">Search</button>
                    </form>
                </div>
                <div class="table-shell">
                    <table class="data-table">
                        <thead><tr><th>Product</th><th>Category</th><th>Variants</th><th>Status</th><th>Actions</th></tr></thead>
                        <tbody>
                        <?php foreach ($products as $product): ?>
                            <tr>
                                <td>
                                    <strong><?= e($product['name']) ?></strong>
                                    <?php if (!empty($product['description'])): ?><small class="table-subtext"><?= e($product['description']) ?></small><?php endif; ?>
                                </td>
                                <td><?= e((string) ($product['category_name'] ?? '—')) ?></td>
                                <td><?= e((string) $product['variant_count']) ?></td>
                                <td><span class="status-badge <?= (int) $product['is_active'] === 1 ? 'status-active' : 'status-inactive' ?>"><?= (int) $product['is_active'] === 1 ? 'Active' : 'Inactive' ?></span></td>
                                <td class="action-cell">
                                    <a class="small-button" href="<?= app_url('admin/products?edit=' . (int) $product['id']) ?>" data-edit-product="<?= (int)$product['id'] ?>">Edit</a>
                                    <form method="post" action="<?= app_url('admin/products/status') ?>">
                                        <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                                        <input type="hidden" name="product_id" value="<?= e((string) $product['id']) ?>">
                                        <input type="hidden" name="active" value="<?= (int) $product['is_active'] === 1 ? '0' : '1' ?>">
                                        <button class="small-button" type="submit"><?= (int) $product['is_active'] === 1 ? 'Deactivate' : 'Activate' ?></button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if (!$products): ?><tr><td colspan="5">No products match this search.</td></tr><?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </section>
            <aside class="panel-section products-categories-panel" aria-labelledby="products-categories-title">
                <div class="panel-header"><h2 id="products-categories-title">Categories</h2><button type="button" class="small-button" data-open-add-category>+ Add Category</button></div>
                <div class="categories-table-wrap">
                    <table class="categories-table">
                        <caption class="sr-only">Categories and assigned product counts</caption>
                        <thead><tr><th scope="col">Category Name</th><th scope="col">Status</th><th scope="col">Products Count</th><th scope="col">Actions</th></tr></thead>
                        <tbody data-product-category-list>
                        <?php foreach ($categoryRows as $category): ?>
                            <tr data-category-row="<?= (int)$category['id'] ?>">
                                <td data-category-name><?= e($category['name']) ?></td>
                                <td><span class="status-badge <?= (int)$category['is_active'] === 1 ? 'status-active' : 'status-inactive' ?>" data-category-status="<?= (int)$category['is_active'] ?>"><?= (int)$category['is_active'] === 1 ? 'Active' : 'Inactive' ?></span></td>
                                <td data-category-count="<?= (int)$category['product_count'] ?>"><?= (int)$category['product_count'] ?> <?= (int)$category['product_count'] === 1 ? 'Product' : 'Products' ?></td>
                                <td><div class="category-row-actions"><button type="button" class="text-button" data-edit-category>Edit</button><button type="button" class="text-button" data-delete-category>Delete</button></div></td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if (!$categoryRows): ?><tr><td colspan="4">No categories yet.</td></tr><?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </aside>
        </section>

        <section class="panel-section products-variants-panel" data-product-variants-panel>
            <div class="panel-header"><h2>Product variants</h2></div>
            <p class="product-variants-message" data-variant-message role="status" hidden></p>
            <form method="post" action="<?= app_url('admin/products/variant/save') ?>" class="inline-form variant-create-form">
                <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                <input type="hidden" name="variant_id" value="0">
                <label>Product
                    <select name="product_id" required>
                        <option value="">Select product</option>
                        <?php foreach ($allProducts as $product): ?>
                            <option value="<?= e((string) $product['id']) ?>"><?= e($product['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label>Size
                    <select name="size">
                        <option value="">No size</option><option>Small</option><option>Medium</option><option>Large</option>
                    </select>
                </label>
                <label>Flavor <input type="text" name="flavor" maxlength="80" placeholder="Optional"></label>
                <label>Price (greater than ₱0.00) <input type="number" name="price" min="0.01" max="99999999.99" step="0.01" required></label>
                <button class="small-button" type="submit">Add variant</button>
            </form>
            <?php
            $variantGroups = [];
            foreach ($variants as $configuredVariant) {
                $variantGroups[(int)$configuredVariant['product_id']][] = $configuredVariant;
            }
            $sizeOrder = ['' => 0, 'Small' => 1, 'Medium' => 2, 'Large' => 3];
            ?>
            <div class="table-shell">
                <table class="data-table grouped-variants-table">
                    <thead><tr><th scope="col">Product</th><th scope="col">Size</th><th scope="col">Flavor</th><th scope="col">Price</th><th scope="col">Status</th><th scope="col">Actions</th></tr></thead>
                    <tbody>
                    <?php foreach ($variantGroups as $productId => $productVariants): ?>
                        <?php
                        usort($productVariants, static fn(array $a, array $b): int =>
                            (($sizeOrder[$a['size']] ?? 4) <=> ($sizeOrder[$b['size']] ?? 4))
                            ?: strnatcasecmp($a['flavor'], $b['flavor']) ?: ((int)$a['id'] <=> (int)$b['id']));
                        $variant = $productVariants[0];
                        $sizeCounts = array_count_values(array_column($productVariants, 'size'));
                        $variantFormId = 'variant-edit-' . $productId;
                        ?>
                        <tr data-variant-product="<?= $productId ?>" data-configured-variants="<?= e(json_encode($productVariants, JSON_THROW_ON_ERROR)) ?>">
                            <th scope="row"><?= e($variant['product_name']) ?></th>
                            <td><select data-variant-picker aria-label="Variant size for <?= e($variant['product_name']) ?>">
                                <?php foreach ($productVariants as $option): ?>
                                    <option value="<?= (int)$option['id'] ?>"><?= e(($option['size'] !== '' ? $option['size'] : 'No size') . ($sizeCounts[$option['size']] > 1 ? ' / ' . ($option['flavor'] !== '' ? $option['flavor'] : 'Unflavored') : '')) ?></option>
                                <?php endforeach; ?>
                            </select></td>
                            <td><input form="<?= $variantFormId ?>" name="flavor" type="text" maxlength="80" aria-label="Variant flavor for <?= e($variant['product_name']) ?>" value="<?= e($variant['flavor']) ?>" placeholder="Optional"></td>
                            <td><input form="<?= $variantFormId ?>" name="price" type="number" min="0.01" max="99999999.99" step="0.01" required aria-label="Variant price for <?= e($variant['product_name']) ?>" value="<?= e((string)$variant['price']) ?>"></td>
                            <td><span data-variant-status class="status-badge <?= (int)$variant['is_active'] === 1 ? 'status-active' : 'status-inactive' ?>"><?= (int)$variant['is_active'] === 1 ? 'Active' : 'Inactive' ?></span></td>
                            <td><div class="variant-row-actions">
                                <form id="<?= $variantFormId ?>" method="post" action="<?= app_url('admin/products/variant/save') ?>" class="variant-row-form">
                                    <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                                    <input type="hidden" name="variant_id" value="<?= (int)$variant['id'] ?>">
                                    <input type="hidden" name="product_id" value="<?= $productId ?>">
                                    <input type="hidden" name="size" value="<?= e($variant['size']) ?>">
                                    <button class="small-button" type="submit">Save</button>
                                </form>
                                <form method="post" action="<?= app_url('admin/products/variant/status') ?>" data-variant-status-form>
                                    <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                                    <input type="hidden" name="variant_id" value="<?= (int)$variant['id'] ?>">
                                    <input type="hidden" name="active" value="<?= (int)$variant['is_active'] === 1 ? '0' : '1' ?>">
                                    <button class="small-button" type="submit"><?= (int)$variant['is_active'] === 1 ? 'Deactivate' : 'Activate' ?></button>
                                </form>
                            </div></td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (!$variantGroups): ?><tr><td colspan="6">No product variants yet.</td></tr><?php endif; ?>
                    </tbody>
                </table>
            </div>
        </section>
        </div>
    <?php require APP_ROOT . '/app/Views/components/app_shell_end.php'; ?>
    <dialog class="product-modal" data-add-product-dialog aria-labelledby="add-product-title">
        <form method="post" action="<?= app_url('admin/products/save') ?>" enctype="multipart/form-data" data-add-product-form novalidate>
            <header class="product-modal-header"><h2 id="add-product-title">Add Product</h2><button type="button" class="small-button product-modal-close" data-close-add-product aria-label="Close Add Product">×</button></header>
            <div class="product-modal-body stacked-form">
                <p class="product-modal-message" data-product-form-message role="alert" hidden></p>
                <fieldset class="product-modal-fields stacked-form" data-product-fields>
                    <?php $productFormValues = []; require APP_ROOT . '/app/Views/admin/components/product_form_fields.php'; ?>
                    <img class="product-modal-current-image" data-product-current-image alt="Current product image" hidden>
                    <section class="product-modal-saved-details" data-product-saved-details hidden>
                        <div class="product-modal-status"><span>Current status</span><span class="status-badge" data-product-current-status></span></div>
                        <h3>Variants &amp; prices</h3>
                        <div class="product-modal-variants-wrap"><table class="product-modal-variants"><thead><tr><th scope="col">Size / Variant</th><th scope="col">Price</th><th scope="col">Status</th></tr></thead><tbody data-product-current-variants></tbody></table></div>
                    </section>
                </fieldset>
            </div>
            <footer class="product-modal-footer"><button type="button" class="small-button" data-close-add-product>Cancel</button><button type="submit" class="primary-button">Add Product</button></footer>
        </form>
    </dialog>
    <dialog class="product-modal category-modal" data-add-category-dialog aria-labelledby="add-category-title">
        <form method="post" action="<?= app_url('admin/products/category') ?>" data-add-category-form novalidate>
            <header class="product-modal-header"><h2 id="add-category-title">Add Category</h2><button type="button" class="small-button product-modal-close" data-close-add-category aria-label="Close Add Category">×</button></header>
            <div class="product-modal-body stacked-form">
                <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                <input type="hidden" name="category_id" value="0">
                <label>Category name<input type="text" name="name" maxlength="100" required aria-describedby="category-form-message"></label>
                <label>Status<select name="active" required aria-describedby="category-form-message"><option value="1">Active</option><option value="0">Inactive</option></select></label>
                <p class="product-modal-message" id="category-form-message" data-category-form-message role="alert" hidden></p>
            </div>
            <footer class="product-modal-footer"><button type="button" class="small-button" data-close-add-category>Cancel</button><button type="submit" class="primary-button">Add Category</button></footer>
        </form>
    </dialog>
    <dialog class="product-modal category-modal" data-delete-category-dialog aria-labelledby="delete-category-title">
        <form method="post" action="<?= app_url('admin/products/category/delete') ?>" data-delete-category-form>
            <header class="product-modal-header"><h2 id="delete-category-title">Delete category?</h2><button type="button" class="small-button product-modal-close" data-close-delete-category aria-label="Close Delete Category">&times;</button></header>
            <div class="product-modal-body stacked-form">
                <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                <input type="hidden" name="category_id" value="">
                <p><strong data-delete-category-name></strong><br><span class="muted" data-delete-category-count></span></p>
                <p>This action cannot be undone.</p>
                <p class="product-modal-message" data-delete-category-message role="alert" hidden></p>
            </div>
            <footer class="product-modal-footer"><button type="button" class="small-button" data-close-delete-category>Cancel</button><button type="submit" class="primary-button">Delete Category</button></footer>
        </form>
    </dialog>
    <script src="<?= app_url('assets/js/product-modal.js?v=' . filemtime(APP_ROOT . '/public/assets/js/product-modal.js')) ?>" defer></script>
    <script src="<?= app_url('assets/js/product-variants.js?v=' . filemtime(APP_ROOT . '/public/assets/js/product-variants.js')) ?>" defer></script>
</body>
</html>
