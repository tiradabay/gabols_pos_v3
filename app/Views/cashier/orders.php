<?php
$cashAvailable = CashCheckoutAccess::enabled();
$gcashAvailable = false;
if (CashCheckoutAccess::gcashEnabled()) { try { GCashPaymentService::ready(); $gcashAvailable = true; } catch (Throwable $e) {} }
$isCancelledList = $orderPage['filters']['list'] === 'cancelled';
$isHistoryList = $orderPage['filters']['list'] === 'history';
$showCreator = $isAdminOrders || $isCancelledList;
$canBulkDelete = $isAdminOrders && $isCancelledList;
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
    <link rel="stylesheet" href="<?= app_url('assets/css/pending-order-modal.css?v=' . filemtime(APP_ROOT . '/public/assets/css/pending-order-modal.css')) ?>">
</head>
<body class="dashboard-body cashier-body orders-management-page<?= ($_SESSION['user_role'] ?? '') === 'admin' ? ' admin-body' : '' ?>">
    <?php require APP_ROOT . '/app/Views/components/app_shell_start.php'; ?>
        <header class="topbar orders-page-header">
            <div><h1>Pending Orders</h1><p class="orders-page-subtext">Review and manage unpaid orders.</p></div>
            <div class="topbar-actions">
                <a class="small-button cashier-action-primary" href="<?= app_url(CashCheckoutAccess::route('pos')) ?>">New sale</a>
            </div>
        </header>

        <div class="app-page-content cashier-page">
            <?php require APP_ROOT . '/app/Views/components/flash.php'; ?>

            <section class="panel-section orders-list-panel" aria-label="Order list">
                <?php
                $orderListPath = CashCheckoutAccess::route('orders');
                $listUrl = static fn(array $changes): string => app_url($orderListPath . '?' . http_build_query(array_replace($orderPage['filters'], $changes)));
                ?>
                <nav class="form-actions orders-tabs" aria-label="Order lists">
                    <a class="small-button" href="<?= e($listUrl(['list'=>'pending','page'=>1])) ?>" <?= $orderPage['filters']['list'] === 'pending' ? 'aria-current="page"' : '' ?>>Pending Orders</a>
                    <a class="small-button" href="<?= e($listUrl(['list'=>'history','history_view'=>'active','page'=>1])) ?>" <?= $isHistoryList ? 'aria-current="page"' : '' ?>>Your Order History</a>
                    <a class="small-button" href="<?= e($listUrl(['list'=>'cancelled','page'=>1])) ?>" <?= $isCancelledList ? 'aria-current="page"' : '' ?>>Cancelled Orders</a>
                </nav>
                <?php if ($isHistoryList): ?>
                <h2 class="orders-history-title">Your Order History</h2>
                <nav class="orders-history-tabs" aria-label="Paid order history">
                    <?php foreach (['active'=>'Active', 'archived'=>'Archived'] as $historyView => $historyLabel): ?>
                    <a class="small-button" href="<?= e($listUrl(['history_view'=>$historyView,'page'=>1])) ?>" <?= $orderPage['filters']['history_view'] === $historyView ? 'aria-current="page"' : '' ?>><?= e($historyLabel) ?></a>
                    <?php endforeach; ?>
                </nav>
                <?php endif; ?>
                <form method="get" action="<?= e(app_url($orderListPath)) ?>" class="orders-filter-toolbar" role="search" aria-label="Search orders">
                    <input type="hidden" name="list" value="<?= e($orderPage['filters']['list']) ?>">
                    <input type="hidden" name="history_view" value="<?= e($orderPage['filters']['history_view']) ?>">
                    <label class="orders-search-field"><span class="orders-control-label">Search order reference or created date/time</span><input type="search" name="q" maxlength="100" value="<?= e($orderPage['filters']['q']) ?>" placeholder="Search reference or created date/time" aria-controls="orders-search-results"></label>
                    <label><span class="orders-control-label">Orders per page</span><select name="page_size"><?php foreach ([25,50] as $size): ?><option value="<?= $size ?>" <?= $orderPage['page_size'] === $size ? 'selected' : '' ?>><?= $size ?> per page</option><?php endforeach; ?></select></label>
                    <button class="small-button cashier-action-primary" type="submit">Search</button>
                </form>
                <p class="orders-results muted-copy" data-orders-search-status role="status" hidden></p>
                <div id="orders-search-results" data-orders-results data-page="<?= (int)$orderPage['page'] ?>" data-list="<?= e($orderPage['filters']['list']) ?>" data-history-view="<?= e($orderPage['filters']['history_view']) ?>" data-page-size="<?= (int)$orderPage['page_size'] ?>" data-query="<?= e($orderPage['filters']['q']) ?>" aria-busy="false">
                <p class="orders-results muted-copy" data-order-results role="status"><?= (int)$orderPage['total'] ?> matching <?= (int)$orderPage['total'] === 1 ? 'order' : 'orders' ?></p>
                <?php if (isset($orderListError)): ?><p class="muted-copy" role="alert"><?= e($orderListError) ?></p><?php endif; ?>
                <?php if ($orders): ?>
                    <?php if ($canBulkDelete): ?>
                    <div class="orders-bulk-actions" data-orders-bulk-actions>
                        <label><input type="checkbox" data-select-visible> Select all visible</label>
                        <span class="muted-copy" data-bulk-selection-count role="status">0 selected</span>
                        <button type="button" class="small-button danger-button" data-delete-selected disabled>Delete selected</button>
                    </div>
                    <?php endif; ?>
                    <div class="table-shell">
                        <table class="data-table cashier-orders-table">
                            <thead><tr><?php if ($canBulkDelete): ?><th class="orders-selection-column"><input type="checkbox" data-select-visible aria-label="Select all visible cancelled orders" title="Select all visible"></th><?php endif; ?><th>Order reference</th><?php if ($showCreator): ?><th>Created By</th><?php endif; ?><th>Status</th><th>Total</th><th>Created</th><th>Actions</th></tr></thead>
                            <tbody>
                            <?php foreach ($orders as $order): ?>
                                <tr>
                                    <?php if ($canBulkDelete): ?><td class="orders-selection-column" data-label="Select"><input type="checkbox" data-select-cancelled-order value="<?= (int)$order['id'] ?>" data-order-reference="<?= e($order['order_reference']) ?>" aria-label="<?= e('Select ' . $order['order_reference']) ?>"></td><?php endif; ?>
                                    <td data-label="Order"><?= e($order['order_reference']) ?></td>
                                    <?php if ($showCreator): ?>
                                        <td data-label="Created By"><?= e($order['creator_name']) ?><div class="muted-copy"><?= e(ucfirst($order['creator_role'])) ?></div></td>
                                    <?php endif; ?>
                                    <td data-label="Status"><span class="status-badge <?= $order['status'] === 'Paid' ? 'status-active' : ($order['status'] === 'Pending' ? 'status-warning' : 'status-inactive') ?>"><?= e($order['status']) ?></span></td>
                                    <td data-label="Total"><?= e(APP_CURRENCY) ?><?= e((string) $order['total']) ?></td>
                                    <td data-label="Created"><?= e((string) $order['created_at']) ?></td>
                                    <td class="cashier-order-actions" data-label="Actions">
                                        <a class="small-button" href="<?= e($listUrl(['view'=>(int)$order['id']])) ?>" <?= in_array($order['status'], ['Pending', 'Cancelled', 'Paid'], true) ? 'data-pending-order-view' : '' ?>>View</a>
                                        <?php if ($order['status'] === 'Cancelled' && $isAdminOrders): ?>
                                            <button class="small-button danger-button" type="button" data-delete-cancelled-order="<?= (int)$order['id'] ?>" data-order-reference="<?= e($order['order_reference']) ?>">Delete</button>
                                        <?php endif; ?>
                                        <?php if ($isHistoryList && $order['status'] === 'Paid' && $isAdminOrders): ?>
                                            <form method="post" action="<?= app_url('/admin/orders/' . ((int)$order['is_archived'] === 1 ? 'restore' : 'archive')) ?>" data-paid-archive-form>
                                                <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                                                <input type="hidden" name="order_id" value="<?= (int)$order['id'] ?>">
                                                <input type="hidden" name="order_reference" value="<?= e($order['order_reference']) ?>">
                                                <?php foreach (['q','history_view','page','page_size'] as $filterKey): ?><input type="hidden" name="<?= $filterKey ?>" value="<?= e((string)$orderPage['filters'][$filterKey]) ?>"><?php endforeach; ?>
                                                <button class="small-button" type="submit"><?= (int)$order['is_archived'] === 1 ? 'Restore' : 'Archive' ?></button>
                                            </form>
                                        <?php endif; ?>
                                        <?php if ($order['status'] === 'Pending'): ?>
                                            <a class="small-button" href="<?= app_url(CashCheckoutAccess::route('pos?edit=' . (int) $order['id'])) ?>">Edit</a>
                                            <form method="post" action="<?= app_url(CashCheckoutAccess::route('orders/cancel')) ?>" data-confirm-cancel="Cancel this pending order?">
                                                <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                                                <input type="hidden" name="order_id" value="<?= e((string) $order['id']) ?>">
                                                <button class="small-button danger-button" type="submit">Cancel</button>
                                            </form>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php else: ?>
                    <div class="empty-panel"><p><?= $orderPage['filters']['q'] !== '' ? 'No orders match this search.' : ($isCancelledList ? 'No cancelled orders.' : ($orderPage['filters']['list'] === 'pending' ? 'No pending orders.' : 'No paid orders yet.')) ?></p></div>
                <?php endif; ?>
                <nav class="form-actions" aria-label="Order list pages">
                    <?php if ($orderPage['page'] > 1): ?><a class="small-button" rel="prev" href="<?= e($listUrl(['page'=>$orderPage['page']-1])) ?>">Previous</a><?php endif; ?>
                    <span class="muted-copy">Page <?= (int)$orderPage['page'] ?> of <?= (int)$orderPage['pages'] ?></span>
                    <?php if ($orderPage['page'] < $orderPage['pages']): ?><a class="small-button" rel="next" href="<?= e($listUrl(['page'=>$orderPage['page']+1])) ?>">Next</a><?php endif; ?>
                </nav>
                <p class="muted-copy">Orders remain Pending until a payment succeeds. Saving or cancelling a Pending order does not deduct stock.</p>
                </div>
            </section>
        </div>
    <?php require APP_ROOT . '/app/Views/components/app_shell_end.php'; ?>
    <!-- UI context for the shared dialogs only. This form is never submitted. -->
    <form method="post" action="<?= app_url(CashCheckoutAccess::route('orders/save')) ?>" data-pending-payment-context
          data-cash-checkout="<?= $cashAvailable ? 'true' : 'false' ?>"
          data-gcash-checkout="<?= $gcashAvailable ? 'true' : 'false' ?>"
          data-receipt-return-url="<?= e(app_url(CashCheckoutAccess::route('orders'))) ?>"
          data-initial-review="<?= $viewOrder && in_array($viewOrder['status'], ['Pending', 'Cancelled', 'Paid'], true) ? (int)$viewOrder['id'] : '' ?>" hidden>
        <input type="hidden" name="order_id" value="">
    </form>
    <dialog class="pos-gcash-dialog pending-review-dialog" data-pending-review-dialog aria-labelledby="pending-review-title">
        <header class="pos-gcash-dialog-header">
            <div><p class="payment-eyebrow" data-order-review-status>Order · Pending</p><h2 id="pending-review-title">Review your order</h2><p class="payment-reference" data-pending-review-reference></p></div>
            <button type="button" class="pos-button pos-button--secondary" data-close-pending-review aria-label="Close order review">×</button>
        </header>
        <div class="pending-review-body">
            <p data-pending-review-loading role="status">Loading your saved order…</p>
            <div data-pending-review-content></div>
        </div>
        <footer class="pending-review-footer" data-pending-review-footer hidden>
            <span class="status-badge status-warning">Pending</span>
            <div class="pos-payment-options" aria-label="Payment method">
                <button type="button" class="pos-button pos-button--secondary pos-payment-button" data-pending-method="Cash" aria-pressed="false" <?= CashCheckoutAccess::enabled() ? '' : 'disabled' ?>>Cash</button>
                <button type="button" class="pos-button pos-button--secondary pos-payment-button" data-pending-method="GCash" aria-pressed="false" <?= $gcashAvailable ? '' : 'disabled' ?>>GCash</button>
            </div>
            <p data-pending-method-message role="status" aria-live="polite">Select Cash or GCash, then Checkout.</p>
            <button type="button" class="pos-button pos-button--primary" data-pending-checkout>Checkout</button>
        </footer>
    </dialog>
    <?php if ($isAdminOrders): ?>
    <dialog class="cancelled-delete-dialog" data-cancelled-delete-dialog aria-labelledby="cancelled-delete-title" aria-describedby="cancelled-delete-warning">
        <form method="post" action="<?= app_url('/admin/orders/delete') ?>" data-cancelled-delete-form>
            <header><h2 id="cancelled-delete-title">Delete cancelled order permanently?</h2><button class="small-button" type="button" data-close-cancelled-delete aria-label="Close deletion confirmation">×</button></header>
            <p class="cancelled-delete-reference" data-delete-order-reference></p>
            <p id="cancelled-delete-warning">This action cannot be undone.</p>
            <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
            <input type="hidden" name="order_id" value="">
            <input type="hidden" name="order_reference" value="">
            <footer><button class="small-button" type="button" data-close-cancelled-delete>Cancel</button><button class="small-button danger-button" type="submit">Delete permanently</button></footer>
        </form>
    </dialog>
    <?php endif; ?>
    <?php if ($canBulkDelete): ?>
    <dialog class="cancelled-delete-dialog" data-bulk-delete-dialog aria-labelledby="bulk-delete-title" aria-describedby="bulk-delete-warning">
        <form method="post" action="<?= app_url('/admin/orders/delete-selected') ?>" data-bulk-delete-form>
            <header><h2 id="bulk-delete-title">Delete selected cancelled orders permanently?</h2><button class="small-button" type="button" data-close-bulk-delete aria-label="Close bulk deletion confirmation">×</button></header>
            <p data-bulk-review-count></p>
            <ul class="orders-bulk-references" data-bulk-review-references></ul>
            <p id="bulk-delete-warning">This action cannot be undone.</p>
            <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
            <input type="hidden" name="orders_json" value="">
            <footer><button class="small-button" type="button" data-close-bulk-delete>Cancel</button><button class="small-button danger-button" type="submit">Delete permanently</button></footer>
        </form>
    </dialog>
    <script src="<?= app_url('assets/js/cancelled-orders-bulk.js?v=' . filemtime(APP_ROOT . '/public/assets/js/cancelled-orders-bulk.js')) ?>" defer></script>
    <?php endif; ?>
    <?php require APP_ROOT . '/app/Views/cashier/payment_modals.php'; ?>
    <script src="<?= app_url('assets/js/pending-order-modal.js?v=' . filemtime(APP_ROOT . '/public/assets/js/pending-order-modal.js')) ?>" defer></script>
    <script src="<?= app_url('assets/js/orders-live-search.js?v=' . filemtime(APP_ROOT . '/public/assets/js/orders-live-search.js')) ?>" defer></script>
    <script src="<?= app_url('assets/js/cashier.js?v=' . filemtime(APP_ROOT . '/public/assets/js/cashier.js')) ?>" defer></script>
</body>
</html>
