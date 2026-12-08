<section data-pending-review-order="<?= (int)$order['id'] ?>" data-order-reference="<?= e($order['order_reference']) ?>" data-order-status="Paid" class="paid-order-details">
    <dl class="paid-order-meta">
        <div><dt>Created</dt><dd><?= e((string)$order['created_at']) ?></dd></div>
        <div><dt>Updated</dt><dd><?= e((string)$order['updated_at']) ?></dd></div>
        <div><dt>Created By</dt><dd><?= e($order['creator_name']) ?> <span class="muted-copy">(<?= e(ucfirst($order['creator_role'])) ?>)</span></dd></div>
    </dl>
    <div class="table-shell">
        <table class="data-table paid-order-items">
            <thead><tr><th>Product</th><th>Variant</th><th>Add-ons</th><th>Qty</th><th>Unit Price</th><th>Line Total</th></tr></thead>
            <tbody>
            <?php foreach ($order['items'] as $item): ?>
                <tr>
                    <td data-label="Product"><?= e($item['product_name_snapshot']) ?></td>
                    <td data-label="Variant"><?= e(implode(' / ', array_filter([$item['size_snapshot'], $item['flavor_snapshot']], static fn(string $v): bool => $v !== '')) ?: 'Standard') ?></td>
                    <td data-label="Add-ons"><?php if ($item['addons']): foreach ($item['addons'] as $addon): ?><div><?= e($addon['addon_name_snapshot']) ?> (<?= e(APP_CURRENCY . $addon['unit_price_snapshot']) ?>)</div><?php endforeach; else: ?>None<?php endif; ?></td>
                    <td data-label="Qty"><?= (int)$item['quantity'] ?></td>
                    <td data-label="Unit Price"><?= e(APP_CURRENCY . $item['unit_price_snapshot']) ?></td>
                    <td data-label="Line Total"><?= e(APP_CURRENCY . $item['line_total']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <div class="payment-change"><span>Subtotal</span><strong><?= e(APP_CURRENCY . $order['subtotal']) ?></strong></div>
    <div class="payment-change"><span>Tax (<?= e(TaxService::label(TaxService::savedRate($order))) ?>%)</span><strong><?= e(APP_CURRENCY . $order['tax_amount']) ?></strong></div>
    <div class="payment-total"><span>Order Total</span><strong><?= e(APP_CURRENCY . $order['total']) ?></strong></div>
    <?php if ($paidReceiptId > 0): ?>
    <div class="paid-order-receipt-action"><a class="small-button cashier-action-primary" data-paid-receipt data-payment-id="<?= $paidReceiptId ?>" data-order-id="<?= (int)$order['id'] ?>" href="<?= e(app_url(CashCheckoutAccess::route('receipt?payment_id=' . $paidReceiptId))) ?>">View Receipt / Reprint</a></div>
    <?php endif; ?>
</section>
