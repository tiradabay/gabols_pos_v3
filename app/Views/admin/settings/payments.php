<?php $collectionEnabled = CashCheckoutAccess::gcashEnabled(); ?>
<section class="panel-section settings-store settings-gcash">
    <div class="panel-header"><h2>GCash merchant QR settings — legacy / optional</h2><span class="tag"><?= $collectionEnabled ? 'Collection enabled' : 'Collection OFF' ?></span></div>
    <p class="settings-note">Checkout uses the physical GCash QR at the counter. These optional legacy image settings are retained for compatibility; an uploaded QR is not required to accept a manually verified reference in the POS.</p>
    <?php if (!$collectionEnabled): ?><p class="settings-gcash-status"><strong>GCash payment collection is still disabled.</strong></p><?php endif; ?>
    <p class="muted-copy">Configure the official merchant GCash/QRPH image supplied by the business. Saving these settings does not activate GCash or accept a payment. Never enter a PIN, OTP, wallet password, banking password or API secret.</p>
    <form method="post" action="<?= app_url('admin/settings/store/gcash/save') ?>" enctype="multipart/form-data" class="settings-form stacked-form">
        <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
        <label>Merchant Display Name<input name="merchant_name" maxlength="150" required value="<?= e($values['merchant_name']) ?>" aria-describedby="merchant-name-help"></label>
        <p id="merchant-name-help" class="settings-note">Use the business name displayed for the genuine merchant account.</p>
        <label>Reference Label <span class="settings-optional">(optional)</span><input name="reference_label" maxlength="100" value="<?= e($values['reference_label']) ?>"></label>
        <label>Merchant QR Image Upload<input type="file" name="merchant_qr" accept="image/png,image/jpeg,image/webp" aria-describedby="merchant-image-help" <?= empty($merchantPreview['image']) ? 'required' : '' ?>></label>
        <p id="merchant-image-help" class="settings-note">PNG, JPG/JPEG or WebP. Maximum 2 MB, 4096 pixels per side and 12 megapixels. Stored privately, outside public assets.<?= empty($merchantPreview['image']) ? ' Upload an official merchant QR to save the initial configuration.' : ' Leave the file empty to keep the saved QR. A replacement is validated before the saved configuration is updated.' ?></p>
        <div class="form-actions"><button type="submit" class="primary-button">Save merchant QR</button><a class="small-button" href="<?= app_url('admin/settings/store') ?>">Back to Store Information</a></div>
    </form>
    <section class="settings-divider settings-gcash-preview" aria-labelledby="merchant-preview-title">
        <h3 id="merchant-preview-title">Saved merchant configuration</h3>
        <?php if (!empty($merchantPreview['image'])): ?>
            <dl class="settings-account">
                <div><dt>Merchant</dt><dd><?= e($merchantPreview['merchant_name']) ?></dd></div>
                <?php if ($merchantPreview['reference_label'] !== ''): ?><div><dt>Reference label</dt><dd><?= e($merchantPreview['reference_label']) ?></dd></div><?php endif; ?>
            </dl>
            <img src="<?= e(app_url('admin/settings/store/gcash/image') . '?v=' . rawurlencode($merchantPreview['version'])) ?>" alt="Saved merchant QR for <?= e($merchantPreview['merchant_name']) ?>">
        <?php else: ?>
            <p class="settings-note">No merchant QR has been configured yet.</p>
        <?php endif; ?>
        <p class="settings-note">Before activation, scan this QR using GCash and confirm that the recipient is the correct Gabol’s merchant account.</p>
        <p class="settings-note">This is a manual recipient check; the system does not verify account ownership automatically. No payment is needed during configuration.</p>
    </section>
</section>
