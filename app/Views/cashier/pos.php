<?php
$cashAvailable = CashCheckoutAccess::enabled();
$gcashAvailable = false;
if (CashCheckoutAccess::gcashEnabled()) { try { GCashPaymentService::ready(); $gcashAvailable = true; } catch (Throwable $e) {} }
// Snapshot only: the browser reserves these requirements in memory, never in the database.
$cartStockData = ['variants' => [], 'addons' => []];
$cartStockComponents = static fn(array $components): array => array_map(
    static fn(array $component): array => [
        'ingredient_id' => (int) $component['ingredient_id'],
        'required_per_serving' => (string) $component['required_per_serving'],
        'available_quantity' => (string) $component['available_quantity'],
        'active' => (bool) $component['active'],
        'valid' => (bool) ($component['valid'] ?? true),
    ], $components
);
foreach ($catalog as $variant) {
    $cartStockData['variants'][] = [
        'id' => (int) $variant['variant_id'],
        'configured' => (bool) $variant['recipe_configured'],
        'requirements' => $cartStockComponents($variant['cart_requirements']),
        'addon_ids' => array_map(static fn(array $addon): int => (int) $addon['id'], $variant['addons']),
    ];
    foreach ($variant['addons'] as $addon) {
        $cartStockData['addons'][(int) $addon['id']] = [
            'id' => (int) $addon['id'],
            'requirements' => $cartStockComponents($addon['cart_requirements']),
        ];
    }
}
$cartStockData['addons'] = array_values($cartStockData['addons']);
$posCategories = [];
$posProducts = [];
foreach ($catalog as $variant) {
    $categoryId = (int) ($variant['category_id'] ?? 0);
    $categoryName = (string) ($variant['category_name'] ?? 'Uncategorized');
    $posCategories[$categoryId] = $categoryName !== '' ? $categoryName : 'Uncategorized';
    $productId = (int) $variant['product_id'];
    if (!isset($posProducts[$productId])) {
        $posProducts[$productId] = [
            'product_id' => $productId,
            'product_name' => (string) $variant['product_name'],
            'description' => (string) ($variant['description'] ?? ''),
            'image_path' => (string) ($variant['image_path'] ?? ''),
            'category_id' => $categoryId,
            'category_name' => $categoryName !== '' ? $categoryName : 'Uncategorized',
            'variants' => [],
        ];
    }
    $posProducts[$productId]['variants'][] = $variant;
}
asort($posCategories, SORT_NATURAL | SORT_FLAG_CASE);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e($title) ?> | <?= e(APP_NAME) ?></title>
    <link rel="stylesheet" href="<?= app_url('assets/css/global.css') ?>">
    <link rel="stylesheet" href="<?= app_url('assets/css/cashier.css?v=' . filemtime(APP_ROOT . '/public/assets/css/cashier.css')) ?>">
    <link rel="stylesheet" href="<?= app_url('assets/css/gcash-pos-modal.css?v=' . filemtime(APP_ROOT . '/public/assets/css/gcash-pos-modal.css')) ?>">
</head>
<body class="pos-body cashier-body">
    <header class="pos-header">
        <a class="pos-brand" href="<?= app_url(CashCheckoutAccess::route('dashboard')) ?>" aria-label="Gabol's Coffee &amp; More dashboard">
            <img class="pos-brand-logo" src="<?= app_url('assets/images/gabols-sidebar-logo.png') ?>" alt="Gabol's Coffee &amp; More" width="866" height="288">
        </a>
        <div class="pos-header-actions">
            <span class="pos-cashier"><?= e($_SESSION['user_name'] ?? 'Cashier') ?></span>
        </div>
    </header>

    <main class="pos-main">
        <section class="pos-catalog" aria-label="Product catalog">
            <?php require APP_ROOT . '/app/Views/components/flash.php'; ?>
            <div class="pos-catalog-heading">
                <div>
                    <p class="eyebrow">Sales</p>
                    <h1><?= $editingOrder ? 'Edit pending order' : 'New order' ?></h1>
                </div>
                <div class="pos-catalog-actions">
                    <a class="pos-button pos-button--secondary pos-orders-link" href="<?= app_url(CashCheckoutAccess::route('orders')) ?>">Pending orders</a>
                    <?php if (($_SESSION['user_role'] ?? '') === 'admin'): ?><a class="pos-button pos-button--secondary" href="<?= app_url(CashCheckoutAccess::route('payments')) ?>">Payment history</a><?php endif; ?>
                </div>
            </div>

            <?php if ($editingOrder !== null): $orderForReview = $editingOrder; $showPendingFacts = true; require APP_ROOT . '/app/Views/cashier/pending_integrity_review.php'; endif; ?>
            <label class="pos-search">
                <span aria-hidden="true">⌕</span>
                <input type="search" placeholder="Search products..." aria-label="Search products" data-product-search>
                <kbd>Ctrl K</kbd>
            </label>

            <nav class="pos-category-filters" aria-label="Filter products by category" data-category-filters>
                <button class="pos-button pos-button--outline pos-category-button is-active" type="button" data-category-filter="all" aria-pressed="true">All products</button>
                <?php foreach ($posCategories as $categoryId => $categoryName): ?>
                    <button class="pos-button pos-button--outline pos-category-button" type="button" data-category-filter="<?= e((string) $categoryId) ?>" aria-pressed="false"><?= e($categoryName) ?></button>
                <?php endforeach; ?>
            </nav>

            <?php if (!$catalog): ?>
                <section class="pos-empty-catalog">
                    <h2>No active menu items</h2>
                    <p>Ask an administrator to activate products and variants.</p>
                </section>
            <?php else: ?>
                <div class="pos-product-grid" data-product-grid>
                    <?php foreach ($posProducts as $product): ?>
                        <?php
                        $searchText = mb_strtolower(implode(' ', [
                            $product['product_name'],
                            $product['description'],
                            $product['category_name'],
                            ...array_map(
                                static fn (array $variant): string => (string) $variant['variant_label'],
                                $product['variants']
                            ),
                        ]));
                        $stockVariant = array_values(array_filter($product['variants'], static fn (array $variant): bool => (bool) $variant['orderable']))[0] ?? array_values(array_filter($product['variants'], static fn(array $variant): bool => $variant['price_configured']))[0] ?? $product['variants'][0];
                        $stockServings = (int) ($stockVariant['available_servings'] ?? 0);
                        $stockAvailable = $stockVariant['orderable'] && $stockVariant['price_configured'] && $stockVariant['recipe_configured'] && $stockServings > 0;
                        $stockStatus = !$stockVariant['recipe_configured'] ? 'Recipe not configured' : (!$stockVariant['price_configured'] ? 'Price not configured' : ($stockServings > 0 ? $stockServings . ' left' : 'Out of stock'));
                        ?>
                        <article
                            class="pos-product-card"
                            data-product-card
                            data-product-id="<?= (int) $product['product_id'] ?>"
                            data-selected-variant-id="<?= e((string) $stockVariant['variant_id']) ?>"
                            data-search="<?= e($searchText) ?>"
                            data-category="<?= e((string) $product['category_id']) ?>"
                        >
                            <div class="pos-product-media">
                                <?php if ($product['image_path'] !== ''): ?>
                                    <img src="<?= app_url($product['image_path']) ?>" alt="" class="pos-product-image">
                                <?php else: ?>
                                    <div class="pos-product-image pos-product-placeholder" aria-hidden="true">G</div>
                                <?php endif; ?>
                            </div>
                            <div class="pos-product-info">
                                <p class="pos-product-category"><?= e($product['category_name']) ?></p>
                                <h2><?= e($product['product_name']) ?></h2>
                                <p class="pos-card-price-summary" aria-label="Size and flavor prices">
                                    <?php
                                    $priceVariants = $product['variants'];
                                    $sizeOrder = ['small' => 0, 's' => 0, 'medium' => 1, 'm' => 1, 'large' => 2, 'l' => 2];
                                    usort($priceVariants, static fn (array $a, array $b): int =>
                                        ($sizeOrder[mb_strtolower(trim((string) $a['size']))] ?? 3)
                                        <=> ($sizeOrder[mb_strtolower(trim((string) $b['size']))] ?? 3)
                                    );
                                    foreach ($priceVariants as $variant): ?>
                                        <?php
                                        $variantServings = (int) ($variant['available_servings'] ?? 0);
                                        $variantStatus = !$variant['recipe_configured'] ? 'Recipe not configured' : (!$variant['price_configured'] ? 'Price not configured' : ($variantServings > 0 ? $variantServings . ' left' : 'Out of stock'));
                                        $sizeLabel = trim((string) $variant['size']);
                                        $compactSize = ['small'=>'S', 'medium'=>'M', 'large'=>'L'][mb_strtolower($sizeLabel)] ?? $sizeLabel;
                                        $compactLabel = implode(' / ', array_filter([$compactSize, trim((string) $variant['flavor'])], static fn(string $label): bool => $label !== ''));
                                        if ($compactLabel === 'Standard') { $compactLabel = ''; }
                                        $displayPrice = $variant['price_configured'] ? APP_CURRENCY . preg_replace('/\.00$/', '', number_format((float) $variant['price'], 2, '.', '')) : 'Price not configured';
                                        ?>
                                        <span class="pos-card-price<?= !$variant['orderable'] ? ' is-unavailable' : '' ?>" data-card-price-variant="<?= (int) $variant['variant_id'] ?>" data-availability="<?= e($variantStatus) ?>" title="<?= e($variant['variant_label'] . ' — ' . $variantStatus) ?>">
                                            <span class="pos-card-price-separator" aria-hidden="true">·</span><span class="pos-card-price-value"><?= e(trim($compactLabel . ' ' . $displayPrice)) ?></span>
                                        </span>
                                    <?php endforeach; ?>
                                </p>
                                <p class="pos-card-availability" data-card-availability><?= e($stockStatus) ?></p>
                                <div class="pos-product-footer">
                                    <button
                                        class="pos-button pos-button--primary pos-add-button"
                                        type="button"
                                        data-open-product
                                        data-product-name="<?= e($product['product_name']) ?>"
                                        data-image-url="<?= e($product['image_path'] !== '' ? app_url($product['image_path']) : '') ?>"
                                        <?= !$stockAvailable ? 'disabled' : '' ?>
                                    >Customize</button>
                                </div>
                            </div>
                            <div class="pos-product-variants" hidden>
                                <?php foreach ($priceVariants as $variant): ?>
                                    <div
                                        data-product-variant
                                        data-variant-id="<?= e((string) $variant['variant_id']) ?>"
                                        data-variant-label="<?= e($variant['variant_label']) ?>"
                                        data-price="<?= e((string) $variant['price']) ?>"
                                        data-price-configured="<?= $variant['price_configured'] ? 'true' : 'false' ?>"
                                        data-orderable="<?= $variant['orderable'] ? 'true' : 'false' ?>"
                                        data-available-servings="<?= e((string) ($variant['available_servings'] ?? 0)) ?>"
                                        data-recipe-configured="<?= $variant['recipe_configured'] ? 'true' : 'false' ?>"
                                    >
                                        <?php foreach ($variant['addons'] as $addon): ?>
                                            <label
                                                data-addon-option
                                                data-addon-id="<?= e((string) $addon['id']) ?>"
                                                data-addon-name="<?= e($addon['name']) ?>"
                                                data-addon-price="<?= e((string) $addon['price']) ?>"
                                            ></label>
                                        <?php endforeach; ?>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>
                <p class="pos-no-results" data-no-results hidden>No products match your search.</p>
            <?php endif; ?>
        </section>

        <aside class="pos-order-panel" aria-label="Current order">
            <div class="pos-order-header">
                <div><p class="eyebrow">Order details</p><h2>Current order</h2></div>
                <button class="pos-button pos-button--destructive pos-clear-button" type="button" data-clear-cart disabled>Clear</button>
            </div>

            <form method="post" action="<?= app_url(CashCheckoutAccess::route('orders/save')) ?>" data-cashier-cart-form data-gcash-checkout="<?= $gcashAvailable ? 'true' : 'false' ?>" data-tax-url="<?= e(app_url(CashCheckoutAccess::route('pos/tax') . ($editingOrder !== null ? '?order_id=' . (int)$editingOrder['id'] : ''))) ?>" data-tax-source="<?= $editingOrder !== null ? 'saved' : 'current' ?>" data-tax-rate="<?= e($editingOrder !== null ? TaxService::savedRate($editingOrder) : TaxService::currentRate()) ?>" data-cash-checkout="<?= $cashAvailable ? 'true' : 'false' ?>">
                <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                <input type="hidden" name="request_token" value="<?= e($requestToken) ?>">
                <input type="hidden" name="order_id" value="<?= e((string) ($editingOrderId ?? '')) ?>">
                <input type="hidden" name="items_json" value="">
                <?php if ($editingOrder !== null): ?>
                    <input type="hidden" name="pending_edit_json" value="<?= e(json_encode(is_array($pendingEditActions ?? null) ? $pendingEditActions : ['fingerprint'=>PendingOrderIntegrity::selectionFingerprint($editingOrder),'removed_item_ids'=>[],'removed_addons'=>new stdClass()],JSON_THROW_ON_ERROR)) ?>">
                <?php endif; ?>
                <p class="pending-change-warning" data-pending-cart-warning role="status" hidden></p>
                <p class="pos-stock-message" data-tax-notice role="status" aria-live="polite" hidden></p>
                <div class="pos-cart-lines" data-cart-lines aria-live="polite">
                    <div class="pos-empty-cart">
                        <span aria-hidden="true">＋</span>
                        <p>No items in the current order yet.</p>
                        <small>Select a product to start a new order.</small>
                    </div>
                </div>
                <p class="pos-stock-message" data-stock-message role="status" aria-live="polite" hidden></p>
                <div class="pos-totals">
                    <div><span>Subtotal</span><strong data-cart-subtotal><?= e(APP_CURRENCY) ?>0.00</strong></div>
                    <div class="pos-total-row"><span>Total</span><strong data-cart-total><?= e(APP_CURRENCY) ?>0.00</strong></div>
                </div>

                <section class="pos-cash-calculator" aria-label="Cash change calculator">
                    <div class="pos-cash-calculator-row pos-calculator-repeat">
                        <span>Total amount</span>
                        <output data-calculator-total><?= e(APP_CURRENCY) ?>0.00</output>
                    </div>
                    <label class="pos-cash-input-field" for="pos-cash-received">Cash received
                        <span class="pos-cash-input-wrap">
                            <span aria-hidden="true"><?= e(APP_CURRENCY) ?></span>
                            <input
                                id="pos-cash-received"
                                type="text"
                                inputmode="decimal"
                                autocomplete="off"
                                aria-describedby="pos-cash-status"
                                data-cash-received
                                name="checkout_cash_received"
                                disabled
                            >
                        </span>
                    </label>
                    <div class="pos-cash-calculator-row pos-change-row">
                        <span>Change due</span>
                        <output data-change-due aria-live="polite">—</output>
                    </div>
                    <p class="pos-cash-status" id="pos-cash-status" data-cash-status role="status" aria-live="polite">
                        Add items to enable the calculator.
                    </p>
                </section>

                <p class="pos-payment-note" data-payment-method-status role="status" aria-live="polite">Select Cash or GCash, then Checkout.</p>
                <div class="pos-payment-options" aria-label="Payment options">
                    <button class="pos-button pos-button--secondary pos-payment-button" type="button" data-select-cash aria-pressed="false" disabled title="Select Cash payment">Cash</button>
                    <?php if ($gcashAvailable): ?><button class="pos-button pos-button--secondary pos-payment-button" type="button" data-gcash-checkout-submit aria-pressed="false" disabled>GCash</button><?php else: ?><button class="pos-button pos-button--secondary pos-payment-button" type="button" disabled title="<?= CashCheckoutAccess::gcashEnabled() ? 'GCash merchant QR has not been configured.' : 'Payment is not available yet' ?>">GCash</button><?php endif; ?>
                </div>
                <div class="pos-order-actions">
                <button class="pos-button pos-button--primary pos-checkout-button" type="submit" name="checkout_after_save" value="1" data-cash-checkout-submit disabled title="Select a payment method to checkout">Checkout</button>
                <button class="pos-button pos-button--secondary pos-save-pending" type="submit" data-save-order disabled>
                    <?= $editingOrder ? 'Save changes' : 'Save pending' ?>
                </button>
                </div>
            </form>
        </aside>
    </main>

    <dialog class="pos-customize-dialog" data-customize-dialog aria-labelledby="pos-customize-title">
        <form method="dialog" class="pos-customize-card">
            <header class="pos-customize-header">
            <button class="pos-button pos-button--secondary pos-button--icon pos-dialog-close" type="submit" value="cancel" formnovalidate aria-label="Close customization">×</button>
            <p class="eyebrow">Product options</p>
            <h2 id="pos-customize-title" data-customize-title>Product</h2>
            </header>
            <div class="pos-customize-body">
            <fieldset class="pos-customize-variant-field">
                <legend>Size and flavor</legend>
                <div class="pos-customize-variants" data-customize-variants></div>
            </fieldset>
            <div class="pos-customize-facts">
                <div><span>Price</span><strong class="pos-customize-price" data-customize-price></strong></div>
                <div><span>Availability</span><p class="pos-stock-status" data-customize-stock-badge role="status" aria-live="polite"></p></div>
            </div>
            <fieldset class="pos-customize-addons" data-customize-addons hidden>
                <legend>Add-ons</legend>
                <div data-customize-addon-list></div>
            </fieldset>
            <div class="pos-customize-quantity">
                <label for="pos-customize-quantity">Quantity</label>
                <div class="pos-customize-stepper">
                    <button class="pos-button pos-button--secondary" type="button" data-customize-decrease aria-label="Decrease quantity">&minus;</button>
                    <input id="pos-customize-quantity" type="number" min="1" max="99" value="1" data-customize-quantity required>
                    <button class="pos-button pos-button--secondary" type="button" data-customize-increase aria-label="Increase quantity">+</button>
                </div>
            </div>
            <p class="pos-stock-message" data-customize-stock-message role="status" aria-live="polite" hidden></p>
            <div class="pos-customize-total"><span>Item Total</span><output data-customize-total aria-live="polite"></output></div>
            </div>
            <div class="pos-dialog-actions">
                <button class="pos-button pos-button--secondary pos-dialog-cancel" type="submit" value="cancel" formnovalidate>Cancel</button>
                <button class="pos-button pos-button--primary pos-add-button" type="button" data-confirm-customization>Add to order</button>
            </div>
        </form>
    </dialog>

    <?php require APP_ROOT . '/app/Views/cashier/payment_modals.php'; ?>
    <script type="application/json" id="cashier-initial-cart"><?= json_encode($initialCart, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_THROW_ON_ERROR) ?></script>
    <script type="application/json" id="cashier-stock-data"><?= json_encode($cartStockData, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_THROW_ON_ERROR) ?></script>
    <script src="<?= app_url('assets/js/cart-stock.js?v=' . filemtime(APP_ROOT . '/public/assets/js/cart-stock.js')) ?>" defer></script>
    <script src="<?= app_url('assets/js/tax-preview.js?v=' . filemtime(APP_ROOT . '/public/assets/js/tax-preview.js')) ?>" defer></script>
    <script src="<?= app_url('assets/js/cashier.js?v=' . filemtime(APP_ROOT . '/public/assets/js/cashier.js')) ?>" defer></script>
</body>
</html>
