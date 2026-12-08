<div class="payment-lines">
<?php foreach ($lines as $item): ?>
    <div class="payment-line">
        <div class="payment-line-copy">
            <strong><?= e($item['product_name_snapshot']) ?></strong>
            <span><?= e(implode(' / ', array_filter([$item['size_snapshot'], $item['flavor_snapshot']], static fn($v) => $v !== '')) ?: 'Standard') ?></span>
            <span><?= e((string)$item['quantity']) ?> × <?= e(APP_CURRENCY . $item['unit_price_snapshot']) ?> base price</span>
            <?php foreach ($item['addons'] as $addon): ?>
                <span>+ <?= e($addon['addon_name_snapshot']) ?> · <?= e(APP_CURRENCY . $addon['unit_price_snapshot']) ?> each</span>
            <?php endforeach; ?>
        </div>
        <strong class="payment-line-amount"><?= e(APP_CURRENCY . $item['line_total']) ?></strong>
    </div>
<?php endforeach; ?>
</div>
