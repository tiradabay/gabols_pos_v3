<section class="panel-section settings-panel settings-profile" id="profile" aria-labelledby="profile-title">
    <div class="panel-header"><div><h2 id="profile-title">Change Profile</h2><p class="settings-note">Your Admin display name and profile picture. Store-wide details are managed separately below.</p></div><span class="settings-role">Admin</span></div>
    <form method="post" action="<?= app_url('account/profile/save') ?>" enctype="multipart/form-data" class="stacked-form">
        <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
        <div class="settings-profile-overview">
            <?php if ($profile['picture_token']): ?><img class="settings-profile-picture" src="<?= e(app_url('account/profile/picture?v=' . $profile['picture_token'])) ?>" alt="Your current Admin profile picture" width="88" height="88"><?php else: ?><div class="settings-profile-placeholder" aria-label="No profile picture"><svg viewBox="0 0 48 48" aria-hidden="true"><circle cx="24" cy="17" r="7"></circle><path d="M10 40v-3a14 14 0 0 1 28 0v3"></path></svg></div><?php endif; ?>
            <div><strong><?= e($actor['full_name']) ?></strong><p class="settings-note">Username: <?= e($profile['username']) ?></p><p class="settings-note">Only your own Admin profile is updated here.</p></div>
        </div>
        <div class="settings-fields">
            <label>Display name<input type="text" name="full_name" maxlength="150" required autocomplete="name" value="<?= e($profile['full_name']) ?>"></label>
            <label>Profile picture<input type="file" name="profile_picture" accept="image/jpeg,image/png,image/webp" aria-describedby="profile-picture-help"></label>
        </div>
        <p class="settings-note" id="profile-picture-help">JPG, PNG or WebP · up to 2 MB · up to 4096 pixels per side and 12 megapixels. Leave blank to keep your current picture.</p>
        <?php if ($profile['picture_token']): ?><label class="settings-check"><input type="checkbox" name="remove_picture" value="1">Remove current profile picture</label><?php endif; ?>
        <div class="form-actions"><button type="submit" class="primary-button">Save profile</button></div>
    </form>
</section>

<section class="panel-section settings-panel settings-store">
    <div class="panel-header"><div><h2>Store details</h2><p class="settings-note">Keep your store contact details and receipt preferences in one place.</p></div></div>
    <form method="post" action="<?= app_url('admin/settings/store/save') ?>" class="stacked-form">
        <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
        <div class="settings-fields">
            <label class="settings-wide">Store Name<input type="text" name="store_name" maxlength="150" required value="<?= e($values['store_name'] ?? '') ?>" autocomplete="organization"></label>
            <label class="settings-wide">Address<textarea name="address" rows="3" maxlength="1000" autocomplete="street-address"><?= e($values['address'] ?? '') ?></textarea></label>
            <label>Contact Number<input type="tel" name="contact_number" maxlength="50" value="<?= e($values['contact_number'] ?? '') ?>" autocomplete="tel"></label>
            <label>Email <span class="settings-optional">(optional)</span><input type="email" name="email" maxlength="254" value="<?= e($values['email'] ?? '') ?>" autocomplete="email"><span class="settings-note"></span></label>
        </div>
        <div class="settings-divider"><h3>Receipt preferences</h3><p class="settings-note">Saved store details, header and footer appear on payment receipts and reprints.</p></div>
        <div class="settings-fields">
            <label>Receipt Header<textarea name="receipt_header" rows="3" maxlength="500"><?= e($values['receipt_header'] ?? '') ?></textarea></label>
            <label>Receipt Footer<textarea name="receipt_footer" rows="3" maxlength="500"><?= e($values['receipt_footer'] ?? '') ?></textarea></label>
        </div>
        <div class="settings-divider"><h3>Tax Settings</h3><p class="settings-note" id="tax-rate-help">Current rate used for new orders. Saved orders keep their original rate.</p></div>
        <div class="settings-fields">
            <label>Tax Rate (%)<input type="number" name="tax_rate" min="0" max="100" step="0.01" required value="<?= e($values['tax_rate'] ?? '') ?>" aria-describedby="tax-rate-help"></label>
        </div>
        <div class="form-actions"><button type="submit" class="primary-button">Save Changes</button></div>
    </form>
</section>

<section class="panel-section"><h2>Payment settings</h2><p class="muted-copy">Configure the business merchant QR separately from payment activation.</p><a class="small-button" href="<?= app_url('admin/settings/store/gcash') ?>">GCash merchant QR settings</a></section>
