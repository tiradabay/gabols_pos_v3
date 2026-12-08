<?php if (($pendingReview ?? null) !== null): ?>
<section class="pending-integrity-review" aria-label="Pending order">
    <p class="pending-order-reference">Pending order · <?= e($orderForReview['order_reference']) ?></p>
    <?php if ($pendingReview['has_unavailable']): ?>
    <div class="pending-availability-notice" role="status">
        <h2>Review unavailable items</h2>
        <p>Remove or replace these selections before checkout.</p>
        <?php foreach ($pendingReview['items'] as $line): if ($line['warnings'] === []) { continue; } ?>
        <div class="pending-unavailable-line">
            <strong><?= e($line['productName']) ?> · <?= e($line['variantLabel']) ?></strong>
            <?php if ($line['variantUnavailable']): ?><span>This item is no longer available.</span><?php endif; ?>
            <?php if ($line['priceInvalid']): ?><span>Price not configured. Ask an administrator to correct the selling price.</span><?php endif; ?>
            <?php foreach ($line['addons'] as $extra): if (!$extra['unavailable']) { continue; } ?>
                <span><?= e($extra['name']) ?> · Unavailable add-on</span>
            <?php endforeach; ?>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
</section>
<?php endif; ?>
