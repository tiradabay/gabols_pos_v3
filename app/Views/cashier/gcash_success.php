<!doctype html>
<html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>GCash Payment Successful | <?= e(APP_NAME) ?></title>
<link rel="stylesheet" href="<?= app_url('assets/css/checkout.css?v=' . filemtime(APP_ROOT.'/public/assets/css/checkout.css')) ?>">
<link rel="stylesheet" href="<?= app_url('assets/css/gcash-checkout.css?v=' . filemtime(APP_ROOT.'/public/assets/css/gcash-checkout.css')) ?>">
<script src="<?= app_url('assets/js/gcash-checkout.js?v=' . filemtime(APP_ROOT.'/public/assets/js/gcash-checkout.js')) ?>" defer></script></head>
<body class="payment-body gcash-payment-body"><main class="gcash-state-layout"><section class="payment-card gcash-state-card" aria-labelledby="gcash-success-title" data-gcash-success data-payment-id="<?= (int)$payment['payment_id'] ?>">
<p class="payment-eyebrow">Payment completed</p><h1 id="gcash-success-title">GCash Payment Successful</h1><p class="payment-muted">Your confirmed payment is saved. Use the existing receipt to view or print this transaction.</p>
<dl class="gcash-payment-facts"><div><dt>Order</dt><dd><?= e($payment['order_reference']) ?></dd></div><div class="gcash-amount"><dt>Amount</dt><dd><?= e(APP_CURRENCY . $payment['amount']) ?></dd></div><div><dt>Reference</dt><dd><?= e($payment['gcash_reference']) ?></dd></div><div><dt>Payment Method</dt><dd>GCash</dd></div></dl>
<div class="gcash-state-actions"><a class="payment-button" href="<?= e($receiptUrl) ?>" data-gcash-receipt>View Receipt</a><a class="payment-button gcash-button-secondary" href="<?= e($receiptUrl) ?>" data-gcash-reprint>Reprint Receipt</a><a class="payment-link" href="<?= app_url(CashCheckoutAccess::route('pos')) ?>">New Sale / Return to POS</a></div>
</section></main></body></html>
