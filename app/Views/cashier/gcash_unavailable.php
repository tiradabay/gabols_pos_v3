<!doctype html>
<html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>GCash Payment | <?= e(APP_NAME) ?></title>
<link rel="stylesheet" href="<?= app_url('assets/css/checkout.css?v=' . filemtime(APP_ROOT.'/public/assets/css/checkout.css')) ?>">
<link rel="stylesheet" href="<?= app_url('assets/css/gcash-checkout.css?v=' . filemtime(APP_ROOT.'/public/assets/css/gcash-checkout.css')) ?>"></head>
<body class="payment-body gcash-payment-body"><main class="gcash-state-layout"><section class="payment-card gcash-state-card" aria-labelledby="gcash-state-title">
<p class="payment-eyebrow">GCash Payment</p><h1 id="gcash-state-title">Confirmation unavailable</h1><p class="payment-error" role="alert"><?= e($failureMessage) ?></p>
<?php if ($reconcile): require __DIR__ . '/gcash_reconciliation.php'; endif; ?>
<p class="payment-muted">Already paid? Open Payment History to view or reprint the saved receipt. Viewing a receipt does not enable GCash.</p>
<div class="gcash-state-actions"><a class="payment-button gcash-button-secondary" href="<?= app_url(CashCheckoutAccess::route('payments')) ?>">Payment History / Receipts</a><a class="payment-button" href="<?= app_url(CashCheckoutAccess::route('orders')) ?>">Back to orders</a><a class="payment-link" href="<?= app_url(CashCheckoutAccess::route('pos')) ?>">Return to POS</a></div>
</section></main></body></html>
