<?php

declare(strict_types=1);

require_once __DIR__ . '/../Services/RestockHistoryVisibilityService.php';

class ManagementController
{
    public function products(): void
    {
        RoleMiddleware::requireAccess();
        $this->requireMethod('GET');

        $search = trim((string) ($_GET['q'] ?? ''));
        $editId = $this->queryId('edit');
        $editingProduct = $editId > 0 ? Catalog::product($editId) : null;
        if (($_SERVER['HTTP_X_GABOLS_PRODUCT_MODAL'] ?? '') === '1' && $editId > 0) {
            header('Cache-Control: no-store, private');
            if ($editingProduct === null) {
                render_json(['ok' => false, 'message' => 'The selected product was not found.'], 404);
            }
            render_json([
                'ok' => true,
                'product' => $editingProduct,
                'image_url' => !empty($editingProduct['image_path']) ? app_url($editingProduct['image_path']) : '',
                'categories' => Catalog::categories(),
                'variants' => Catalog::variants($editId),
            ]);
        }
        if ($editId > 0 && $editingProduct === null) {
            flash_message('error', 'The selected product was not found.');
            redirect('/admin/products');
        }

        $title = 'Product Management';
        $csrfToken = generate_csrf_token();
        $categories = Catalog::categories(true);
        $categoryRows = Catalog::categoriesWithProductCounts();
        $products = Catalog::products($search);
        $allProducts = Catalog::products();
        $variants = Catalog::variants();
        $lowStockCount = Inventory::lowStockCount();
        require APP_ROOT . '/app/Views/admin/products.php';
    }

    public function addons(): void
    {
        RoleMiddleware::requireAccess();
        $this->requireMethod('GET');

        $editId = $this->queryId('edit');
        $addons = Catalog::addons();
        $editingAddon = null;
        foreach ($addons as $addon) {
            if ((int) $addon['id'] === $editId) {
                $editingAddon = $addon;
                break;
            }
        }
        if ($editId > 0 && $editingAddon === null) {
            flash_message('error', 'The selected add-on was not found.');
            redirect('/admin/addons');
        }

        $title = 'Add-on Management';
        $csrfToken = generate_csrf_token();
        $categories = Catalog::categories(true);
        $products = Catalog::products();
        $ingredients = Inventory::ingredients();
        $lowStockCount = Inventory::lowStockCount();
        require APP_ROOT . '/app/Views/admin/addons.php';
    }

    public function inventory(): void
    {
        RoleMiddleware::requireAccess();
        $this->requireMethod('GET');

        $ingredientId = $this->queryId('ingredient');
        $editingIngredient = $this->queryId('edit') === 1 && $ingredientId > 0
            ? Inventory::ingredient($ingredientId)
            : null;
        if ($this->queryId('edit') === 1 && $ingredientId > 0 && $editingIngredient === null) {
            flash_message('error', 'The selected ingredient was not found.');
            redirect('/admin/inventory');
        }

        $restockRequestToken = RestockRequestService::issue();
        $restockIngredientId = $this->queryId('restock');
        $restockModal = ($_SERVER['HTTP_X_GABOLS_RESTOCK_MODAL'] ?? '') === '1';
        if ($restockIngredientId > 0) {
            $restockIngredient = Inventory::ingredient($restockIngredientId);
            if ($restockIngredient === null || (int) $restockIngredient['is_active'] !== 1) {
                if ($restockModal) {
                    header('Cache-Control: no-store, private');
                    render_json(['ok' => false, 'message' => 'The selected ingredient is not available for restocking.'], 422);
                }
                flash_message('error', 'The selected ingredient is not available for restocking.');
                redirect('/admin/inventory');
            }
            if ($restockModal) {
                header('Cache-Control: no-store, private');
                render_json([
                    'ok' => true,
                    'ingredient' => array_intersect_key($restockIngredient, array_flip(['id', 'name', 'unit', 'current_quantity'])),
                    'restock_request_token' => $restockRequestToken,
                ]);
            }
        }

        $title = 'Inventory Management';
        $csrfToken = generate_csrf_token();
        $ingredientSearch = isset($_GET['q']) && is_string($_GET['q']) ? trim($_GET['q']) : '';
        $ingredients = Inventory::ingredients($ingredientSearch);
        $ingredientCosts = IngredientCostService::inventory((int)($_SESSION['user_id'] ?? 0));
        $recipeCosts = IngredientCostService::recipes((int)($_SESSION['user_id'] ?? 0));
        $activeIngredients = Inventory::ingredients('', true);
        $ingredientFormValues = $_SESSION['ingredient_modal_values'] ?? [];
        $ingredientFieldErrors = $_SESSION['ingredient_modal_errors'] ?? [];
        unset($_SESSION['ingredient_modal_values'], $_SESSION['ingredient_modal_errors']);
        $ingredientFieldErrors = is_array($ingredientFieldErrors) ? $ingredientFieldErrors : [];
        $ingredientFormValues = is_array($ingredientFormValues) ? $ingredientFormValues : [];
        $ingredientModalOpen = $editingIngredient !== null
            || $this->queryId('add') === 1
            || $ingredientFormValues !== [];
        $finishedGoods = StockAvailabilityService::finishedGoods();
        $activeRawMaterials = $activeIngredients;
        $rawOutOfStockCount = count(array_filter(
            $activeRawMaterials,
            static fn (array $ingredient): bool => (float) $ingredient['current_quantity'] <= 0
        ));
        $rawLowStockCount = count(array_filter(
            $activeRawMaterials,
            static fn (array $ingredient): bool =>
                (float) $ingredient['current_quantity'] > 0
                && (float) $ingredient['current_quantity'] <= (float) $ingredient['minimum_quantity']
        ));
        $outOfStockCount = $rawOutOfStockCount + $finishedGoods['out_of_stock_count'];
        $lowStockCount = $rawLowStockCount + $finishedGoods['low_stock_count'];
        $historyPage = max(1, $this->queryId('history_page'));
        try {
            $hiddenRestockIds = RestockHistoryVisibilityService::hiddenIds((int) $_SESSION['user_id']);
        } catch (RuntimeException $exception) {
            error_log('Restock history visibility unavailable: ' . $exception->getMessage());
            $hiddenRestockIds = [];
            flash_message('error', 'Hidden restock preferences are unavailable. All ledger entries are shown.');
        }
        $historyCount = Inventory::restockCount($hiddenRestockIds);
        $historyPages = max(1, (int) ceil($historyCount / 100));
        $historyPage = min($historyPage, $historyPages);
        $restockHistory = Inventory::restockHistory(100, ($historyPage - 1) * 100, $hiddenRestockIds);
        require APP_ROOT . '/app/Views/admin/inventory.php';
    }

    public function hideRestockHistory(): void
    {
        $result = [];
        $this->processPost('/admin/inventory#restock-history', static function () use (&$result): void {
            $ids = $_POST['movement_ids'] ?? null;
            if (!is_array($ids)) { throw new InvalidArgumentException('Select restock records first.'); }
            $result = RestockHistoryVisibilityService::hide($ids, (int) $_SESSION['user_id']);
        }, static function () use (&$result): string {
            return $result['hidden'] . ' restock record(s) hidden from history. '
                . $result['skipped'] . ' protected, unavailable or already hidden record(s) skipped. Inventory ledger records are preserved.';
        }, ($_SERVER['HTTP_X_GABOLS_RESTOCK_HISTORY'] ?? '') === '1');
    }

    public function pendingGcashPayments(): void
    {
        RoleMiddleware::requireAccess();
        $this->requireMethod('GET');

        header('Cache-Control: no-store, private');
        render_json(['payments' => CashierPaymentService::awaitingGcashVerification()]);
    }

    public function verifyGcashPayment(): void
    {
        RoleMiddleware::requireAccess();
        $this->requireMethod('POST');
        // Both approve and reject are writes; preserve pending records while disabled.
        if (!CashCheckoutAccess::gcashEnabled()) {
            http_response_code(403);
            exit('GCash payments are not activated.');
        }
        http_response_code(410);
        exit('Legacy GCash verification is disabled. Use merchant QR checkout.');
    }

    public function saveCategory(): void
    {
        $categoryModal = ($_SERVER['HTTP_X_GABOLS_CATEGORY_MODAL'] ?? '') === '1';
        $createdCategoryId = 0;
        $this->processPost('/admin/products', static function () use ($categoryModal, &$createdCategoryId): void {
            $categoryId = self::optionalPostId('category_id') ?? 0;
            Catalog::saveCategory(
                $categoryId,
                self::postString('name'),
                array_key_exists('active', $_POST) ? self::postBoolean('active') : null
            );
            if ($categoryModal) { $createdCategoryId = $categoryId > 0 ? $categoryId : (int)get_db_connection()->lastInsertId(); }
        }, 'Category saved.', $categoryModal, static function () use (&$createdCategoryId): array {
            return ['created_category_id' => $createdCategoryId, 'categories' => Catalog::categories(true), 'category_rows' => Catalog::categoriesWithProductCounts()];
        });
    }

    public function deleteCategory(): void
    {
        $this->processPost('/admin/products', static function (): void {
            Catalog::deleteCategory(self::postId('category_id'));
        }, 'Category deleted.', ($_SERVER['HTTP_X_GABOLS_CATEGORY_MODAL'] ?? '') === '1', static fn (): array => [
            'categories' => Catalog::categories(true), 'category_rows' => Catalog::categoriesWithProductCounts(),
        ]);
    }

    public function saveProduct(): void
    {
        $productModal = ($_SERVER['HTTP_X_GABOLS_PRODUCT_MODAL'] ?? '') === '1';
        $this->processPost('/admin/products', static function (): void {
            $productId = self::optionalPostId('product_id') ?? 0;
            $imageInput = $_FILES['image'] ?? [];
            if (!is_array($imageInput)) {
                throw new InvalidArgumentException('The product image upload is invalid.');
            }
            $imagePath = ProductImageUploadService::store($imageInput);

            try {
                Catalog::saveProduct(
                    $productId,
                    self::optionalPostId('category_id'),
                    self::postString('name'),
                    self::postString('description'),
                    array_key_exists('base_price', $_POST) ? self::postString('base_price') : null,
                    $imagePath
                );
            } catch (Throwable $exception) {
                ProductImageUploadService::removeNewImage($imagePath);
                throw $exception;
            }
        }, 'Product saved.', $productModal);
    }

    public function setProductStatus(): void
    {
        $this->processPost('/admin/products', static function (): void {
            Catalog::setProductActive(
                self::postId('product_id'),
                self::postBoolean('active')
            );
        }, 'Product status updated.');
    }

    public function saveVariant(): void
    {
        $this->processPost('/admin/products', static function (): void {
            Catalog::saveVariant(
                self::optionalPostId('variant_id') ?? 0,
                self::postId('product_id'),
                self::postString('size'),
                self::postString('flavor'),
                self::postString('price')
            );
        }, 'Product variant saved.', ($_SERVER['HTTP_X_GABOLS_VARIANT_TABLE'] ?? '') === '1');
    }

    public function setVariantStatus(): void
    {
        $this->processPost('/admin/products', static function (): void {
            Catalog::setVariantActive(
                self::postId('variant_id'),
                self::postBoolean('active')
            );
        }, 'Product variant status updated.', ($_SERVER['HTTP_X_GABOLS_VARIANT_TABLE'] ?? '') === '1');
    }

    public function saveAddon(): void
    {
        $this->processPost('/admin/addons', static function (): void {
            Catalog::saveAddon(self::optionalPostId('addon_id') ?? 0, $_POST);
        }, 'Add-on saved.');
    }

    public function setAddonStatus(): void
    {
        $this->processPost('/admin/addons', static function (): void {
            Catalog::setAddonActive(
                self::postId('addon_id'),
                self::postBoolean('active')
            );
        }, 'Add-on status updated.');
    }

    public function saveIngredient(): void
    {
        RoleMiddleware::requireAccess();
        $this->requireMethod('POST');
        $ingredientId = 0;
        $ingredientFieldErrors = [];
        unset($_SESSION['ingredient_modal_errors'], $_SESSION['ingredient_modal_values']);
        try {
            $csrfToken = $_POST['csrf_token'] ?? '';
            if (!is_string($csrfToken)) {
                throw new InvalidArgumentException('Invalid security token. Please try again.');
            }
            validate_csrf_token($csrfToken);
            $ingredientId = self::optionalPostId('ingredient_id') ?? 0;
            if ($ingredientId === 0) {
                Inventory::createIngredient($_POST, (int)($_SESSION['user_id'] ?? 0));
            } else {
                $name = self::postString('name');
                $unit = self::postString('unit');
                $initialQuantity = $ingredientId > 0 ? '' : self::postString('current_quantity');
                $minimumQuantity = self::postString('minimum_quantity');
                Inventory::saveIngredient(
                    $ingredientId,
                    $name,
                    $unit,
                    $initialQuantity,
                    $minimumQuantity,
                    (int) ($_SESSION['user_id'] ?? 0),
                    $ingredientId > 0 ? null : self::postString('initial_purchase_cost'),
                    true,
                    $ingredientId > 0 ? self::postString('current_stock_cost') : null,
                    true
                );
            }
            flash_message('success', $ingredientId > 0 ? 'Ingredient updated.' : 'Ingredient added.');
            redirect('/admin/inventory#raw-materials');
        } catch (IngredientInputException $exception) {
            $ingredientFieldErrors = $exception->fieldErrors;
            flash_message('error', $exception->getMessage());
        } catch (InvalidArgumentException $exception) {
            if ($ingredientId === 0 && str_contains($exception->getMessage(), 'An ingredient with this name already exists')) {
                $ingredientFieldErrors['name'] = $exception->getMessage();
            }
            flash_message('error', $exception->getMessage());
        } catch (PDOException $exception) {
            if ($ingredientId === 0 && (int)($exception->errorInfo[1] ?? 0) === 1062) {
                $ingredientFieldErrors['name'] = 'An ingredient with this name already exists. Names are case-insensitive.';
            }
            error_log('Ingredient save failed: ' . $exception->getMessage());
            flash_message(
                'error',
                $exception->getCode() === '23000' && (int)($exception->errorInfo[1] ?? 0) === 1062
                    ? 'An ingredient with this name already exists. Names are case-insensitive.'
                    : 'The ingredient could not be saved. Check the application error log.'
            );
        } catch (RuntimeException $exception) {
            error_log('Ingredient save failed: ' . $exception->getMessage());
            flash_message('error', 'The ingredient could not be saved. Check the application error log.');
        }

        $_SESSION['ingredient_modal_errors'] = $ingredientFieldErrors;
        $_SESSION['ingredient_modal_values'] = [
            'ingredient_id' => $ingredientId,
            'current_stock_cost' => isset($_POST['current_stock_cost']) && is_string($_POST['current_stock_cost']) ? $_POST['current_stock_cost'] : '',
            'initial_purchase_cost' => isset($_POST['initial_purchase_cost']) && is_string($_POST['initial_purchase_cost']) ? $_POST['initial_purchase_cost'] : '',
            'name' => isset($_POST['name']) && is_string($_POST['name']) ? $_POST['name'] : '',
            'unit' => isset($_POST['unit']) && is_string($_POST['unit']) ? $_POST['unit'] : '',
            'current_quantity' => isset($_POST['current_quantity']) && is_string($_POST['current_quantity'])
                ? $_POST['current_quantity']
                : '',
            'minimum_quantity' => isset($_POST['minimum_quantity']) && is_string($_POST['minimum_quantity'])
                ? $_POST['minimum_quantity']
                : '',
        ];
        redirect($ingredientId > 0
            ? '/admin/inventory?ingredient=' . $ingredientId . '&edit=1#raw-materials'
            : '/admin/inventory?add=1#raw-materials'
        );
    }

    public function setIngredientStatus(): void
    {
        $this->processPost('/admin/inventory', static function (): void {
            Inventory::setIngredientActive(
                self::postId('ingredient_id'),
                self::postBoolean('active')
            );
        }, 'Ingredient status updated.');
    }

    public function restock(): void
    {
        $this->processPost('/admin/inventory', static function (): void {
            Inventory::restock(
                self::postId('ingredient_id'),
                self::postString('quantity'),
                (int) ($_SESSION['user_id'] ?? 0),
                self::postString('notes'),
                self::postString('purchase_cost'),
                true,
                self::postString('restock_request_token'),
                RestockRequestService::sessionSecret()
            );
        }, 'Restock transaction recorded.', ($_SERVER['HTTP_X_GABOLS_RESTOCK_MODAL'] ?? '') === '1');
    }

    public function setIngredientCost(): void
    {
        $this->processPost('/admin/inventory#raw-materials', static function (): void {
            IngredientCostService::setCurrentStockCost(
                self::postId('ingredient_id'), (int)($_SESSION['user_id'] ?? 0),
                self::postString('stock_value'), true
            );
        }, 'Current stock cost saved. Stock quantity and historical sales are unchanged.');
    }

    public function saveRecipe(): void
    {
        $recipeComplete = false;
        $this->processPost('/admin/inventory', static function () use (&$recipeComplete): void {
            $ingredientQuantities = $_POST['ingredient_quantities'] ?? [];
            if (!is_array($ingredientQuantities)) {
                throw new InvalidArgumentException('Recipe ingredient quantities are invalid.');
            }
            $recipeComplete = self::postBoolean('recipe_complete');
            Inventory::saveRecipe(
                self::postId('variant_id'),
                $ingredientQuantities,
                $recipeComplete
            );
        }, static function () use (&$recipeComplete): string {
            return $recipeComplete
                ? 'Recipe saved and marked complete. Finished Goods availability is based on current ingredient stock.'
                : 'Recipe saved as incomplete. Select “Mark recipe complete” after adding all required ingredients.';
        });
    }

    private function processPost(string $redirectPath, callable $action, string|\Closure $successMessage, bool $modalResponse = false, ?\Closure $responseData = null): void
    {
        RoleMiddleware::requireAccess();
        $this->requireMethod('POST');

        try {
            $csrfToken = $_POST['csrf_token'] ?? '';
            if (!is_string($csrfToken)) {
                throw new InvalidArgumentException('Invalid security token. Please try again.');
            }
            validate_csrf_token($csrfToken);
            $action();
            flash_message(
                'success',
                $successMessage instanceof \Closure ? $successMessage() : $successMessage
            );
        } catch (InvalidArgumentException $exception) {
            flash_message('error', $exception->getMessage());
        } catch (PDOException $exception) {
            error_log('Phase 2 management request failed: ' . $exception->getMessage());
            if ($exception->getCode() === '23000') {
                flash_message('error', 'The change conflicts with an existing record. Check names and variant combinations.');
            } else {
                flash_message('error', 'The change could not be saved. Check the application error log.');
            }
        } catch (RuntimeException $exception) {
            error_log('Phase 2 management request failed: ' . $exception->getMessage());
            flash_message('error', 'The change could not be completed. Check the application error log.');
        }

        if ($modalResponse) {
            // Presentation transport only: the same authorization, CSRF, validation,
            // upload cleanup and save action above serve the existing native form too.
            $notice = $_SESSION['flash_message'];
            unset($_SESSION['flash_message']);
            $ok = $notice['type'] === 'success';
            $message = $notice['text'];
            $field = match (true) {
                str_contains($message, 'Product names') => 'name',
                str_contains($message, 'product with this name') => 'name',
                str_contains($message, 'Category names') => 'name',
                str_contains($message, 'category with this name') => 'name',
                str_contains($message, 'selected status') => 'active',
                str_contains($message, 'descriptions') => 'description',
                str_contains($message, 'Selling price'), str_contains($message, 'Price not configured') => 'base_price',
                str_contains($message, 'category') => 'category_id',
                str_contains(strtolower($message), 'image'), str_contains($message, 'Upload a JPG') => 'image',
                default => 'form',
            };
            header('Cache-Control: no-store, private');
            $payload = ['ok' => $ok, 'message' => $message, 'errors' => $ok ? [] : [$field => $message]];
            if ($ok && $responseData !== null) { $payload += $responseData(); }
            render_json($payload, $ok ? 200 : 422);
        }
        redirect($redirectPath);
    }

    private function requireMethod(string $method): void
    {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== $method) {
            http_response_code(405);
            header('Allow: ' . $method);
            echo 'Method not allowed.';
            exit;
        }
    }

    private function queryId(string $name): int
    {
        $value = filter_var($_GET[$name] ?? 0, FILTER_VALIDATE_INT);

        return $value !== false && $value > 0 ? $value : 0;
    }

    private static function postId(string $name): int
    {
        $value = filter_var($_POST[$name] ?? 0, FILTER_VALIDATE_INT);
        if ($value === false || $value < 1) {
            throw new InvalidArgumentException('A required record selection is invalid.');
        }

        return $value;
    }

    private static function optionalPostId(string $name): ?int
    {
        $input = $_POST[$name] ?? '';
        if (!is_string($input) && !is_int($input)) {
            throw new InvalidArgumentException('A selected record identifier is invalid.');
        }
        $value = trim((string) $input);
        if ($value === '') {
            return null;
        }

        $id = filter_var($value, FILTER_VALIDATE_INT);
        if ($id === false || $id < 0) {
            throw new InvalidArgumentException('A selected record identifier is invalid.');
        }

        return $id;
    }

    private static function postString(string $name): string
    {
        $value = $_POST[$name] ?? '';
        if (!is_string($value)) {
            throw new InvalidArgumentException('A form value is invalid.');
        }

        return $value;
    }

    private static function postBoolean(string $name): bool
    {
        $input = $_POST[$name] ?? null;
        if (!is_string($input) && !is_int($input)) {
            throw new InvalidArgumentException('The selected status is invalid.');
        }
        $value = filter_var($input, FILTER_VALIDATE_INT);
        if ($value !== 0 && $value !== 1) {
            throw new InvalidArgumentException('The selected status is invalid.');
        }

        return (bool) $value;
    }
}
