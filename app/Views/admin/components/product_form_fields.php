<input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
<input type="hidden" name="product_id" value="<?= (int)($productFormValues['id'] ?? 0) ?>">
<label>Product name
    <input type="text" name="name" maxlength="150" required value="<?= e((string)($productFormValues['name'] ?? '')) ?>">
</label>
<label>Category
    <select name="category_id">
        <option value="">Uncategorized</option>
        <?php foreach ($categories as $category): ?>
        <option value="<?= (int)$category['id'] ?>" <?= (int)($productFormValues['category_id'] ?? 0) === (int)$category['id'] ? 'selected' : '' ?>><?= e($category['name']) ?></option>
        <?php endforeach; ?>
    </select>
</label>
<label>Description
    <textarea name="description" rows="3" maxlength="5000"><?= e((string)($productFormValues['description'] ?? '')) ?></textarea>
</label>
<label>Product image (JPG, PNG, WebP; up to 5 MB)
    <input type="file" name="image" accept="image/jpeg,image/png,image/webp">
</label>
<?php if (!empty($productFormValues['image_path'])): ?>
<img class="product-thumbnail" src="<?= app_url($productFormValues['image_path']) ?>" alt="Current product image">
<?php endif; ?>
