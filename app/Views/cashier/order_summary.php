        <?php $lines = $order['items']; require APP_ROOT . '/app/Views/cashier/payment_lines.php'; ?>
        <div class="payment-change"><span>Subtotal</span><strong><?= e(APP_CURRENCY . $order['subtotal']) ?></strong></div>
        <div class="payment-change cash-modal-tax-row"><span>Tax (<?= e(TaxService::label(TaxService::savedRate($order))) ?>%)</span><strong><?= e(APP_CURRENCY . $order['tax_amount']) ?></strong></div>
        <div class="payment-total"><span>Total due</span><strong><?= e(APP_CURRENCY . $order['total']) ?></strong></div>
