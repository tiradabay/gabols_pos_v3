<?php require_once APP_ROOT . '/app/Helpers/CashCheckoutAccess.php'; ?>
<?php
$filters = $history['filters'];
$hasHistoryFilters = (bool)array_filter(array_intersect_key($filters, array_flip(['q', 'date_from', 'date_to', 'method', 'cashier_id'])), static fn($value): bool => $value !== '' && $value !== null);
$hasHistoryFilters = $hasHistoryFilters || ($filters['view'] ?? 'active') !== 'active';
$money = static fn ($value): string => $value === null ? '—' : '₱' . number_format((float)$value, 2, '.', ',');
$pageUrl = static function (int $page) use ($filters, $historyPath): string {
    return app_url($historyPath) . '?' . http_build_query(array_merge($filters, ['page' => $page]));
};
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e($title) ?> | <?= e(APP_NAME) ?></title>
    <link rel="stylesheet" href="<?= app_url('assets/css/global.css') ?>">
    <?php if ($role === 'admin'): ?><link rel="stylesheet" href="<?= app_url('assets/css/admin.css') ?>"><?php endif; ?>
    <link rel="stylesheet" href="<?= app_url('assets/css/phase2.css') ?>">
    <link rel="stylesheet" href="<?= app_url('assets/css/payment-history.css' . ($role === 'admin' ? '?v=' . filemtime(APP_ROOT . '/public/assets/css/payment-history.css') : '')) ?>">
    <?php if ($role === 'cashier'): ?><link rel="stylesheet" href="<?= app_url('assets/css/cashier.css?v=' . filemtime(APP_ROOT . '/public/assets/css/cashier.css')) ?>"><?php endif; ?>
</head>
<body class="dashboard-body <?= e($role) ?>-body">
<?php require APP_ROOT . '/app/Views/components/app_shell_start.php'; ?>
    <header class="topbar<?= $role === 'admin' ? ' history-topbar' : '' ?>">
        <div><p class="eyebrow">Payments</p><h1>Payment History</h1><?php if ($role === 'admin'): ?><p class="history-subtitle">View completed payment transactions and receipts.</p><?php endif; ?></div>
        <div class="topbar-actions"><span class="tag"><?= number_format($history['total']) ?> completed</span></div>
    </header>
    <div class="app-page-content payment-history-page">
        <section class="panel-section history-filters" aria-labelledby="history-filter-title">
            <div class="panel-header"><h2 id="history-filter-title">Find a payment</h2></div>
            <p class="muted-copy"><?= $role === 'admin' ? 'Completed payments from all cashiers.' : 'Your completed payments.' ?> Pending and Cancelled orders are excluded. Dates and times are in Philippine Time (PHT). Paid orders older than 30 days are archived; use Archived or All to find them.</p>
            <?php if ($error !== ''): ?><p class="flash-message error" role="alert"><?= e($error) ?></p><?php endif; ?>
            <form method="get" action="<?= app_url($historyPath) ?>" class="history-filter-form">
                <label class="history-search">Order / payment search
                    <input type="search" name="q" value="<?= e($filters['q']) ?>" maxlength="100" placeholder="Order number, order ID or payment ID">
                </label>
                <label>From date<input type="date" name="date_from" value="<?= e($filters['date_from']) ?>"></label>
                <label>To date<input type="date" name="date_to" value="<?= e($filters['date_to']) ?>"></label>
                <?php if ($role === 'admin'): ?>
                <label>Cashier
                    <select name="cashier_id">
                        <option value="">All cashiers</option>
                        <?php foreach ($history['cashiers'] as $cashier): ?>
                            <option value="<?= (int)$cashier['id'] ?>" <?= $filters['cashier_id'] === (string)$cashier['id'] ? 'selected' : '' ?>><?= e($cashier['full_name'] . ' (' . $cashier['username'] . ')') ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <?php endif; ?>
                <label>History view
                    <select name="view" aria-label="Payment history view">
                        <?php foreach (['active' => 'Active', 'archived' => 'Archived', 'all' => 'All'] as $value => $label): ?>
                            <option value="<?= e($value) ?>" <?= ($filters['view'] ?? 'active') === $value ? 'selected' : '' ?>><?= e($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label>Payment method
                    <select name="method">
                        <option value="">All methods</option>
                        <option value="Cash" <?= $filters['method'] === 'Cash' ? 'selected' : '' ?>>Cash</option>
                        <option value="GCash" <?= $filters['method'] === 'GCash' ? 'selected' : '' ?>>GCash<?= CashCheckoutAccess::gcashEnabled() ? '' : ' (history only)' ?></option>
                    </select>
                </label>
                <div class="form-actions history-filter-actions">
                    <button class="primary-button" type="submit">Apply filters</button>
                    <a class="small-button" href="<?= app_url($historyPath) ?>"><?= $role === 'admin' ? 'Reset' : 'Clear' ?></a>
                </div>
            </form>
        </section>
        <section class="panel-section<?= $role === 'admin' ? ' history-results' : '' ?>" aria-labelledby="history-results-title">
            <div class="panel-header"><h2 id="history-results-title">Completed payments</h2><span class="muted-copy">Newest first</span></div>
            <?php if ($history['payments']): ?>
            <div class="table-shell history-table-shell" tabindex="0" role="region" aria-label="Completed payment records">
                <table class="data-table payment-history-table">
                    <caption class="history-sr-only">Successful payments for Paid orders. One row per payment.</caption>
                    <thead><tr><th scope="col">Order</th><th scope="col">Payment</th><th scope="col">Date / time (PHT)</th><th scope="col">Cashier</th><th scope="col">Method</th><th scope="col">Subtotal</th><th scope="col">Tax</th><th scope="col"><?= $role === 'admin' ? 'Total Paid' : 'Total amount' ?></th><th scope="col">Cash received</th><th scope="col">Change</th><th scope="col">Status</th><?php if ($role !== 'admin'): ?><th scope="col">Receipt</th><?php endif; ?></tr></thead>
                    <tbody>
                    <?php foreach ($history['payments'] as $payment): ?>
                        <?php $paidAt = new DateTimeImmutable($payment['paid_at'], new DateTimeZone('Asia/Manila')); ?>
                        <tr data-payment-id="<?= (int)$payment['payment_id'] ?>" data-order-id="<?= (int)$payment['order_id'] ?>">
                            <td data-label="Order"><div><strong class="history-reference"><?= e($payment['order_reference']) ?></strong><span class="table-subtext">Order #<?= (int)$payment['order_id'] ?></span><?php if ($role === 'admin'): ?><a class="small-button history-receipt" href="<?= app_url('admin/payments/receipt?payment_id=' . (int)$payment['payment_id']) ?>" aria-label="View or reprint receipt for payment <?= (int)$payment['payment_id'] ?>">View / reprint receipt</a><?php endif; ?></div></td>
                            <td data-label="Payment"><strong>#<?= (int)$payment['payment_id'] ?></strong></td>
                            <td data-label="Date / time"><time datetime="<?= e($paidAt->format(DateTimeInterface::ATOM)) ?>"><?= e($paidAt->format('M j, Y')) ?><span class="table-subtext"><?= e($paidAt->format('h:i:s A')) ?> PHT</span></time></td>
                            <td data-label="Cashier"><?= e($payment['cashier_name']) ?></td>
                            <td data-label="Method"><div><?php if ($role === 'admin'): ?><span class="history-method-badge<?= $payment['method'] === 'GCash' ? ' history-method-badge--gcash' : '' ?>"><?= e($payment['method']) ?></span><?php else: ?><?= e($payment['method']) ?><?php endif; ?><?php if ($payment['gcash_reference'] !== null): ?><span class="history-reference table-subtext">Ref: <?= e($payment['gcash_reference']) ?></span><?php endif; ?></div></td>
                            <td class="history-money" data-label="Subtotal"><?= e($money($payment['subtotal'])) ?></td>
                            <td class="history-money" data-label="Tax"><?= e($money($payment['tax_amount'])) ?></td>
                            <td class="history-money" data-label="<?= $role === 'admin' ? 'Total Paid' : 'Total amount' ?>"><strong><?= e($money($payment['total'])) ?></strong></td>
                            <td class="history-money" data-label="Cash received"><?= e($payment['method'] === 'Cash' ? $money($payment['cash_received']) : '—') ?></td>
                            <td class="history-money" data-label="Change"><?= e($payment['method'] === 'Cash' ? $money($payment['change_due']) : '—') ?></td>
                            <td data-label="Status"><span class="status-badge status-active"><?= e($payment['payment_status']) ?></span><?php if (!empty($payment['is_archived'])): ?><span class="table-subtext">Archived</span><?php endif; ?></td>
                            <?php if ($role !== 'admin'): ?><td data-label="Receipt"><a class="small-button history-receipt" href="<?= app_url(($role === 'admin' ? 'admin/payments/receipt' : 'cashier/receipt') . '?payment_id=' . (int)$payment['payment_id']) ?>" aria-label="View or reprint receipt for payment <?= (int)$payment['payment_id'] ?>">View / reprint</a></td><?php endif; ?>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <nav class="history-pagination" aria-label="Payment history pages">
                <span class="muted-copy">Showing <?= number_format(($history['page'] - 1) * $history['page_size'] + 1) ?>–<?= number_format(min($history['total'], $history['page'] * $history['page_size'])) ?> of <?= number_format($history['total']) ?> payments</span>
                <div class="form-actions">
                    <?php if ($history['page'] > 1): ?><a class="small-button" href="<?= e($pageUrl($history['page'] - 1)) ?>" rel="prev">Previous</a><?php endif; ?>
                    <span class="muted-copy">Page <?= $history['page'] ?> of <?= $history['pages'] ?></span>
                    <?php if ($history['page'] < $history['pages']): ?><a class="small-button" href="<?= e($pageUrl($history['page'] + 1)) ?>" rel="next">Next</a><?php endif; ?>
                </div>
            </nav>
            <?php else: ?>
                <div class="empty-panel"><p><?= $error !== '' ? 'Correct the filters above to view payment history.' : ($role === 'admin' ? ($hasHistoryFilters ? 'No payments match the selected filters.' : 'No payment history found.') : 'No completed payments match your filters.') ?></p><a class="small-button" href="<?= app_url($historyPath) ?>">Clear filters</a></div>
            <?php endif; ?>
        </section>
    </div>
<?php require APP_ROOT . '/app/Views/components/app_shell_end.php'; ?>
</body>
</html>
