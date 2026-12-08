<?php /* $product and $featuredCard are public projections, never raw catalog rows. */ ?>
<article class="menu-card" <?= !$featuredCard ? 'data-menu-card' : '' ?>
    <?php if (!$featuredCard): ?>data-category="<?= e((string) $product['category_id']) ?>" data-search="<?= e(mb_strtolower($product['name'] . ' ' . $product['category'] . ' ' . $product['description'])) ?>" <?= !$matches($product) ? 'hidden' : '' ?><?php endif; ?>>
    <div class="menu-card-photo <?= $product['image'] === '' ? 'has-fallback' : '' ?>">
        <?php if ($product['image'] !== ''): ?><img src="<?= e($product['image']) ?>" alt="<?= e($product['name']) ?>" loading="lazy" decoding="async" width="360" height="360" data-product-photo><?php endif; ?>
        <span class="photo-fallback" <?= $product['image'] !== '' ? 'hidden' : '' ?>>Gabol’s<span>COFFEE &amp; MORE</span></span>
    </div>
    <div class="menu-card-copy">
        <?php if ($product['category'] !== ''): ?><p class="menu-category"><?= e($product['category']) ?></p><?php endif; ?>
        <h3><?= e($product['name']) ?></h3>
        <p class="menu-price"><?= count($product['variants']) > 1 ? 'From ' : '' ?>₱<?= number_format((float) $product['price'], 2) ?></p>
        <?php if (!$featuredCard): ?>
            <ul class="menu-options" aria-label="Sizes and current prices">
                <?php foreach ($product['variants'] as $variant): ?><li><span><?= e($variant['label']) ?></span><span>₱<?= number_format((float) $variant['price'], 2) ?><?= !$variant['available'] ? ' · Unavailable' : '' ?></span></li><?php endforeach; ?>
            </ul>
            <p class="menu-availability <?= !$product['available'] ? 'is-unavailable' : '' ?>"><?= $product['available'] ? 'Available in store' : 'Currently unavailable' ?></p>
        <?php endif; ?>
    </div>
</article>
