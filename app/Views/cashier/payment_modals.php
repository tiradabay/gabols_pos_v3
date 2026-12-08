    <?php foreach (['Cash' => CashCheckoutAccess::enabled(), 'GCash' => $gcashAvailable] as $paymentModalMethod => $paymentModalAvailable): if (!$paymentModalAvailable) continue; $paymentModalKey = strtolower($paymentModalMethod); ?>
    <dialog class="pos-gcash-dialog" data-<?= $paymentModalKey ?>-payment-dialog aria-labelledby="pos-<?= $paymentModalKey ?>-dialog-title">
        <div class="pos-gcash-dialog-header">
            <?php if ($paymentModalMethod === 'Cash'): ?><div><p class="cash-modal-eyebrow" data-cash-dialog-eyebrow>Order · Pending</p><h2 id="pos-cash-dialog-title">Cash Payment</h2><p class="cash-modal-reference" data-cash-dialog-reference>Preparing order…</p></div><button type="button" class="pos-button pos-button--secondary cash-modal-close" data-close-cash-dialog aria-label="Close Cash payment">×</button>
            <?php else: ?><div><p class="cash-modal-eyebrow">Physical QR · Manual verification</p><h2 id="pos-gcash-dialog-title">GCash Payment</h2><p class="cash-modal-reference" data-gcash-dialog-reference>Preparing order…</p></div><button type="button" class="pos-button pos-button--secondary cash-modal-close" data-close-gcash-dialog aria-label="Close GCash payment">×</button><?php endif; ?>
        </div>
        <p class="pos-gcash-dialog-status" data-<?= $paymentModalKey ?>-dialog-status role="status">Preparing your saved order…</p>
        <iframe name="pos-<?= $paymentModalKey ?>-payment" title="<?= e($paymentModalMethod) ?> payment details and verification" data-<?= $paymentModalKey ?>-payment-frame hidden></iframe>
        <?php if ($paymentModalMethod === 'Cash'): ?><footer class="cash-modal-footer" data-cash-dialog-footer hidden><button type="button" class="pos-button pos-button--secondary" data-cash-dialog-edit>Edit Order</button><button type="button" class="pos-button pos-button--secondary" data-cash-dialog-cancel>Cancel / Close</button></footer>
        <?php else: ?><footer class="cash-modal-footer gcash-modal-footer" data-gcash-dialog-footer hidden><span class="gcash-footer-status">Pending</span></footer><?php endif; ?>
    </dialog>
    <?php endforeach; ?>
    <dialog class="pos-gcash-dialog pos-receipt-dialog" data-pos-receipt-modal aria-labelledby="pos-receipt-title">
        <div class="pos-gcash-dialog-header"><h2 id="pos-receipt-title">Payment Receipt</h2><button type="button" class="pos-button pos-button--secondary pos-receipt-close" data-close-pos-receipt aria-label="Close receipt"><span aria-hidden="true">×</span></button></div>
        <p class="pos-gcash-dialog-status" data-pos-receipt-status role="status">Loading your saved receipt…</p>
        <button type="button" class="pos-button pos-button--secondary pos-receipt-retry" data-pos-receipt-retry hidden>Retry receipt</button>
        <iframe title="Saved payment receipt and print actions" data-pos-receipt-frame hidden></iframe>
    </dialog>
    <script src="<?= app_url('assets/js/pos-receipt.js?v=' . filemtime(APP_ROOT . '/public/assets/js/pos-receipt.js')) ?>" defer></script>
    <script src="<?= app_url('assets/js/gcash-pos-modal.js?v=' . filemtime(APP_ROOT . '/public/assets/js/gcash-pos-modal.js')) ?>" defer></script>
