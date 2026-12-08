<section class="checkout-summary" data-pending-review-order="<?= (int)$order['id'] ?>" data-order-reference="<?= e($order['order_reference']) ?>" data-order-status="<?= e($order['status']) ?>">
    <h3 class="cash-modal-summary-title">Order Summary</h3>
    <?php $orderForReview = $order; $showPendingFacts = false; require APP_ROOT . '/app/Views/cashier/pending_integrity_review.php'; ?>
    <?php require APP_ROOT . '/app/Views/cashier/order_summary.php'; ?>
</section>
