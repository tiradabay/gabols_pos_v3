<?php

declare(strict_types=1);
require_once __DIR__ . '/../Services/ProductPrice.php';

class Catalog
{
    public static function categories(bool $activeOnly = false): array
    {
        $sql = 'SELECT id, name, is_active FROM categories';
        if ($activeOnly) {
            $sql .= ' WHERE is_active = 1';
        }

        $sql .= ' ORDER BY name';

        return get_db_connection()->query($sql)->fetchAll();
    }

    public static function products(string $search = '', bool $activeOnly = false): array
    {
        $sql = 'SELECT p.id, p.category_id, p.name, p.description, p.base_price, p.image_path,
                    p.is_active, p.created_at, c.name AS category_name,
                    COUNT(v.id) AS variant_count
                FROM products p
                LEFT JOIN categories c ON c.id = p.category_id
                LEFT JOIN product_variants v ON v.product_id = p.id
                WHERE (:search = \'\' OR p.name LIKE :name_search OR c.name LIKE :category_search)';
        if ($activeOnly) {
            $sql .= ' AND p.is_active = 1';
        }
        $sql .= ' GROUP BY p.id, p.category_id, p.name, p.description, p.base_price,
                    p.image_path, p.is_active, p.created_at, c.name
                  ORDER BY p.name';
        $stmt = get_db_connection()->prepare($sql);
        $term = trim($search);
        $stmt->execute([
            'search' => $term,
            'name_search' => '%' . $term . '%',
            'category_search' => '%' . $term . '%',
        ]);

        return $stmt->fetchAll();
    }

    public static function product(int $id): ?array
    {
        $stmt = get_db_connection()->prepare('SELECT * FROM products WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $id]);
        $product = $stmt->fetch();

        return $product ?: null;
    }

    public static function variants(?int $productId = null, bool $activeOnly = false): array
    {
        $conditions = [];
        $params = [];

        if ($productId !== null) {
            $conditions[] = 'v.product_id = :product_id';
            $params['product_id'] = $productId;
        }
        if ($activeOnly) {
            $conditions[] = 'v.is_active = 1 AND p.is_active = 1';
        }

        $sql = 'SELECT v.id, v.product_id, v.size, v.flavor, v.price, v.is_active,
                    v.recipe_is_complete,
                    p.name AS product_name
                FROM product_variants v
                INNER JOIN products p ON p.id = v.product_id';
        if ($conditions) {
            $sql .= ' WHERE ' . implode(' AND ', $conditions);
        }
        $sql .= ' ORDER BY p.name, v.size, v.flavor';

        $stmt = get_db_connection()->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll();
    }

    public static function categoriesWithProductCounts(): array
    {
        return get_db_connection()->query(
            'SELECT c.id, c.name, c.is_active, COUNT(p.id) AS product_count
             FROM categories c LEFT JOIN products p ON p.category_id = c.id
             GROUP BY c.id, c.name, c.is_active ORDER BY c.name'
        )->fetchAll();
    }

    public static function saveCategory(int $id, string $name, ?bool $active = null): void
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 100) {
            throw new InvalidArgumentException('Category names must contain 1 to 100 characters.');
        }

        $pdo = get_db_connection();
        try {
            if ($id > 0) {
                $stmt = $pdo->prepare('UPDATE categories SET name = :name, is_active = COALESCE(:active, is_active) WHERE id = :id');
                $stmt->execute(['name' => $name, 'active' => $active === null ? null : (int)$active, 'id' => $id]);
                if ($stmt->rowCount() === 0 && !self::categoryExists($id)) {
                    throw new InvalidArgumentException('The selected category was not found.');
                }
                return;
            }

            $stmt = $pdo->prepare('INSERT INTO categories (name, is_active) VALUES (:name, :active)');
            $stmt->execute(['name' => $name, 'active' => (int)($active ?? true)]);
        } catch (PDOException $exception) {
            if ((int)($exception->errorInfo[1] ?? 0) === 1062) {
                throw new InvalidArgumentException('A category with this name already exists.');
            }
            throw $exception;
        }
    }

    public static function deleteCategory(int $id): void
    {
        $pdo = get_db_connection();
        $pdo->beginTransaction();
        try {
            // Lock the parent before checking children so concurrent assignments
            // cannot slip between the dependency check and deletion.
            $category = $pdo->prepare('SELECT id FROM categories WHERE id = :id FOR UPDATE');
            $category->execute(['id' => $id]);
            if (!$category->fetchColumn()) {
                throw new InvalidArgumentException('The selected category was not found.');
            }
            $products = $pdo->prepare('SELECT id FROM products WHERE category_id = :id LIMIT 1 FOR UPDATE');
            $products->execute(['id' => $id]);
            if ($products->fetchColumn()) {
                throw new InvalidArgumentException('This category cannot be deleted because products are currently assigned to it.');
            }
            $addons = $pdo->prepare('SELECT addon_id FROM addon_categories WHERE category_id = :id LIMIT 1 FOR UPDATE');
            $addons->execute(['id' => $id]);
            if ($addons->fetchColumn()) {
                throw new InvalidArgumentException('This category cannot be deleted because add-ons are currently assigned to it.');
            }
            $delete = $pdo->prepare('DELETE FROM categories WHERE id = :id');
            $delete->execute(['id' => $id]);
            $pdo->commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            throw $exception;
        }
    }

    public static function saveProduct(
        int $id,
        ?int $categoryId,
        string $name,
        string $description,
        ?string $priceInput,
        ?string $imagePath
    ): int {
        $name = trim($name);
        $description = trim($description);
        if ($name === '' || mb_strlen($name) > 150) {
            throw new InvalidArgumentException('Product names must contain 1 to 150 characters.');
        }
        if (mb_strlen($description) > 5000) {
            throw new InvalidArgumentException('Product descriptions cannot exceed 5,000 characters.');
        }
        // The product details form no longer sets prices. An explicit legacy
        // price retains the original validation/default-variant behavior.
        $price = $priceInput === null ? null : ProductPrice::normalize($priceInput);

        $pdo = get_db_connection();
        // All product identity writes share this database-scoped lock, including
        // Uncategorized products. Hold it until the product/variant commit finishes.
        $lockName = 'gabols.products.' . sha1((string)$pdo->query('SELECT DATABASE()')->fetchColumn());
        $lock = $pdo->prepare('SELECT GET_LOCK(?, 5)');
        $lock->execute([$lockName]);
        if ((int)$lock->fetchColumn() !== 1) {
            throw new RuntimeException('Product saving is busy. Please try again.');
        }
        try {
            if ($categoryId !== null) {
                $category = $pdo->prepare('SELECT 1 FROM categories WHERE id = :id AND is_active = 1');
                $category->execute(['id' => $categoryId]);
                if (!$category->fetchColumn()) {
                    throw new InvalidArgumentException('Select an active category.');
                }
            }

            if ($id > 0) {
                $existing = self::product($id);
                if ($existing === null) {
                    throw new InvalidArgumentException('The selected product was not found.');
                }

                $pdo->beginTransaction();
                try {
                    self::requireUniqueProductName($pdo, $id, $categoryId, $name);
                    $stmt = $pdo->prepare(
                        'UPDATE products
                         SET category_id = :category_id, name = :name, description = :description,
                             base_price = COALESCE(:base_price, base_price), image_path = COALESCE(:image_path, image_path)
                         WHERE id = :id'
                    );
                    $stmt->execute([
                        'category_id' => $categoryId,
                        'name' => $name,
                        'description' => $description !== '' ? $description : null,
                        'base_price' => $price,
                        'image_path' => $imagePath,
                        'id' => $id,
                    ]);

                    if ($price !== null) {
                        $variant = $pdo->prepare(
                            'UPDATE product_variants SET price = :price
                             WHERE product_id = :product_id AND size = \'\' AND flavor = \'\''
                        );
                        $variant->execute(['price' => $price, 'product_id' => $id]);
                    }
                    $pdo->commit();
                } catch (Throwable $exception) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    throw $exception;
                }

                return $id;
            }

            $pdo->beginTransaction();
            try {
                self::requireUniqueProductName($pdo, 0, $categoryId, $name);
                $stmt = $pdo->prepare(
                    'INSERT INTO products (category_id, name, description, base_price, image_path)
                     VALUES (:category_id, :name, :description, :base_price, :image_path)'
                );
                $stmt->execute([
                    'category_id' => $categoryId,
                    'name' => $name,
                    'description' => $description !== '' ? $description : null,
                    // Compatibility value only: no sellable/default variant is
                    // created until a valid price is explicitly configured.
                    'base_price' => $price ?? '0.00',
                    'image_path' => $imagePath,
                ]);
                $productId = (int) $pdo->lastInsertId();

                if ($price !== null) {
                    $variant = $pdo->prepare(
                        'INSERT INTO product_variants (product_id, size, flavor, price)
                         VALUES (:product_id, \'\', \'\', :price)'
                    );
                    $variant->execute(['product_id' => $productId, 'price' => $price]);
                }
                $pdo->commit();

                return $productId;
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $exception;
            }
        } finally {
            try { $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lockName]); }
            catch (PDOException $exception) { error_log('Product save lock release failed.'); }
        }
    }

    private static function requireUniqueProductName(PDO $pdo, int $id, ?int $categoryId, string $name): void
    {
        $query = $pdo->prepare('SELECT id, name FROM products WHERE '
            . ($categoryId === null ? 'category_id IS NULL' : 'category_id = :category_id') . ' FOR UPDATE');
        $query->execute($categoryId === null ? [] : ['category_id'=>$categoryId]);
        $normalized = mb_strtolower($name, 'UTF-8');
        foreach ($query->fetchAll() as $product) {
            if ((int)$product['id'] !== $id && mb_strtolower(trim($product['name']), 'UTF-8') === $normalized) {
                throw new InvalidArgumentException('A product with this name already exists in the selected category. Use a different name or category.');
            }
        }
    }

    public static function setProductActive(int $id, bool $active): void
    {
        self::setActive('products', $id, $active);
    }

    public static function saveVariant(
        int $id,
        int $productId,
        string $size,
        string $flavor,
        string $priceInput
    ): void {
        $size = trim($size);
        $flavor = trim($flavor);
        if (!in_array($size, ['', 'Small', 'Medium', 'Large'], true)) {
            throw new InvalidArgumentException('Choose Small, Medium, Large, or no size.');
        }
        if (mb_strlen($flavor) > 80) {
            throw new InvalidArgumentException('Flavor names cannot exceed 80 characters.');
        }
        $price = ProductPrice::normalize($priceInput);

        $pdo = get_db_connection();
        $product = $pdo->prepare('SELECT 1 FROM products WHERE id = :id');
        $product->execute(['id' => $productId]);
        if (!$product->fetchColumn()) {
            throw new InvalidArgumentException('Select an existing product.');
        }

        if ($id > 0) {
            $stmt = $pdo->prepare(
                'UPDATE product_variants
                 SET size = :size, flavor = :flavor, price = :price
                 WHERE id = :id AND product_id = :product_id'
            );
            $stmt->execute([
                'size' => $size,
                'flavor' => $flavor,
                'price' => $price,
                'id' => $id,
                'product_id' => $productId,
            ]);
            if ($stmt->rowCount() === 0) {
                $existing = $pdo->prepare('SELECT 1 FROM product_variants WHERE id = :id AND product_id = :product_id');
                $existing->execute(['id' => $id, 'product_id' => $productId]);
                if (!$existing->fetchColumn()) {
                    throw new InvalidArgumentException('The selected variant was not found for this product.');
                }
            }
            return;
        }

        $stmt = $pdo->prepare(
            'INSERT INTO product_variants (product_id, size, flavor, price)
             VALUES (:product_id, :size, :flavor, :price)'
        );
        $stmt->execute([
            'product_id' => $productId,
            'size' => $size,
            'flavor' => $flavor,
            'price' => $price,
        ]);
    }

    public static function setVariantActive(int $id, bool $active): void
    {
        self::setActive('product_variants', $id, $active);
    }

    public static function addons(): array
    {
        $pdo = get_db_connection();
        $addons = $pdo->query('SELECT * FROM addons ORDER BY name')->fetchAll();
        foreach ($addons as &$addon) {
            $addonId = (int) $addon['id'];
            $stmt = $pdo->prepare(
                'SELECT ap.product_id, p.name
                 FROM addon_products ap INNER JOIN products p ON p.id = ap.product_id
                 WHERE ap.addon_id = :id'
            );
            $stmt->execute(['id' => $addonId]);
            $addon['products'] = $stmt->fetchAll();
            $addon['product_ids'] = array_map('intval', array_column($addon['products'], 'product_id'));

            $stmt = $pdo->prepare(
                'SELECT ac.category_id, c.name
                 FROM addon_categories ac INNER JOIN categories c ON c.id = ac.category_id
                 WHERE ac.addon_id = :id'
            );
            $stmt->execute(['id' => $addonId]);
            $addon['categories'] = $stmt->fetchAll();
            $addon['category_ids'] = array_map('intval', array_column($addon['categories'], 'category_id'));

            $stmt = $pdo->prepare(
                'SELECT ai.ingredient_id, ai.quantity_per_serving, i.name, i.unit
                 FROM addon_ingredients ai
                 INNER JOIN ingredients i ON i.id = ai.ingredient_id
                 WHERE ai.addon_id = :id'
            );
            $stmt->execute(['id' => $addonId]);
            $addon['ingredients'] = $stmt->fetchAll();
        }
        unset($addon);

        return $addons;
    }

    public static function saveAddon(int $id, array $input): int
    {
        $nameInput = $input['name'] ?? '';
        $priceInput = $input['price'] ?? '';
        if (!is_string($nameInput) || !is_string($priceInput)) {
            throw new InvalidArgumentException('Add-on name and price are required.');
        }
        $name = trim($nameInput);
        if ($name === '' || mb_strlen($name) > 120) {
            throw new InvalidArgumentException('Add-on names must contain 1 to 120 characters.');
        }
        $price = self::decimal($priceInput, 2, false, 'Add-on price');
        $productIds = self::ids($input['product_ids'] ?? []);
        $categoryIds = self::ids($input['category_ids'] ?? []);
        if (!$productIds && !$categoryIds) {
            throw new InvalidArgumentException('Choose at least one supported product or category.');
        }

        $ingredientInputs = $input['ingredient_quantities'] ?? [];
        if (!is_array($ingredientInputs)) {
            throw new InvalidArgumentException('Add-on ingredient quantities are invalid.');
        }

        $ingredientQuantities = [];
        foreach ($ingredientInputs as $ingredientId => $quantityInput) {
            if (!is_scalar($quantityInput)) {
                throw new InvalidArgumentException('Add-on ingredient quantities are invalid.');
            }
            if (trim((string) $quantityInput) === '') {
                continue;
            }
            $ingredientId = filter_var($ingredientId, FILTER_VALIDATE_INT);
            if (!$ingredientId || $ingredientId < 1) {
                throw new InvalidArgumentException('An add-on ingredient selection is invalid.');
            }
            $ingredientQuantities[(int) $ingredientId] =
                self::decimal((string) $quantityInput, 3, true, 'Add-on ingredient quantity');
        }

        $pdo = get_db_connection();
        $pdo->beginTransaction();
        try {
            if ($id > 0) {
                $stmt = $pdo->prepare('UPDATE addons SET name = :name, price = :price WHERE id = :id');
                $stmt->execute(['name' => $name, 'price' => $price, 'id' => $id]);
                if ($stmt->rowCount() === 0) {
                    $exists = $pdo->prepare('SELECT 1 FROM addons WHERE id = :id');
                    $exists->execute(['id' => $id]);
                    if (!$exists->fetchColumn()) {
                        throw new InvalidArgumentException('The selected add-on was not found.');
                    }
                }
                $addonId = $id;
                foreach (['addon_products', 'addon_categories', 'addon_ingredients'] as $table) {
                    $delete = $pdo->prepare('DELETE FROM ' . $table . ' WHERE addon_id = :id');
                    $delete->execute(['id' => $addonId]);
                }
            } else {
                $stmt = $pdo->prepare('INSERT INTO addons (name, price) VALUES (:name, :price)');
                $stmt->execute(['name' => $name, 'price' => $price]);
                $addonId = (int) $pdo->lastInsertId();
            }

            self::insertMappings($pdo, 'addon_products', 'product_id', $addonId, $productIds, 'products');
            self::insertMappings($pdo, 'addon_categories', 'category_id', $addonId, $categoryIds, 'categories');
            foreach ($ingredientQuantities as $ingredientId => $quantity) {
                $exists = $pdo->prepare('SELECT 1 FROM ingredients WHERE id = :id');
                $exists->execute(['id' => $ingredientId]);
                if (!$exists->fetchColumn()) {
                    throw new InvalidArgumentException('One of the selected add-on ingredients was not found.');
                }
                $stmt = $pdo->prepare(
                    'INSERT INTO addon_ingredients (addon_id, ingredient_id, quantity_per_serving)
                     VALUES (:addon_id, :ingredient_id, :quantity)'
                );
                $stmt->execute([
                    'addon_id' => $addonId,
                    'ingredient_id' => $ingredientId,
                    'quantity' => $quantity,
                ]);
            }

            $pdo->commit();
            return $addonId;
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    public static function setAddonActive(int $id, bool $active): void
    {
        self::setActive('addons', $id, $active);
    }

    private static function setActive(string $table, int $id, bool $active): void
    {
        if (!in_array($table, ['products', 'product_variants', 'addons'], true) || $id < 1) {
            throw new InvalidArgumentException('The selected record is invalid.');
        }

        $stmt = get_db_connection()->prepare('UPDATE ' . $table . ' SET is_active = :active WHERE id = :id');
        $stmt->execute(['active' => (int) $active, 'id' => $id]);
        if ($stmt->rowCount() === 0) {
            $exists = get_db_connection()->prepare('SELECT 1 FROM ' . $table . ' WHERE id = :id');
            $exists->execute(['id' => $id]);
            if (!$exists->fetchColumn()) {
                throw new InvalidArgumentException('The selected record was not found.');
            }
        }
    }

    private static function insertMappings(
        PDO $pdo,
        string $mappingTable,
        string $idColumn,
        int $addonId,
        array $ids,
        string $targetTable
    ): void {
        foreach ($ids as $id) {
            $exists = $pdo->prepare('SELECT 1 FROM ' . $targetTable . ' WHERE id = :id');
            $exists->execute(['id' => $id]);
            if (!$exists->fetchColumn()) {
                throw new InvalidArgumentException('One of the selected add-on targets is inactive or missing.');
            }

            $stmt = $pdo->prepare(
                'INSERT INTO ' . $mappingTable . ' (addon_id, ' . $idColumn . ') VALUES (:addon_id, :target_id)'
            );
            $stmt->execute(['addon_id' => $addonId, 'target_id' => $id]);
        }
    }

    private static function ids(mixed $value): array
    {
        if ($value === null) {
            return [];
        }
        if (!is_array($value)) {
            throw new InvalidArgumentException('A selected product or category list is invalid.');
        }

        $ids = [];
        foreach ($value as $item) {
            $id = filter_var($item, FILTER_VALIDATE_INT);
            if (!$id || $id < 1) {
                throw new InvalidArgumentException('A selected product or category is invalid.');
            }
            $ids[$id] = $id;
        }

        return array_values($ids);
    }

    private static function categoryExists(int $id): bool
    {
        $stmt = get_db_connection()->prepare('SELECT 1 FROM categories WHERE id = :id');
        $stmt->execute(['id' => $id]);

        return (bool) $stmt->fetchColumn();
    }

    private static function decimal(string $value, int $scale, bool $positive, string $label): string
    {
        $pattern = $scale === 2 ? '/^\d{1,8}(?:\.\d{1,2})?$/D' : '/^\d{1,9}(?:\.\d{1,3})?$/D';
        $value = trim($value);
        if (!preg_match($pattern, $value)) {
            throw new InvalidArgumentException($label . ' must be a non-negative number with at most ' . $scale . ' decimal places.');
        }

        [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '');
        $whole = (string) (int) $whole;
        $fraction = str_pad($fraction, $scale, '0');
        if ($positive && (int) ($whole . $fraction) === 0) {
            throw new InvalidArgumentException($label . ' must be greater than zero.');
        }

        return $whole . '.' . $fraction;
    }
}
