<?php
$dashboardIcon = require APP_ROOT . '/app/Views/components/admin_icon.php';
$dashboardCan = static fn(string $permission): bool => in_array($permission, $_SESSION['user_permissions'] ?? [], true);
$dashboardProfilePresentation = true;
$money = static fn($value): string => SalesReportService::money((string)$value);
$periodLabels = ['today'=>'Today', 'yesterday'=>'Yesterday', 'week'=>'This Week', 'month'=>'This Month'];
$trendLabel = $periodLabels[$chartAnalytics['trend_period']];
$productsLabel = $periodLabels[$chartAnalytics['products_period']];
$cashierDisplayName = trim($user['full_name']) !== '' ? $user['full_name'] : $user['username'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e($title) ?> | <?= e(APP_NAME) ?></title>
    <link rel="stylesheet" href="<?= app_url('assets/css/global.css') ?>">
    <link rel="stylesheet" href="<?= app_url('assets/css/cashier.css?v=' . filemtime(APP_ROOT . '/public/assets/css/cashier.css')) ?>">
    <link rel="stylesheet" href="<?= app_url('assets/css/admin.css?v=' . filemtime(APP_ROOT . '/public/assets/css/admin.css')) ?>">
    <link rel="stylesheet" href="<?= app_url('assets/css/cashier-dashboard.css?v=' . filemtime(APP_ROOT . '/public/assets/css/cashier-dashboard.css')) ?>">
    <script src="<?= app_url('assets/js/admin-dashboard-periods.js?v=' . filemtime(APP_ROOT . '/public/assets/js/admin-dashboard-periods.js')) ?>" data-dashboard-role="cashier"></script>
    <script src="<?= app_url('assets/js/cashier-profile.js?v=' . filemtime(APP_ROOT . '/public/assets/js/cashier-profile.js')) ?>" defer></script>
    <script src="<?= app_url('assets/vendor/chartjs/chart.umd.min.js?v=4.5.1') ?>" defer></script>
    <script src="<?= app_url('assets/js/cashier-dashboard.js?v=' . filemtime(APP_ROOT . '/public/assets/js/cashier-dashboard.js')) ?>" defer></script>
</head>
<body class="dashboard-body cashier-body cashier-dashboard">
    <?php require APP_ROOT . '/app/Views/components/app_shell_start.php'; ?>

        <header class="topbar admin-dashboard-header">
            <div>
                <p class="admin-header-page"><?= e($_SESSION['user_role_name'] ?? 'Unassigned') ?></p>
            </div>
            <?php require APP_ROOT . '/app/Views/cashier/components/profile_menu.php'; ?>
        </header>

        <div class="app-page-content admin-analytics" data-cashier-dashboard-charts>
        <section class="cashier-dashboard-welcome admin-dashboard-greeting" aria-labelledby="cashier-welcome-title">
            <h2 id="cashier-welcome-title">Welcome back, <?= e($cashierDisplayName) ?>!</h2>
            <p>Ready to serve another great order today?</p>
        </section>
        <section class="cashier-kpis report-summary" aria-label="My sales overview">
            <article class="stat-card dashboard-sales-kpi"><span class="dashboard-kpi-icon"><?= $dashboardIcon('coins', 'admin-ui-icon') ?></span><div class="dashboard-kpi-content"><span class="stat-label">Today's Sales</span><strong class="cashier-kpi-value report-metric" data-cashier-metric="today_sales"><?= e($money($analytics['today']['gross_sales'])) ?></strong><span class="muted-copy">Successful paid amounts</span></div></article>
            <article class="stat-card"><span class="dashboard-kpi-icon"><?= $dashboardIcon('cart', 'admin-ui-icon') ?></span><div class="dashboard-kpi-content"><span class="stat-label">Today's Transactions</span><strong class="cashier-kpi-value report-metric" data-cashier-metric="today_transactions"><?= number_format($analytics['today']['paid_transactions']) ?></strong><span class="muted-copy">Completed payments today</span></div></article>
            <article class="stat-card"><span class="dashboard-kpi-icon"><?= $dashboardIcon('cup', 'admin-ui-icon') ?></span><div class="dashboard-kpi-content"><span class="stat-label">Items Sold Today</span><strong class="cashier-kpi-value report-metric" data-cashier-metric="items_sold"><?= number_format($analytics['today']['items_sold']) ?></strong><span class="muted-copy">Product units on paid orders</span></div></article>
            <article class="stat-card"><span class="dashboard-kpi-icon"><?= $dashboardIcon('clipboard', 'admin-ui-icon') ?></span><div class="dashboard-kpi-content"><span class="stat-label">Pending Orders</span><strong class="cashier-kpi-value report-metric" data-cashier-metric="pending_orders"><?= number_format($pendingOrderCount) ?></strong><?php if ($dashboardCan('orders')): ?><a class="cashier-kpi-link report-text-link" href="<?= app_url('cashier/orders') ?>">View pending orders</a><?php endif; ?></div></article>
        </section>
        <div class="cashier-analytics-charts analytics-charts">
            <section class="panel-section cashier-chart-panel analytics-chart-panel" aria-labelledby="my-sales-trend-title">
                <div class="panel-header"><div><h2 id="my-sales-trend-title"><?= $dashboardIcon('chart', 'admin-ui-icon') ?>Sales Trend</h2><p class="muted-copy" id="my-sales-trend-description"><?= e($trendLabel) ?> · <?= e($chartAnalytics['trend_filters']['date_from']) ?> – <?= e($chartAnalytics['trend_filters']['date_to']) ?> · PHT</p></div><form class="dashboard-period-form" method="get" action="<?= app_url('cashier/dashboard') ?>"><input type="hidden" name="products_period" value="<?= e($chartAnalytics['products_period']) ?>"><select name="trend_period" aria-label="Sales Trend period" data-dashboard-period-select><?php foreach ($periodLabels as $value=>$label): ?><option value="<?= e($value) ?>" <?= $chartAnalytics['trend_period']===$value?'selected':'' ?>><?= e($label) ?></option><?php endforeach; ?></select><button type="submit" class="small-button" data-period-apply>Apply</button></form></div>
                <p class="cashier-chart-status analytics-chart-status muted-copy" data-cashier-chart-status="trend" role="status">Your daily paid figures are listed below.</p>
                <div class="cashier-chart-frame analytics-chart-frame" data-cashier-chart-frame="trend" data-chart-frame="trend" hidden><canvas id="cashier-sales-trend" role="img" aria-label="<?= e('My successful paid sales · ' . $trendLabel) ?>" aria-describedby="my-sales-trend-description">Your daily sales figures are available in the table below.</canvas></div>
                <details class="cashier-chart-data analytics-chart-data" data-cashier-chart-table="trend" open><summary>View my daily figures</summary>
                    <div class="table-shell"><table class="data-table"><caption>My daily successful paid sales · PHT</caption><thead><tr><th scope="col">Date</th><th scope="col">Transactions</th><th scope="col">Paid sales</th></tr></thead><tbody>
                    <?php foreach ($chartAnalytics['sales_trend'] as $day): ?><tr><td><?= e($day['sale_date']) ?></td><td><?= number_format($day['paid_transactions']) ?></td><td class="cashier-chart-money"><?= e($money($day['gross_sales'])) ?></td></tr><?php endforeach; ?>
                    </tbody></table></div>
                </details>
            </section>
            <section class="panel-section cashier-chart-panel analytics-chart-panel" aria-labelledby="my-top-products-title" data-cashier-products-panel>
                <div class="panel-header"><div><h2 id="my-top-products-title"><?= $dashboardIcon('star', 'admin-ui-icon') ?>Top Products</h2><p class="muted-copy" id="my-top-products-description"><?= e($productsLabel) ?> · Top 5 by quantity sold</p></div><form class="dashboard-period-form" method="get" action="<?= app_url('cashier/dashboard') ?>"><input type="hidden" name="trend_period" value="<?= e($chartAnalytics['trend_period']) ?>"><select name="products_period" aria-label="Top Products period" data-dashboard-period-select><?php foreach ($periodLabels as $value=>$label): ?><option value="<?= e($value) ?>" <?= $chartAnalytics['products_period']===$value?'selected':'' ?>><?= e($label) ?></option><?php endforeach; ?></select><button type="submit" class="small-button" data-period-apply>Apply</button></form></div>
                <p class="cashier-chart-status analytics-chart-status muted-copy" data-cashier-chart-status="products" data-empty="<?= $chartAnalytics['top_products'] ? 'false' : 'true' ?>" role="status"><?= $chartAnalytics['top_products'] ? 'Your paid product quantities are listed below.' : 'No sales for this period.' ?></p>
                <?php if ($chartAnalytics['top_products']): ?>
                <div class="dashboard-product-breakdown" data-cashier-chart-table="products">
                    <ol class="dashboard-product-list" aria-label="My top products by paid quantity">
                    <?php foreach ($chartAnalytics['top_products'] as $product): ?>
                        <li><span class="dashboard-product-thumbnail" aria-hidden="true"><?= $dashboardIcon('cup', 'admin-ui-icon') ?><?php if (($product['image_path'] ?? '') !== ''): ?><img src="<?= e(app_url($product['image_path'])) ?>" alt="" loading="lazy" decoding="async" data-dashboard-product-image><?php endif; ?></span><div class="dashboard-product-name"><strong><?= e($product['product_name']) ?></strong><span><?= number_format((int)$product['quantity']) ?> sold</span></div><div class="dashboard-product-sales"><strong><?= e($money($product['item_sales'])) ?></strong></div></li>
                    <?php endforeach; ?>
                    </ol><p class="dashboard-product-note">Saved item sales before tax.</p>
                </div>
                <details class="dashboard-products-chart" data-product-quantity-chart><summary>View quantity chart</summary><div class="cashier-chart-frame analytics-chart-frame" data-cashier-chart-frame="products" hidden><canvas id="cashier-top-products" role="img" aria-label="<?= e('My top five products by paid quantity sold · ' . $productsLabel) ?>" aria-describedby="my-top-products-description">Product quantities are available in the list above.</canvas></div></details>
                <?php endif; ?>
            </section>
        </div>
        <script type="application/json" id="cashier-dashboard-chart-data"><?= json_encode(['trend_period'=>$chartAnalytics['trend_period'], 'products_period'=>$chartAnalytics['products_period'], 'trend' => $chartAnalytics['sales_trend'], 'products' => array_map(static fn($product) => ['product_name' => $product['product_name'], 'quantity' => $product['quantity']], $chartAnalytics['top_products'])], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) ?></script>

        <section class="panel-section">
            <div class="panel-header">
                <h2><?= $dashboardIcon('receipt', 'admin-ui-icon') ?>Recent orders</h2>
                <?php if ($dashboardCan('orders')): ?><a class="small-button" href="<?= app_url('cashier/orders') ?>">All orders</a><?php endif; ?>
            </div>
            <?php if ($recentOrders): ?>
                <div class="table-shell">
                    <table class="data-table cashier-recent-table">
                        <thead><tr><th>Order</th><th>Status</th><th>Total</th><th>Created</th><?php if ($dashboardCan('orders')): ?><th>Actions</th><?php endif; ?></tr></thead>
                        <tbody>
                        <?php foreach ($recentOrders as $order): ?>
                            <tr>
                                <td data-label="Order"><?= e($order['order_reference']) ?></td>
                                <td data-label="Status"><span class="status-badge <?= $order['status'] === 'Paid' ? 'status-active' : ($order['status'] === 'Pending' ? 'status-warning' : 'status-inactive') ?>"><?= e($order['status']) ?></span></td>
                                <td data-label="Total"><?= e(APP_CURRENCY) ?><?= e((string) $order['total']) ?></td>
                                <td data-label="Created"><?= e((string) $order['created_at']) ?></td>
                                <?php if ($dashboardCan('orders')): ?><td data-label="Actions"><a class="small-button" href="<?= app_url('cashier/orders?view=' . (int) $order['id']) ?>">View</a></td><?php endif; ?>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php else: ?>
                <div class="empty-panel"><p>No orders yet.<?php if ($dashboardCan('pos')): ?> Start a new sale from the POS.<?php endif; ?></p></div>
            <?php endif; ?>
            <?php if ($dashboardCan('payments')): ?><p class="muted-copy">Find completed payments and reprint receipts in <a href="<?= app_url('cashier/payments') ?>">Payment History</a>.</p><?php endif; ?>
        </section>
        </div>
    <?php require APP_ROOT . '/app/Views/components/app_shell_end.php'; ?>
</body>
</html>
