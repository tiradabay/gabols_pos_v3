<!doctype html>
<html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>GCash Payment | <?= e(APP_NAME) ?></title>
<link rel="stylesheet" href="<?= app_url('assets/css/checkout.css?v=' . filemtime(APP_ROOT.'/public/assets/css/checkout.css')) ?>">
<link rel="stylesheet" href="<?= app_url('assets/css/cashier.css?v=' . filemtime(APP_ROOT.'/public/assets/css/cashier.css')) ?>">
<link rel="stylesheet" href="<?= app_url('assets/css/gcash-checkout.css?v=' . filemtime(APP_ROOT.'/public/assets/css/gcash-checkout.css')) ?>">
<script src="<?= app_url('assets/js/gcash-checkout.js?v=' . filemtime(APP_ROOT.'/public/assets/js/gcash-checkout.js')) ?>" defer></script></head>
<body class="payment-body cashier-body cashier-checkout gcash-payment-body">
<header class="payment-topbar"><a class="payment-brand" href="<?= app_url(CashCheckoutAccess::route('pos')) ?>"><img class="checkout-brand-logo" src="<?= app_url('assets/images/gabols-sidebar-logo.png') ?>" alt="Gabol’s Coffee &amp; More" width="866" height="288"></a><span>GCash Payment</span></header>
<main class="checkout-layout gcash-checkout-layout">
<section class="payment-card gcash-payment" aria-labelledby="gcash-title"><p class="payment-eyebrow">Physical QR · Manual verification</p><h1 id="gcash-title">GCash Payment</h1>
<?php if ($error !== '' || $totalChanged): ?>
    <?php if ($totalChanged): ?><section class="gcash-price-change" role="alert" data-gcash-price-change><h3>Order total changed.</h3><dl><div><dt>Previous reviewed total</dt><dd><?= e(APP_CURRENCY . $previousTotal) ?></dd></div><div><dt>Current total</dt><dd><?= e(APP_CURRENCY . $order['total']) ?></dd></div></dl><p>Review the current order again. If the customer transferred the previous amount, reconcile it before continuing.</p></section><?php endif; ?>
    <?php if ($error !== ''): ?><p class="payment-error" role="alert"><?= e($error) ?></p><?php require __DIR__ . '/gcash_reconciliation.php'; ?><?php endif; ?>
    <?php if ($error === '' && $totalChanged): ?><a class="payment-link" href="<?= e(app_url(CashCheckoutAccess::route('checkout/gcash?order_id='.(int)$order['id']))) ?>">Review updated total</a><?php endif; ?>
<?php endif; ?>
<dl class="gcash-payment-facts gcash-order-reference"><div><dt>Order</dt><dd><?= e($order['order_reference']) ?></dd></div></dl>
<div class="gcash-modal-columns">
<section class="gcash-modal-summary" aria-label="Order Summary">
<section class="gcash-order-summary" aria-labelledby="gcash-items-title" data-gcash-order-summary>
<h2 id="gcash-items-title">Purchased items</h2>
<?php $lines=$order['items'];require APP_ROOT.'/app/Views/cashier/payment_lines.php'; ?>
</section>
<dl class="gcash-breakdown"><div><dt>Subtotal</dt><dd><?= e(APP_CURRENCY . $order['subtotal']) ?></dd></div><div><dt>Tax (<?= e(TaxService::label(TaxService::savedRate($order))) ?>%)</dt><dd><?= e(APP_CURRENCY . $order['tax_amount']) ?></dd></div></dl>
<dl class="gcash-payment-facts"><div class="gcash-amount"><dt>Total Due</dt><dd data-gcash-total><?= e(APP_CURRENCY . $order['total']) ?></dd></div></dl>
</section>
<section class="gcash-modal-verification" aria-label="GCash Payment">
<p class="gcash-method-label"><span>Payment method</span><strong>GCash</strong></p>
<?php if ($error === '' && !$totalChanged): ?>
<section class="gcash-review-warning" data-gcash-review-warning role="alert" tabindex="-1" hidden>
<h3>Review GCash payment details</h3><p data-gcash-review-message></p>
<p>If funds were already transferred, do not ask the customer to pay again. Check recipient transaction history and reconcile the order.</p>
<a class="payment-link" href="<?= e(app_url(CashCheckoutAccess::route('checkout/gcash?order_id='.(int)$order['id']))) ?>">Review updated payment details</a>
</section>
<section class="gcash-counter-instruction" aria-label="GCash recipient" data-physical-qr-instruction>
<?php if ($merchant['merchant_name'] !== ''): ?><p class="gcash-recipient-label">Verify payment recipient: <strong class="gcash-merchant-name"><?= e($merchant['merchant_name']) ?></strong></p><?php endif; ?>
<?php if ($merchant['reference_label'] !== ''): ?><p class="payment-muted"><?= e($merchant['reference_label']) ?></p><?php endif; ?>
</section>
<?php endif; ?>
<section class="gcash-verification" aria-labelledby="gcash-verification-title"><h3 id="gcash-verification-title">Verify merchant receipt</h3><p>Before confirming, verify the payment in the merchant transaction history:</p>
<ul class="gcash-verification-checks"><li>Payment status is <strong>Successful</strong></li><li>Amount received matches <strong><?= e(APP_CURRENCY . $order['total']) ?></strong></li><li>Recipient is correct<?php if ($merchant['merchant_name'] !== ''): ?>: <strong><?= e($merchant['merchant_name']) ?></strong><?php endif; ?></li><li>Reference number matches the transaction</li><li>Payment belongs to Order <strong><?= e($order['order_reference']) ?></strong></li></ul>
<form method="post" action="<?= app_url(CashCheckoutAccess::route('checkout/gcash/confirm')) ?>" class="gcash-confirm-form" data-gcash-review-url="<?= e(app_url(CashCheckoutAccess::route('checkout/gcash/review-state?order_id='.(int)$order['id'].'&review_token='.rawurlencode($requestToken)))) ?>">
<input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>"><input type="hidden" name="order_id" value="<?= (int)$order['id'] ?>"><input type="hidden" name="request_token" value="<?= e($requestToken) ?>"><input type="hidden" name="order_fingerprint" value="<?= e($fingerprint) ?>">
<label for="gcash-reference">GCash Reference Number</label><input id="gcash-reference" name="gcash_reference" value="<?= e($reference) ?>" minlength="6" maxlength="100" pattern="\s*[A-Za-z0-9\-]{6,100}\s*" autocomplete="off" aria-describedby="gcash-reference-help" required>
<p id="gcash-reference-help" class="payment-muted">Enter the reference number shown in the successful merchant transaction. Use 6–100 letters, digits or hyphens.</p>
<label class="gcash-verified"><input type="checkbox" name="merchant_verified" value="1" required> <span>I verified that the GCash transaction is successful, the amount matches the POS Amount Due, the recipient is correct, and the reference number matches the transaction for this POS order.</span></label>
<p class="payment-muted" data-gcash-confirm-status role="status" aria-live="polite">Enter a valid reference and acknowledge merchant verification to continue.</p>
<button type="submit" class="payment-button" data-confirm-gcash disabled>Confirm GCash Payment</button>
<noscript><p class="payment-muted">Enable JavaScript to validate this confirmation form. Server verification is still required.</p></noscript></form></section>
<?php if ($error === ''): ?><p class="gcash-reconciliation-note">If funds were received but POS confirmation cannot complete, do not ask the customer to pay again. Check merchant transaction history and reconcile the order.</p><?php endif; ?>
</section>
</div>
<div class="gcash-order-actions" aria-label="Pending order actions">
<span class="gcash-order-status"><?= e($order['status']) ?></span>
</div>
</section></main>
<script type="application/json" id="gcash-pos-order-state"><?= json_encode([
    'order_id' => (int)$order['id'],
    'order_reference' => $order['order_reference'],
    'items' => PendingOrderIntegrity::review($order)['items'],
    'fingerprint' => PendingOrderIntegrity::selectionFingerprint($order),
    'tax_rate' => TaxService::savedRate($order),
    'tax_url' => app_url(CashCheckoutAccess::route('pos/tax?order_id='.(int)$order['id'])),
], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_THROW_ON_ERROR) ?></script>
</body></html>
