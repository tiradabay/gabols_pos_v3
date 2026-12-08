<?php $isCompleted = ($completedPayment ?? null) !== null; $totalChanged = $totalChanged ?? false; $reviewConflict = $reviewConflict ?? ''; ?>
<!doctype html>
<html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Cash checkout | <?= e(APP_NAME) ?></title>
<link rel="stylesheet" href="<?= app_url('assets/css/checkout.css?v=' . filemtime(APP_ROOT . '/public/assets/css/checkout.css')) ?>">
<link rel="stylesheet" href="<?= app_url('assets/css/cashier.css?v=' . filemtime(APP_ROOT . '/public/assets/css/cashier.css')) ?>">
<link rel="stylesheet" href="<?= app_url('assets/css/gcash-pos-modal.css?v=' . filemtime(APP_ROOT . '/public/assets/css/gcash-pos-modal.css')) ?>">
<link rel="stylesheet" href="<?= app_url('assets/css/cash-modal.css?v=' . filemtime(APP_ROOT . '/public/assets/css/cash-modal.css')) ?>">
<script src="<?= app_url('assets/js/tax-preview.js?v=' . filemtime(APP_ROOT . '/public/assets/js/tax-preview.js')) ?>" defer></script>
<script src="<?= app_url('assets/js/cash-checkout.js?v=' . filemtime(APP_ROOT . '/public/assets/js/cash-checkout.js')) ?>" defer></script></head>
<body class="payment-body cashier-body cashier-checkout">
<header class="payment-topbar"><a href="<?= app_url(CashCheckoutAccess::route('pos')) ?>" class="payment-brand"><img class="checkout-brand-logo" src="<?= app_url('assets/images/gabols-sidebar-logo.png') ?>" alt="Gabol’s Coffee &amp; More" width="866" height="288"></a><span><?= e($_SESSION['user_role_name'] ?? 'Unassigned') ?> checkout</span></header>
<main class="checkout-layout">
    <section class="payment-card checkout-summary" aria-labelledby="review-title">
        <p class="payment-eyebrow">Order · <?= $isCompleted ? 'Paid' : 'Pending' ?></p>
        <header class="checkout-review-header">
            <h1 id="review-title">Review your order</h1>
            <p class="payment-reference"><?= e($order['order_reference']) ?></p>
        </header>
        <h2 class="cash-modal-summary-title">Order Summary</h2>
        <?php if (!$isCompleted): $orderForReview = $order; $showPendingFacts = false; require APP_ROOT . '/app/Views/cashier/pending_integrity_review.php'; endif; ?>
        <?php require APP_ROOT . '/app/Views/cashier/order_summary.php'; ?>
        <?php if ($totalChanged): ?>
        <section class="checkout-total-change" role="alert" data-total-change tabindex="-1">
            <h3>Order total changed</h3>
            <dl><div><dt>Previously reviewed</dt><dd><?= e(APP_CURRENCY . $previousTotal) ?></dd></div><div><dt>Updated amount</dt><dd><?= e(APP_CURRENCY . $order['total']) ?></dd></div></dl>
            <p>The order was updated using the latest server-authoritative price/tax information. Review the new amount before continuing.</p>
        </section>
        <?php endif; ?>
        <p class="payment-muted">Prices include selected add-ons. Ingredient stock is checked again when payment is confirmed.</p>
        <?php if (!$isCompleted): ?><a class="payment-link" href="<?= app_url(CashCheckoutAccess::route('pos?edit=' . (int)$order['id'])) ?>">Edit order</a><?php endif; ?>
    </section>
    <section class="payment-card cash-payment" aria-labelledby="cash-title">
        <p class="payment-eyebrow">Payment method · Cash</p><h2 id="cash-title">Complete payment</h2>
        <?php if ($error !== ''): ?><p class="payment-error" role="alert"><?= e($error) ?></p><?php endif; ?>
        <?php if ($reviewConflict !== ''): ?><p class="payment-error" role="alert"><?= e($reviewConflict) ?> Correct the order or refresh this review before payment.</p><?php endif; ?>
        <form method="post" action="<?= app_url(CashCheckoutAccess::route('checkout/cash')) ?>" data-cash-payment-form data-tax-url="<?= e(app_url(CashCheckoutAccess::route('pos/tax?order_id=' . (int)$order['id']))) ?>" data-tax-source="saved" data-tax-rate="<?= e(TaxService::savedRate($order)) ?>" data-unresolved="<?= (($pendingReview['has_unavailable'] ?? false) || $reviewConflict !== '') ? 'true' : 'false' ?>" data-completed="<?= $isCompleted ? 'true' : 'false' ?>" data-total="<?= e($order['total']) ?>" data-pricing-fingerprint="<?= $isCompleted ? '' : e(CashierOrderService::paymentFingerprint($order)) ?>">
            <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
            <input type="hidden" name="request_token" value="<?= e($requestToken) ?>">
            <input type="hidden" name="order_id" value="<?= (int)$order['id'] ?>">
            <input type="hidden" name="order_fingerprint" value="<?= e($fingerprint) ?>">
            <p class="payment-muted" data-tax-notice role="status" aria-live="polite" hidden></p>
            <label for="checkout-cash">Cash received</label>
            <div class="checkout-cash-field">
                <span aria-hidden="true"><?= e(APP_CURRENCY) ?></span>
            <input id="checkout-cash" name="cash_received" value="<?= e($cashReceived) ?>" inputmode="decimal" autocomplete="off" maxlength="32" required aria-describedby="checkout-status" data-checkout-cash <?= $isCompleted ? 'readonly disabled' : '' ?>>
            </div>
            <div class="cash-modal-quick" aria-label="Quick cash amounts">
                <?php foreach (['exact' => 'Exact amount', '100.00' => '₱100', '200.00' => '₱200', '500.00' => '₱500', '1000.00' => '₱1,000'] as $quickAmount => $quickLabel): ?><button type="button" data-cash-quick="<?= e($quickAmount) ?>" <?= $isCompleted ? 'disabled' : '' ?>><?= e($quickLabel) ?></button><?php endforeach; ?>
            </div>
            <div class="payment-change cash-modal-change"><span>Change Due</span><output data-checkout-change>—</output></div>
            <p class="payment-muted" id="checkout-status" role="status" aria-live="polite" data-checkout-status>Enter the cash received. The server confirms the final amount.</p>
            <?php if ($totalChanged): ?><label class="checkout-total-ack"><input type="checkbox" name="total_change_ack" value="1" data-total-change-ack required><span>I reviewed the updated total of <?= e(APP_CURRENCY . $order['total']) ?> and the new change due.</span></label><?php endif; ?>
            <button class="payment-button" type="submit" data-confirm-cash disabled><?= $isCompleted ? 'Payment completed' : 'Confirm Cash payment' ?></button>
            <noscript><p>JavaScript is required for the checkout confirmation. Your order remains Pending.</p></noscript>
        </form>
        <p class="payment-muted">Confirm only after receiving the cash. A paid receipt is issued after the transaction succeeds.</p>
        <a class="payment-link" href="<?= app_url(CashCheckoutAccess::route('orders?view=' . (int)$order['id'])) ?>">Return to pending orders</a>
    </section>
<?php if (!$isCompleted): ?>
<script type="application/json" id="cash-pos-order-state"><?= json_encode([
    'order_id' => (int)$order['id'],
    'order_reference' => $order['order_reference'],
    'items' => $pendingReview['items'],
    'fingerprint' => PendingOrderIntegrity::selectionFingerprint($order),
    'tax_rate' => TaxService::savedRate($order),
    'tax_url' => app_url(CashCheckoutAccess::route('pos/tax?order_id='.(int)$order['id'])),
], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_THROW_ON_ERROR) ?></script>
<?php endif; ?>
</main>
<dialog class="receipt-modal" data-receipt-modal aria-label="Completed payment receipt" closedby="none"></dialog>
<?php if ($completionData !== null): ?><script type="application/json" id="checkout-completed-receipt"><?= json_encode($completionData, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) ?></script><?php endif; ?>
</body></html>
