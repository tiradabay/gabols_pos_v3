<?php
$money = static fn($value): string => SalesReportService::money((string)$value);
$adminIcon = require APP_ROOT . '/app/Views/components/admin_icon.php';
$periodLabels = ['today' => 'Today', 'yesterday' => 'Yesterday', 'week' => 'This Week', 'month' => 'This Month'];
$trendLabel = $periodLabels[$chartAnalytics['trend_period']];
$productsLabel = $periodLabels[$chartAnalytics['products_period']];
// Presentation summaries use the returned paid-sales rows; reporting queries stay unchanged.
$periodSales = '0.00';
$periodTransactions = 0;
foreach ($chartAnalytics['sales_trend'] as $day) {
    $periodSales = bcadd($periodSales, (string)$day['gross_sales'], 2);
    $periodTransactions += (int)$day['paid_transactions'];
}
$periodAverage = $periodTransactions > 0 ? bcadd(bcdiv($periodSales, (string)$periodTransactions, 3), '0.005', 2) : '0.00';
$largestProductQuantity = max([1, ...array_map(static fn($product): int => (int)$product['quantity'], $chartAnalytics['top_products'])]);
$greetingPeriod = (int)date('G') < 12 ? 'morning' : ((int)date('G') < 18 ? 'afternoon' : 'evening');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e($title) ?> | <?= e(APP_NAME) ?></title>
    <link rel="stylesheet" href="<?= app_url('assets/css/global.css') ?>">
    <link rel="stylesheet" href="<?= app_url('assets/css/phase2.css') ?>">
    <link rel="stylesheet" href="<?= app_url('assets/css/admin.css?v=' . filemtime(APP_ROOT . '/public/assets/css/admin.css')) ?>">
    <link rel="stylesheet" href="<?= app_url('assets/css/admin-dashboard.css?v=' . filemtime(APP_ROOT . '/public/assets/css/admin-dashboard.css')) ?>">
    <script src="<?= app_url('assets/js/admin-dashboard-periods.js?v=' . filemtime(APP_ROOT . '/public/assets/js/admin-dashboard-periods.js')) ?>"></script>
    <script src="<?= app_url('assets/vendor/chartjs/chart.umd.min.js?v=4.5.1') ?>" defer></script>
    <script src="<?= app_url('assets/js/admin-dashboard.js?v=' . filemtime(APP_ROOT . '/public/assets/js/admin-dashboard.js')) ?>" defer></script>
    <script src="<?= app_url('assets/js/admin-notifications.js?v=' . filemtime(APP_ROOT . '/public/assets/js/admin-notifications.js')) ?>" defer></script>
</head>
<body class="dashboard-body admin-body admin-dashboard">
    <?php require APP_ROOT . '/app/Views/components/app_shell_start.php'; ?>
        <header class="topbar admin-dashboard-header">
            <span class="admin-header-page"><?= $adminIcon('dashboard', 'admin-ui-icon') ?>Dashboard</span>
            <div class="admin-header-account">
                <?php require APP_ROOT . '/app/Views/admin/components/inventory_notifications.php'; ?>
                <a class="admin-header-identity" href="<?= app_url('account/profile') ?>" aria-label="Open your profile settings">
                    <span class="admin-header-avatar" role="img" aria-label="<?= e('Profile picture for ' . $adminDisplayName) ?>">
                        <svg viewBox="0 0 48 48" aria-hidden="true"><circle cx="24" cy="17" r="7"></circle><path d="M10 40v-3a14 14 0 0 1 28 0v3"></path></svg>
                        <?php if ($adminProfile['picture_token']): ?><span class="admin-header-photo" style="background-image: url('<?= e(app_url('account/profile/picture?v=' . $adminProfile['picture_token'])) ?>')" aria-hidden="true"></span><?php endif; ?>
                    </span>
                    <span class="admin-header-details"><span class="admin-header-name"><?= e($adminDisplayName) ?></span><span class="admin-header-role"><?= e($_SESSION['user_role_name'] ?? 'Unassigned') ?></span></span>
                    <?= $adminIcon('chevron', 'admin-ui-icon admin-profile-chevron') ?>
                </a>
            </div>
        </header>
        <div class="app-page-content admin-analytics" data-dashboard-charts>
        <section class="admin-dashboard-greeting" aria-labelledby="dashboard-greeting">
            <h1 id="dashboard-greeting">Good <?= e($greetingPeriod) ?>, <?= e($adminDisplayName) ?>!</h1>
            <p>Welcome to Gabol’s Coffee &amp; More Admin Panel.</p>
        </section>
       
        <section class="report-summary" aria-label="Sales and stock overview">
            <article class="stat-card dashboard-sales-kpi"><span class="dashboard-kpi-icon"><?= $adminIcon('coins', 'admin-ui-icon') ?></span><div class="dashboard-kpi-content"><span class="stat-label">Today's Sales</span><strong class="report-metric" data-dashboard-metric="today_sales"><?= e($money($analytics['today']['gross_sales'])) ?></strong><a class="report-text-link" href="<?= app_url('admin/reports?period=today') ?>">View today's report</a></div></article>
            <article class="stat-card"><span class="dashboard-kpi-icon"><?= $adminIcon('cart', 'admin-ui-icon') ?></span><div class="dashboard-kpi-content"><span class="stat-label">Transactions</span><strong class="report-metric" data-dashboard-metric="today_transactions"><?= number_format($analytics['today']['paid_transactions']) ?></strong><span class="muted-copy">Completed payments today</span></div></article>
            <article class="stat-card"><span class="dashboard-kpi-icon"><?= $adminIcon('warning', 'admin-ui-icon') ?></span><div class="dashboard-kpi-content"><span class="stat-label">Low Stock</span><strong class="report-metric" data-dashboard-metric="low_stock"><?= e((string)$lowStockCount) ?></strong><a class="report-text-link" href="<?= app_url('admin/inventory') ?>">Review inventory</a></div></article>
            <article class="stat-card"><span class="dashboard-kpi-icon"><?= $adminIcon('calendar', 'admin-ui-icon') ?></span><div class="dashboard-kpi-content"><span class="stat-label">Monthly Sales</span><strong class="report-metric" data-dashboard-metric="monthly_sales"><?= e($money($analytics['month']['gross_sales'])) ?></strong><a class="report-text-link" href="<?= app_url('admin/reports?period=month') ?>">View monthly report</a></div></article>
        </section>
        <?php if ($analytics['today']['inconsistent_transactions'] > 0 || $analytics['month']['inconsistent_transactions'] > 0): ?><p class="flash-message error" role="alert">Some saved order/payment totals differ. Review the Sales Report before closing the period.</p><?php endif; ?>
        <div class="analytics-charts">
            <section class="panel-section analytics-chart-panel" aria-labelledby="sales-trend-title">
                <div class="panel-header"><div><h2 id="sales-trend-title"><?= $adminIcon('chart', 'admin-ui-icon') ?>Sales Trend</h2><p class="muted-copy" id="sales-trend-description"><?= e($trendLabel) ?> · <?= e($chartAnalytics['trend_filters']['date_from']) ?> – <?= e($chartAnalytics['trend_filters']['date_to']) ?> · PHT</p></div>
                    <form class="dashboard-period-form" method="get" action="<?= app_url('admin/dashboard') ?>">
                        <input type="hidden" name="products_period" value="<?= e($chartAnalytics['products_period']) ?>">
                        <select name="trend_period" aria-label="Sales Trend period" data-dashboard-period-select><?php foreach ($periodLabels as $value => $label): ?><option value="<?= e($value) ?>" <?= $chartAnalytics['trend_period'] === $value ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select>
                        <button type="submit" class="small-button" data-period-apply>Apply</button>
                    </form>
                </div>
                <p class="analytics-chart-status muted-copy" data-chart-status="trend" role="status">Daily paid amounts are listed below.</p>
                <div class="analytics-chart-frame" data-chart-frame="trend">
    <canvas
        id="dashboard-sales-trend"
        role="img"
        aria-label="<?= e('Successful paid sales · ' . $trendLabel) ?>"
        aria-describedby="sales-trend-description"
    >
        Daily sales figures are available in the table below.
    </canvas>

    <?php if ($periodTransactions === 0): ?>
        <div class="dashboard-chart-empty">
            <strong>No sales recorded yet.</strong>
            <span>
                Sales will appear here once you start transacting<br>
                at the Point of Sale.
            </span>
        </div>
    <?php endif; ?>
</div>
                <details class="analytics-chart-data" data-chart-table="trend" open><summary>View daily figures</summary>
                    <div class="table-shell"><table class="data-table"><caption class="analytics-table-caption">Daily successful paid sales · Philippine Time</caption><thead><tr><th scope="col">Date</th><th scope="col">Transactions</th><th scope="col">Paid sales</th></tr></thead><tbody>
                    <?php foreach ($chartAnalytics['sales_trend'] as $day): ?><tr><td><?= e($day['sale_date']) ?></td><td><?= number_format($day['paid_transactions']) ?></td><td class="report-money"><?= e($money($day['gross_sales'])) ?></td></tr><?php endforeach; ?>
                    </tbody></table></div>
                </details>
                <dl class="dashboard-trend-summary" aria-label="Selected period summary">
                    <div><dt>Total Sales</dt><dd><?= e($money($periodSales)) ?></dd></div>
                    <div><dt>Transactions</dt><dd><?= number_format($periodTransactions) ?></dd></div>
                    <div><dt>Average Sale</dt><dd><?= e($money($periodAverage)) ?></dd></div>
                </dl>
            </section>
            <section class="panel-section analytics-chart-panel dashboard-products-panel" aria-labelledby="top-products-title">
                <div class="panel-header"><div><h2 id="top-products-title"><?= $adminIcon('star', 'admin-ui-icon') ?>Top Products</h2><p class="muted-copy" id="top-products-description"><?= e($productsLabel) ?> · Top 5 by quantity sold</p></div>
                    <form class="dashboard-period-form" method="get" action="<?= app_url('admin/dashboard') ?>">
                        <input type="hidden" name="trend_period" value="<?= e($chartAnalytics['trend_period']) ?>">
                        <select name="products_period" aria-label="Top Products period" data-dashboard-period-select><?php foreach ($periodLabels as $value => $label): ?><option value="<?= e($value) ?>" <?= $chartAnalytics['products_period'] === $value ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select>
                        <button type="submit" class="small-button" data-period-apply>Apply</button>
                    </form>
                </div>
                <p class="analytics-chart-status muted-copy" data-chart-status="products" data-empty="<?= $chartAnalytics['top_products'] ? 'false' : 'true' ?>" role="status" <?= $chartAnalytics['top_products'] ? 'hidden' : '' ?>><?= $chartAnalytics['top_products'] ? 'Paid product quantities are listed below.' : 'No sales yet for this period.' ?></p>
                <?php if ($chartAnalytics['top_products']): ?>
                    <div class="dashboard-product-breakdown" data-chart-table="products">
                        <ol class="dashboard-product-list" aria-label="Top products by paid quantity">
                        <?php foreach ($chartAnalytics['top_products'] as $index => $product): ?>
                            <li <?= $index === 0 ? 'data-dashboard-top-product="true"' : '' ?>>
                                <span class="dashboard-product-rank" aria-label="Rank <?= $index + 1 ?>"><?= $index + 1 ?></span>
                                <span class="dashboard-product-thumbnail" aria-hidden="true"><?= $adminIcon('cup', 'admin-ui-icon') ?><?php if ($product['image_path'] !== ''): ?><img src="<?= e(app_url($product['image_path'])) ?>" alt="" loading="lazy" decoding="async" data-dashboard-product-image><?php endif; ?></span>
                                <div class="dashboard-product-name"><strong><?= e($product['product_name']) ?></strong><span><?= number_format((int)$product['quantity']) ?> sold</span></div>
                                <div class="dashboard-product-sales"><strong><?= e($money($product['item_sales'])) ?></strong></div>
                                <meter class="dashboard-product-meter" min="0" max="<?= $largestProductQuantity ?>" value="<?= (int)$product['quantity'] ?>" aria-label="<?= e($product['product_name'] . ': ' . $product['quantity'] . ' sold; highest quantity ' . $largestProductQuantity) ?>"><?= (int)$product['quantity'] ?> sold</meter>
                            </li>
                        <?php endforeach; ?>
                        </ol>
                        <p class="dashboard-product-note">Saved item sales before tax.</p>
                    </div>
                <?php endif; ?>
                <?php if ($chartAnalytics['top_products']): ?>
                    <details class="dashboard-products-chart" data-product-quantity-chart><summary>View quantity chart</summary>
                <div class="analytics-chart-frame" data-chart-frame="products" hidden><canvas id="dashboard-top-products" role="img" aria-label="<?= e('Top five products by paid quantity sold · ' . $productsLabel) ?>" aria-describedby="top-products-description">Product quantities are available in the table below.</canvas></div>
                    </details>
                <?php endif; ?>
            </section>
        </div>
        <script type="application/json" id="dashboard-chart-data"><?= json_encode(['trend_period' => $chartAnalytics['trend_period'], 'products_period' => $chartAnalytics['products_period'], 'trend' => $chartAnalytics['sales_trend'], 'products' => $chartAnalytics['top_products']], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) ?></script>
        <div class="admin-operational-grid">
        <section class="panel-section dashboard-recent" aria-labelledby="recent-transactions-title">
            <div class="panel-header"><div><h2 id="recent-transactions-title"><?= $adminIcon('receipt', 'admin-ui-icon') ?>Recent Transactions</h2><p class="muted-copy">Latest completed orders from your store.</p></div><a class="dashboard-view-all" href="<?= app_url('admin/payments') ?>">View All <span aria-hidden="true">›</span></a></div>
            <?php if ($analytics['recent']): ?>
                <div class="table-shell"><table class="data-table dashboard-recent-table"><thead><tr><th scope="col">Order ID</th><th scope="col">Cashier</th><th scope="col">Amount</th><th scope="col">Status</th></tr></thead><tbody>
                <?php foreach ($analytics['recent'] as $payment): ?><tr data-payment-id="<?= (int)$payment['payment_id'] ?>"><td data-label="Order ID"><a class="dashboard-order-link" href="<?= app_url('admin/payments/receipt?payment_id=' . (int)$payment['payment_id']) ?>" aria-label="<?= e('View receipt for ' . $payment['order_reference']) ?>"><?= e($payment['order_reference']) ?></a><span class="table-subtext"><?= e($payment['paid_at']) ?> PHT</span></td><td data-label="Cashier"><?= e($payment['cashier_name']) ?></td><td data-label="Amount" class="report-money"><?= e($money($payment['amount'])) ?></td><td data-label="Status"><span class="status-badge status-active">Completed</span></td></tr><?php endforeach; ?>
                </tbody></table></div>
            <?php else: ?><div class="dashboard-operational-empty"><?= $adminIcon('receipt', 'admin-ui-icon') ?><div><strong>No completed payments today.</strong><p>Completed orders will appear here after payment.</p></div></div><?php endif; ?>
        </section>
        <section class="panel-section dashboard-inventory-alerts" aria-labelledby="inventory-alerts-title">
            <div class="panel-header"><div><h2 id="inventory-alerts-title"><?= $adminIcon('bell', 'admin-ui-icon') ?>Inventory Alerts</h2><p class="muted-copy">Items that need your attention.</p></div><a class="dashboard-view-all" href="<?= app_url('admin/inventory') ?>">View All <span aria-hidden="true">›</span></a></div>
            <?php if ($lowStock): ?>
                <ul class="dashboard-stock-alerts">
                <?php foreach ($lowStock as $ingredient): $isOut = $ingredient['stock_status'] === 'out of stock'; ?>
                    <li class="dashboard-stock-alert <?= $isOut ? 'is-out' : 'is-low' ?>">
                        <?= $adminIcon('warning', 'admin-ui-icon') ?>
                        <div><strong><?= e($ingredient['name']) ?></strong><p><?= $isOut ? 'Out of stock — Restock immediately.' : 'Low stock — ' . e(rtrim(rtrim(number_format((float)$ingredient['current_quantity'], 3, '.', ''), '0'), '.') . ' ' . $ingredient['unit']) . ' remaining.' ?><span class="dashboard-stock-threshold">Minimum: <?= e(rtrim(rtrim(number_format((float)$ingredient['minimum_quantity'], 3, '.', ''), '0'), '.') . ' ' . $ingredient['unit']) ?></span></p></div>
                        <span class="status-badge <?= $isOut ? 'status-inactive' : 'status-warning' ?>"><?= $isOut ? 'Out of Stock' : 'Low Stock' ?></span>
                    </li>
                <?php endforeach; ?>
                </ul>
            <?php else: ?><div class="dashboard-operational-empty dashboard-inventory-clear"><?= $adminIcon('security', 'admin-ui-icon') ?><div><strong>All caught up!</strong><p>No low-stock or out-of-stock inventory items at the moment.</p></div></div><?php endif; ?>
        </section>
        </div>
        </div>
    <?php require APP_ROOT . '/app/Views/components/app_shell_end.php'; ?>
</body>
</html>
