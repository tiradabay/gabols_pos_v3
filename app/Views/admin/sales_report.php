<?php require_once APP_ROOT . '/app/Helpers/CashCheckoutAccess.php'; ?>
<?php
$money = static fn($value): string => SalesReportService::money((string)$value);
$summary = $report['summary'] ?? null;
$periods = ['today' => 'Today', 'week' => 'This week', 'month' => 'This month', 'custom' => 'Custom range'];
$periodUrl = static function (string $period) use ($filters): string {
    $query = ['period' => $period, 'cashier_id' => $filters['cashier_id'], 'method' => $filters['method']];
    if ($period === 'custom') { $query += ['date_from' => $filters['date_from'], 'date_to' => $filters['date_to']]; }
    return app_url('admin/reports') . '?' . http_build_query($query);
};
$historyUrl = app_url(($_SESSION['user_role'] ?? 'admin').'/payments') . '?' . http_build_query([
    'date_from' => $filters['date_from'], 'date_to' => $filters['date_to'],
    'cashier_id' => $filters['cashier_id'], 'method' => $filters['method']]);
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e($title) ?> | <?= e(APP_NAME) ?></title>
    <link rel="stylesheet" href="<?= app_url('assets/css/global.css') ?>">
    <link rel="stylesheet" href="<?= app_url('assets/css/phase2.css') ?>">
    <link rel="stylesheet" href="<?= app_url('assets/css/admin.css?v=' . filemtime(APP_ROOT . '/public/assets/css/admin.css')) ?>">
    <link rel="stylesheet" href="<?= app_url('assets/css/ingredient-costing.css?v=' . filemtime(APP_ROOT . '/public/assets/css/ingredient-costing.css')) ?>">
</head>
<body class="dashboard-body admin-body">
<?php require APP_ROOT . '/app/Views/components/app_shell_start.php'; ?>
    <header class="topbar">
        <div><p class="eyebrow">Sales &amp; Reports</p><h1>Sales Report</h1></div>
        <?php if (in_array('payments', $_SESSION['user_permissions'] ?? [], true)): ?><div class="topbar-actions"><a class="small-button" href="<?= e($historyUrl) ?>">Payment History</a></div><?php endif; ?>
    </header>
    <div class="app-page-content admin-sales-report">
        <section class="panel-section report-filters" aria-label="Sales report filters">
            <nav class="report-periods" aria-label="Report period">
                <?php foreach ($periods as $value => $label): ?>
                    <a class="small-button <?= $filters['period'] === $value ? 'is-selected' : '' ?>" href="<?= e($periodUrl($value)) ?>" <?= $filters['period'] === $value ? 'aria-current="page"' : '' ?>><?= e($label) ?></a>
                <?php endforeach; ?>
            </nav>
            <form method="get" action="<?= app_url('admin/reports') ?>" class="report-filter-form">
                <input type="hidden" name="period" value="custom">
                <label>From date<input type="date" name="date_from" value="<?= e($filters['date_from']) ?>" required></label>
                <label>To date<input type="date" name="date_to" value="<?= e($filters['date_to']) ?>" required></label>
                <label>Cashier<select name="cashier_id"><option value=""><?= ($_SESSION['user_role'] ?? 'admin') === 'admin' ? 'All cashiers' : 'My records' ?></option>
                    <?php foreach ($report['cashiers'] ?? [] as $cashier): ?><option value="<?= (int)$cashier['id'] ?>" <?= $filters['cashier_id'] === (string)$cashier['id'] ? 'selected' : '' ?>><?= e($cashier['full_name'] . ' (' . $cashier['username'] . ')') ?></option><?php endforeach; ?>
                </select></label>
                <label>Payment method<select name="method"><option value="">All methods</option><option value="Cash" <?= $filters['method'] === 'Cash' ? 'selected' : '' ?>>Cash</option><option value="GCash" <?= $filters['method'] === 'GCash' ? 'selected' : '' ?>>GCash<?= CashCheckoutAccess::gcashEnabled() ? '' : ' (history only)' ?></option></select></label>
                <div class="form-actions"><button class="primary-button" type="submit">Apply filters</button><a class="small-button" href="<?= app_url('admin/reports') ?>">Reset</a></div>
            </form>
            <p class="muted-copy report-note"><?= e($filters['date_from']) ?> – <?= e($filters['date_to']) ?> · Philippine Time (PHT). Weeks run Monday–Sunday. Only successful payments on Paid orders are included. Dates use payment completion time.</p>
        </section>
        <?php if ($error !== ''): ?><p class="flash-message error" role="alert"><?= e($error) ?></p><?php endif; ?>
        <?php if ($summary !== null): ?>
        <section class="report-summary" aria-label="Paid sales summary">
            <article class="stat-card"><span class="stat-label">Gross paid sales</span><strong class="report-metric" data-report-metric="gross_sales"><?= e($money($summary['gross_sales'])) ?></strong><span class="muted-copy">Saved payment amounts, including tax</span></article>
            <article class="stat-card"><span class="stat-label">Paid transactions</span><strong class="report-metric" data-report-metric="paid_transactions"><?= number_format($summary['paid_transactions']) ?></strong><span class="muted-copy">One payment per completed order</span></article>
            <article class="stat-card"><span class="stat-label">Average transaction</span><strong class="report-metric" data-report-metric="average_transaction"><?= e($money($summary['average_transaction'])) ?></strong><span class="muted-copy">Average saved paid amount</span></article>
            <article class="stat-card"><span class="stat-label">Items sold</span><strong class="report-metric" data-report-metric="items_sold"><?= number_format($summary['items_sold']) ?></strong><span class="muted-copy">Product units from order details</span></article>
        </section>
        <?php $profit=$report['profit']; $profitFilters=$filters; $profitSelectable=false; require APP_ROOT.'/app/Views/admin/components/profit_summary.php'; ?>
        <div class="report-saved-totals" aria-label="Saved financial totals">
            <span>Saved subtotal <strong data-report-metric="subtotal"><?= e($money($summary['subtotal'])) ?></strong></span>
            <span>Stored tax <strong data-report-metric="tax"><?= e($money($summary['tax'])) ?></strong></span>
            <span>Saved order total <strong><?= e($money($summary['stored_total'])) ?></strong></span>
        </div>
        <?php if ($summary['inconsistent_transactions'] > 0): ?><p class="flash-message error" role="alert"><?= (int)$summary['inconsistent_transactions'] ?> completed transaction(s) have inconsistent saved order/payment totals. Gross sales still reflect the saved payments; review the records in Payment History.</p><?php endif; ?>
        <?php if ($summary['paid_transactions'] === 0): ?><div class="empty-panel"><p>No completed payments match this period and filters.</p></div><?php endif; ?>
        <section class="panel-section" aria-labelledby="sales-date-title">
            <div class="panel-header"><h2 id="sales-date-title">Sales by date</h2><span class="muted-copy">Newest first · PHT</span></div>
            <?php if ($report['by_date']): ?><div class="table-shell"><table class="data-table"><thead><tr><th scope="col">Date</th><th scope="col">Paid transactions</th><th scope="col">Subtotal</th><th scope="col">Stored tax</th><th scope="col">Paid sales</th></tr></thead><tbody>
            <?php foreach ($report['by_date'] as $row): ?><tr><td><?= e($row['sale_date']) ?></td><td><?= number_format((int)$row['paid_transactions']) ?></td><td><?= e($money($row['subtotal'])) ?></td><td><?= e($money($row['tax'])) ?></td><td class="report-money"><?= e($money($row['gross_sales'])) ?></td></tr><?php endforeach; ?>
            </tbody></table></div><?php else: ?><p class="muted-copy">No paid sales in this period.</p><?php endif; ?>
        </section>
        <div class="report-grid">
            <section class="panel-section" aria-labelledby="sales-cashier-title"><div class="panel-header"><h2 id="sales-cashier-title">Sales by cashier</h2></div>
                <?php if ($report['by_cashier']): ?><div class="table-shell"><table class="data-table"><thead><tr><th scope="col">Cashier</th><th scope="col">Paid transactions</th><th scope="col">Paid sales</th></tr></thead><tbody>
                <?php foreach ($report['by_cashier'] as $row): ?><tr><td><?= e($row['cashier_name']) ?></td><td><?= number_format((int)$row['paid_transactions']) ?></td><td class="report-money"><?= e($money($row['gross_sales'])) ?></td></tr><?php endforeach; ?>
                </tbody></table></div><?php else: ?><p class="muted-copy">No cashier sales match the filters.</p><?php endif; ?>
            </section>
            <section class="panel-section" aria-labelledby="sales-method-title"><div class="panel-header"><h2 id="sales-method-title">Payment methods</h2></div>
                <div class="table-shell"><table class="data-table"><thead><tr><th scope="col">Method</th><th scope="col">Paid transactions</th><th scope="col">Paid sales</th></tr></thead><tbody>
                <?php foreach ($report['methods'] as $row): ?><tr><td><?= e($row['method']) ?><?= $row['method'] === 'GCash' && !CashCheckoutAccess::gcashEnabled() ? '<span class="table-subtext">Collection is OFF</span>' : '' ?></td><td><?= number_format((int)$row['paid_transactions']) ?></td><td class="report-money"><?= e($money($row['gross_sales'])) ?></td></tr><?php endforeach; ?>
                </tbody></table></div>
            </section>
        </div>
        <section class="panel-section" aria-labelledby="top-products-title"><div class="panel-header"><h2 id="top-products-title">Top-selling products</h2><span class="muted-copy">Top 5 by quantity</span></div>
            <?php if ($report['top_products']): ?><ol class="report-top-products">
            <?php foreach ($report['top_products'] as $row): ?><li><strong><?= e($row['product_name']) ?></strong><span><?= number_format((int)$row['quantity']) ?> sold <span class="table-subtext"><?= e($money($row['item_sales'])) ?> item sales</span></span></li><?php endforeach; ?>
            </ol><?php else: ?><p class="muted-copy">No paid product sales match the filters.</p><?php endif; ?>
        </section>
        <section class="panel-section" aria-labelledby="product-sales-title"><div class="panel-header"><h2 id="product-sales-title">Sales by product</h2></div>
            <p class="muted-copy">Item sales use saved line totals before tax and include selected add-ons. Product names use the current catalog; variant labels below use the saved order details. No current menu prices are used to recalculate sales.</p>
            <?php if ($report['products']): ?><div class="table-shell"><table class="data-table"><thead><tr><th scope="col">Product</th><th scope="col">Quantity sold</th><th scope="col">Item sales before tax</th></tr></thead><tbody>
            <?php foreach ($report['products'] as $row): ?><tr><td><?= e($row['product_name']) ?></td><td><?= number_format((int)$row['quantity']) ?></td><td class="report-money"><?= e($money($row['item_sales'])) ?></td></tr><?php endforeach; ?>
            </tbody></table></div><?php else: ?><p class="muted-copy">No product sales match the filters.</p><?php endif; ?>
        </section>
        <section class="panel-section" aria-labelledby="variant-sales-title"><div class="panel-header"><h2 id="variant-sales-title">Sales by variant / size</h2></div>
            <?php if ($report['variants']): ?><div class="table-shell"><table class="data-table"><thead><tr><th scope="col">Product</th><th scope="col">Size / flavor at sale</th><th scope="col">Variant ID</th><th scope="col">Quantity sold</th><th scope="col">Item sales before tax</th></tr></thead><tbody>
            <?php foreach ($report['variants'] as $row): ?><tr><td><?= e($row['product_name']) ?></td><td><?= e(implode(' / ', array_filter([$row['size'], $row['flavor']], static fn($v) => $v !== '')) ?: 'Standard') ?></td><td>#<?= (int)$row['variant_id'] ?></td><td><?= number_format((int)$row['quantity']) ?></td><td class="report-money"><?= e($money($row['item_sales'])) ?></td></tr><?php endforeach; ?>
            </tbody></table></div><?php else: ?><p class="muted-copy">No variant sales match the filters.</p><?php endif; ?>
        </section>
        <?php endif; ?>
    </div>
<?php require APP_ROOT . '/app/Views/components/app_shell_end.php'; ?>
</body>
</html>
