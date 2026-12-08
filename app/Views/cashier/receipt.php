<?php
require_once APP_ROOT . '/app/Services/StoreInformationService.php';
$receiptSettings = StoreInformationService::receiptInformation();
$receiptRole = $receiptRole ?? ($_SESSION['user_role'] ?? 'cashier');
$posReceiptStyle = $receiptRole === 'cashier' || ($isPosReceipt ?? false);
?>
<!doctype html>
<html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Receipt <?= e($payment['order_reference']) ?> | <?= e(APP_NAME) ?></title>
<link rel="stylesheet" href="<?= app_url('assets/css/checkout.css?v=' . filemtime(APP_ROOT . '/public/assets/css/checkout.css')) ?>">
<?php if ($posReceiptStyle): ?><link rel="stylesheet" href="<?= app_url('assets/css/cashier.css?v=' . filemtime(APP_ROOT . '/public/assets/css/cashier.css')) ?>"><?php endif; ?>
<script src="<?= app_url('assets/js/cash-checkout.js?v=' . filemtime(APP_ROOT . '/public/assets/js/cash-checkout.js')) ?>" defer></script></head>
<body class="payment-body receipt-body<?= $posReceiptStyle ? ' cashier-body' : '' ?>">
<main class="receipt-sheet" data-receipt-payment-id="<?= (int)$payment['payment_id'] ?>" data-receipt-order-id="<?= (int)$payment['order_id'] ?>" aria-label="Paid <?= e($payment['method']) ?> receipt">
    <header class="receipt-brand">
        <img class="receipt-logo" src="<?= app_url('assets/images/gabols-sidebar-logo.png') ?>" alt="<?= e($receiptSettings['store_name']) ?>" width="866" height="288">
        <p class="receipt-store-name" data-receipt-setting="store_name"><?= e($receiptSettings['store_name']) ?></p>
        <?php foreach (['address', 'contact_number', 'receipt_header'] as $receiptField): ?>
            <?php if ($receiptSettings[$receiptField] !== ''): ?><p class="receipt-merchant-text" data-receipt-setting="<?= e($receiptField) ?>"><?= e($receiptSettings[$receiptField]) ?></p><?php endif; ?>
        <?php endforeach; ?>
        <p class="receipt-paid">PAID · <?= e(strtoupper($payment['method'])) ?></p>
    </header>
    <dl class="receipt-meta"><div><dt>Order</dt><dd><?= e($payment['order_reference']) ?></dd></div><div><dt>Payment</dt><dd>#<?= (int)$payment['payment_id'] ?></dd></div><div><dt>Paid at</dt><dd><?= e($payment['paid_at']) ?> (PHT)</dd></div><?php if ($payment['payment_created_at'] !== $payment['paid_at']): ?><div><dt>Payment initiated</dt><dd><?= e($payment['payment_created_at']) ?> (PHT)</dd></div><?php endif; ?><div><dt>Cashier</dt><dd><?= e($payment['cashier_name']) ?></dd></div><div><dt>Payment Method</dt><dd><?= e($payment['method']) ?></dd></div><?php if ($payment['gcash_reference'] !== null): ?><div><dt>GCash Reference</dt><dd><?= e($payment['gcash_reference']) ?></dd></div><?php endif; ?></dl>
    <?php $lines = $payment['items']; require APP_ROOT . '/app/Views/cashier/payment_lines.php'; ?>
    <div class="receipt-amounts"><div><span>Subtotal</span><strong><?= e(APP_CURRENCY . $payment['subtotal']) ?></strong></div><div class="receipt-tax"><span>Tax (<?= e(TaxService::label(TaxService::savedRate($payment))) ?>%)</span><strong><?= e(APP_CURRENCY . $payment['tax_amount']) ?></strong></div><div class="payment-total"><span>Total</span><strong><?= e(APP_CURRENCY . $payment['amount']) ?></strong></div><?php if ($payment['method'] === 'Cash'): ?><div><span>Cash received</span><strong><?= e(APP_CURRENCY . $payment['cash_received']) ?></strong></div><div><span>Change</span><strong><?= e(APP_CURRENCY . $payment['change_due']) ?></strong></div><?php endif; ?></div>
    <?php if ($receiptSettings['receipt_footer'] !== ''): ?><footer class="receipt-footer"><p class="receipt-merchant-text" data-receipt-setting="receipt_footer"><?= e($receiptSettings['receipt_footer']) ?></p><small>Payment receipt · Keep for your records</small></footer><?php endif; ?>
</main>
<nav class="receipt-actions" aria-label="Receipt actions">
    <a class="payment-link" href="<?= app_url(CashCheckoutAccess::route('pos')) ?>">New Order</a>
    <button class="payment-button" type="button" data-print-receipt>Print Receipt</button>
</nav>
</body></html>
