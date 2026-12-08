<?php

declare(strict_types=1);
require_once __DIR__ . '/TaxService.php';
require_once __DIR__ . '/ProductPrice.php';
require_once __DIR__ . '/PendingOrderIntegrity.php';
require_once __DIR__ . '/CartRowLocks.php';
require_once __DIR__ . '/TransactionRetry.php';
require_once __DIR__ . '/PaidOrderArchiveService.php';

class CashierOrderService
{
    private const MAX_LINES = 50;
    private const MAX_LINE_QUANTITY = 99;
    private const MAX_ORDER_CENTS = 999999999999;

    /** The controller supplies the authenticated user ID; request fields never choose this role. */
    public static function operatorRole(PDO $pdo, int $operatorId): string
    {
        return UserAccess::workspace(UserAccess::requirePermission($operatorId, ['pos','orders','dashboard']));
    }

    public static function catalog(): array
    {
        $pdo = get_db_connection();
        $variants = $pdo->query(
            'SELECT v.id AS variant_id, v.product_id, v.size, v.flavor, v.price,
                    p.name AS product_name, p.description, p.image_path, p.category_id,
                    c.name AS category_name
             FROM product_variants v
             INNER JOIN products p ON p.id = v.product_id
             LEFT JOIN categories c ON c.id = p.category_id
             WHERE v.is_active = 1 AND p.is_active = 1
             ORDER BY p.name, v.size, v.flavor, v.id'
        )->fetchAll();

        $addonQuery = $pdo->prepare(
            'SELECT DISTINCT a.id, a.name, a.price
             FROM addons a
             WHERE a.is_active = 1
               AND (
                   EXISTS (SELECT 1 FROM addon_products ap
                           WHERE ap.addon_id = a.id AND ap.product_id = :product_id)
                   OR (:category_id_check IS NOT NULL AND EXISTS (
                       SELECT 1 FROM addon_categories ac
                       WHERE ac.addon_id = a.id AND ac.category_id = :category_id_match
                   ))
               )
             ORDER BY a.name, a.id'
        );

        $addonRequirements = StockAvailabilityService::cartAddonRequirements();
        foreach ($variants as &$variant) {
            $availability = StockAvailabilityService::forVariant((int) $variant['variant_id']);
            $variant['cart_requirements'] = $availability['requirements'];
            $variant['available_servings'] = $availability['available_servings'];
            $variant['recipe_configured'] = $availability['configured'];
            $variant['price_configured'] = ProductPrice::isPositive((string)$variant['price']);
            $variant['orderable'] = $availability['available'] && $variant['price_configured'];
            $variant['variant_label'] = self::variantLabel(
                (string) $variant['size'],
                (string) $variant['flavor']
            );
            $addonQuery->execute([
                'product_id' => $variant['product_id'],
                'category_id_check' => $variant['category_id'],
                'category_id_match' => $variant['category_id'],
            ]);
            $variant['addons'] = $addonQuery->fetchAll();
            foreach ($variant['addons'] as &$addon) {
                $addon['cart_requirements'] = $addonRequirements[(int) $addon['id']] ?? [];
            }
            unset($addon);
        }
        unset($variant);

        return $variants;
    }

    public static function savePendingOrder(int $cashierId, array $items, ?string $requestToken = null, ?int $orderId = null, ?array $editActions = null): array
    {
        return TransactionRetry::run(get_db_connection(), static fn() => self::savePendingOrderAttempt($cashierId, $items, $requestToken, $orderId, $editActions));
    }

    private static function savePendingOrderAttempt(
        int $cashierId,
        array $items,
        ?string $requestToken = null,
        ?int $orderId = null,
        ?array $editActions = null
    ): array {
        if ($cashierId < 1) {
            throw new InvalidArgumentException('A signed-in cashier account is required.');
        }
        $items = self::normalizeItems($items);
        if ($orderId === null && (!is_string($requestToken) || !preg_match('/^[a-f0-9]{64}$/D', $requestToken))) {
            throw new InvalidArgumentException('The order submission token is invalid. Reload the POS and try again.');
        }
        if ($orderId !== null && $orderId < 1) {
            throw new InvalidArgumentException('The selected order is invalid.');
        }

        $creatingOrder = $orderId === null;
        $pdo = get_db_connection();
        $pdo->beginTransaction();
        try {
            $isAdmin = self::operatorRole($pdo, $cashierId) === 'admin';
            if ($orderId === null) {
                $existingRequest = self::findRequestOrder($pdo, (string) $requestToken);
                if ($existingRequest !== null) {
                    if ((int) $existingRequest['cashier_id'] !== $cashierId) {
                        throw new InvalidArgumentException('This order submission token has already been used.');
                    }
                    $pdo->commit();
                    return self::orderForCashier((int) $existingRequest['id'], $cashierId);
                }
            } else {
                $existingOrder = $pdo->prepare(
                    'SELECT id, status, tax_rate FROM cashier_orders
                     WHERE id = :id AND (cashier_id = :cashier_id OR :is_admin = 1) FOR UPDATE'
                );
                $existingOrder->execute(['id' => $orderId, 'cashier_id' => $cashierId, 'is_admin' => (int)$isAdmin]);
                $order = $existingOrder->fetch();
                if (!$order || $order['status'] !== 'Pending') {
                    throw new InvalidArgumentException('Only accessible pending orders can be edited.');
                }
                $paymentCheck = $pdo->prepare(
                    'SELECT 1 FROM cashier_payments WHERE active_order_id = :order_id LIMIT 1'
                );
                $paymentCheck->execute(['order_id' => $orderId]);
                if ($paymentCheck->fetchColumn()) {
                    throw new InvalidArgumentException(
                        'This order cannot be edited while a payment is awaiting verification.'
                    );
                }
            }

            $savedOrder = $creatingOrder ? null : self::orderForCashier($orderId, $cashierId, true, $items);
            $editPlan = $savedOrder === null ? null : PendingOrderIntegrity::editPlan($savedOrder, $items, $editActions);
            CartRowLocks::acquire($pdo, $items);
            $pricedItems = self::pricedItems($pdo, $items);
            StockAvailabilityService::validateOrderItems($items, $pdo);
            if ($editPlan !== null) { $pricedItems = PendingOrderIntegrity::retainLineIds($pricedItems, $editPlan); }
            $subtotalCents = 0;
            foreach ($pricedItems as &$item) {
                ProductPrice::requirePositive(self::formatCents($item['unit_price_cents']));
                $lineCents = ($item['unit_price_cents'] + $item['addon_price_cents']) * $item['quantity'];
                if ($lineCents > self::MAX_ORDER_CENTS - $subtotalCents) {
                    throw new InvalidArgumentException('The order total exceeds the supported amount.');
                }
                $item['line_total_cents'] = $lineCents;
                $subtotalCents += $lineCents;
            }
            unset($item);
            $taxRate = $creatingOrder ? TaxService::currentRate() : TaxService::savedRate($order);
            $taxCents = self::taxCents($subtotalCents, $taxRate);
            if ($subtotalCents > self::MAX_ORDER_CENTS - $taxCents) {
                throw new InvalidArgumentException('The order total exceeds the supported amount.');
            }
            $totalCents = $subtotalCents + $taxCents;

            if ($orderId === null) {
                $reference = 'POS-' . date('YmdHis') . '-' . strtoupper(bin2hex(random_bytes(5)));
                $insertOrder = $pdo->prepare(
                    'INSERT INTO cashier_orders (order_reference, cashier_id, status, subtotal, tax_rate, tax_amount, total)
                     VALUES (:reference, :cashier_id, \'Pending\', :subtotal, :tax_rate, :tax_amount, :total)'
                );
                $insertOrder->execute([
                    'reference' => $reference,
                    'cashier_id' => $cashierId,
                    'subtotal' => self::formatCents($subtotalCents),
                    'tax_rate' => $taxRate,
                    'tax_amount' => self::formatCents($taxCents),
                    'total' => self::formatCents($totalCents),
                ]);
                $orderId = (int) $pdo->lastInsertId();
            } else {
                $updateOrder = $pdo->prepare(
                    'UPDATE cashier_orders SET subtotal = :subtotal, tax_rate = :tax_rate, tax_amount = :tax_amount, total = :total
                     WHERE id = :id AND (cashier_id = :cashier_id OR :is_admin = 1) AND status = \'Pending\''
                );
                $updateOrder->execute([
                    'subtotal' => self::formatCents($subtotalCents),
                    'tax_rate' => $taxRate,
                    'tax_amount' => self::formatCents($taxCents),
                    'total' => self::formatCents($totalCents),
                    'id' => $orderId,
                    'cashier_id' => $cashierId,
                    'is_admin' => (int)$isAdmin,
                ]);

            }

            if ($creatingOrder) { self::insertOrderItems($pdo, $orderId, $pricedItems); }
            else { self::updatePendingItems($pdo, $orderId, $pricedItems, $savedOrder); }
            if ($creatingOrder) {
                $request = $pdo->prepare(
                    'INSERT INTO cashier_order_requests (request_token, order_id) VALUES (:token, :order_id)'
                );
                $request->execute(['token' => $requestToken, 'order_id' => $orderId]);
            }
            $pdo->commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($creatingOrder && $requestToken !== null) {
                $existingRequest = self::findRequestOrder($pdo, $requestToken);
                if ($existingRequest !== null && (int) $existingRequest['cashier_id'] === $cashierId) {
                    return self::orderForCashier((int) $existingRequest['id'], $cashierId);
                }
            }
            throw $exception;
        }

        return self::orderForCashier($orderId, $cashierId);
    }

    public static function pageFilters(array $input): array
    {
        $filters = ['q' => '', 'list' => 'pending', 'history_view' => 'active', 'page' => 1, 'page_size' => 25];
        foreach (array_keys($filters) as $key) {
            if (!array_key_exists($key, $input)) { continue; }
            if (!is_string($input[$key])) { throw new InvalidArgumentException('Invalid order-list filter.'); }
            $value = trim($input[$key]);
            if ($key === 'page' || $key === 'page_size') {
                if (!ctype_digit($value) || strlen($value) > 7 || (int)$value < 1 || (int)$value > 1000000) {
                    throw new InvalidArgumentException('Choose a valid order-list page and page size.');
                }
                $filters[$key] = (int)$value;
            } else { $filters[$key] = $value; }
        }
        if (!in_array($filters['page_size'], [25, 50], true)) { throw new InvalidArgumentException('Choose 25 or 50 orders per page.'); }
        if (!in_array($filters['list'], ['pending', 'history', 'cancelled'], true)) { throw new InvalidArgumentException('Choose Pending Orders, your order history or Cancelled Orders.'); }
        if (!in_array($filters['history_view'], ['active', 'archived'], true)) { throw new InvalidArgumentException('Choose Active or Archived order history.'); }
        if ($filters['list'] !== 'history') { $filters['history_view'] = 'active'; }
        if (mb_strlen($filters['q']) > 100) { throw new InvalidArgumentException('Search must be 100 characters or fewer.'); }
        return $filters;
    }

    /** Full matching count, bounded headers and batched current-price projection only for visible pending lines. */
    public static function orders(int $cashierId, array $input = []): array
    {
        $pdo = get_db_connection();
        $isAdmin = self::operatorRole($pdo, $cashierId) === 'admin';
        $filters = self::pageFilters($input);
        if ($filters['list'] === 'history') {
            // Reuse bounded server-side retention before counting/paginating either history view.
            PaidOrderArchiveService::runDue($pdo, $cashierId, $isAdmin ? 'admin' : 'cashier', true);
        }
        $parameters = [];
        $where = [match ($filters['list']) {
            'pending' => "o.status = 'Pending'",
            'cancelled' => "o.status = 'Cancelled'",
            'history' => "o.status = 'Paid'",
        }];
        if ($filters['list'] === 'history') {
            $where[] = 'o.is_archived = ' . ($filters['history_view'] === 'archived' ? '1' : '0');
        }
        if (!$isAdmin || $filters['list'] === 'history') {
            $where[] = 'o.cashier_id = :cashier_id'; $parameters['cashier_id'] = $cashierId;
        }
        if ($filters['q'] !== '') {
            $parameters['reference'] = '%' . strtr($filters['q'], ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
            $parameters['created'] = $parameters['reference'];
            // Match the same connection-local Created string displayed in the table.
            $where[] = "(o.order_reference LIKE :reference ESCAPE '!' OR CAST(o.created_at AS CHAR) LIKE :created ESCAPE '!')";
        }
        $from = ' FROM cashier_orders o INNER JOIN users u ON u.id = o.cashier_id WHERE ' . implode(' AND ', $where);
        $count = $pdo->prepare('SELECT COUNT(*)' . $from); $count->execute($parameters); $total = (int)$count->fetchColumn();
        $pages = max(1, (int)ceil($total / $filters['page_size'])); $page = min($filters['page'], $pages);
        // Bound ordered headers before creator enrichment; a tiny users table must not trigger a historical BNL/filesort.
        $headers = self::orderHeaderColumns() . ', o.is_archived, o.archived_at FROM cashier_orders o WHERE ' . implode(' AND ', $where)
            . ' ORDER BY o.created_at DESC, o.id DESC LIMIT :limit OFFSET :offset';
        $query = $pdo->prepare(self::orderColumns() . ', o.is_archived, o.archived_at FROM (' . $headers . ') o
            INNER JOIN users u ON u.id = o.cashier_id ORDER BY o.created_at DESC, o.id DESC');
        foreach ($parameters as $key => $value) { $query->bindValue($key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR); }
        $query->bindValue('limit', $filters['page_size'], PDO::PARAM_INT);
        $query->bindValue('offset', ($page - 1) * $filters['page_size'], PDO::PARAM_INT); $query->execute();
        return ['orders' => self::hydrateVisible($query->fetchAll()), 'total' => $total, 'page' => $page,
            'pages' => $pages, 'page_size' => $filters['page_size'], 'filters' => $filters];
    }

    /** A dashboard card intentionally shows only the authenticated operator's five newest orders. */
    public static function recentOrders(int $cashierId): array
    {
        $pdo = get_db_connection(); self::operatorRole($pdo, $cashierId);
        $query = $pdo->prepare(self::orderColumns() . ' FROM cashier_orders o INNER JOIN users u ON u.id = o.cashier_id
            WHERE o.cashier_id = ? ORDER BY o.created_at DESC, o.id DESC LIMIT 5');
        $query->execute([$cashierId]); return self::hydrateVisible($query->fetchAll());
    }

    private static function orderHeaderColumns(): string
    {
        return 'SELECT o.id, o.order_reference, o.cashier_id, o.status, o.subtotal, o.tax_rate, o.tax_amount, o.total,
            o.created_at, o.updated_at';
    }

    private static function orderColumns(): string
    {
        return self::orderHeaderColumns() . ', u.full_name AS creator_name, u.role AS creator_role';
    }

    private static function hydrateVisible(array $rows, bool $pendingOnly = true): array
    {
        $targets = array_values(array_filter($rows, static fn($r) => !$pendingOnly || $r['status'] === 'Pending'));
        if (!$targets) { return $rows; }
        $pdo = get_db_connection(); $ids = array_column($targets, 'id');
        $items = $pdo->prepare('SELECT id, order_id, variant_id, product_name_snapshot, product_image_snapshot,
            size_snapshot, flavor_snapshot, unit_price_snapshot, quantity, line_total FROM cashier_order_items
            WHERE order_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY order_id, id');
        $items->execute($ids); $items = $items->fetchAll(); $extras = [];
        foreach (array_chunk(array_column($items, 'id'), 500) as $chunk) {
            $query = $pdo->prepare('SELECT order_item_id, addon_id, addon_name_snapshot, unit_price_snapshot
                FROM cashier_order_item_addons WHERE order_item_id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')
                ORDER BY order_item_id, addon_name_snapshot, addon_id');
            $query->execute($chunk);
            foreach ($query->fetchAll() as $extra) { $id = (int)$extra['order_item_id']; unset($extra['order_item_id']); $extras[$id][] = $extra; }
        }
        $byOrder = [];
        foreach ($items as $item) { $id = (int)$item['order_id']; unset($item['order_id']); $item['addons'] = $extras[(int)$item['id']] ?? []; $byOrder[$id][] = $item; }
        foreach ($targets as &$order) { $order['items'] = $byOrder[(int)$order['id']] ?? []; } unset($order);
        $catalog = PendingOrderIntegrity::catalogForOrders(array_values(array_filter($targets, static fn($r) => $r['status'] === 'Pending')));
        $projected = [];
        foreach ($targets as $order) { $projected[(int)$order['id']] = PendingOrderIntegrity::currentOrder($order, false, $catalog); }
        foreach ($rows as &$row) { if (isset($projected[(int)$row['id']])) { $row = $projected[(int)$row['id']]; } } unset($row);
        return $rows;
    }

    public static function pendingCount(int $cashierId): int
    {
        if ($cashierId < 1) {
            throw new InvalidArgumentException('A signed-in cashier account is required.');
        }
        $pdo = get_db_connection();
        $isAdmin = self::operatorRole($pdo, $cashierId) === 'admin';
        $stmt = $pdo->prepare(
            "SELECT COUNT(*) FROM cashier_orders
             WHERE status = 'Pending'" . ($isAdmin ? '' : ' AND cashier_id = :cashier_id')
        );
        $stmt->execute($isAdmin ? [] : ['cashier_id' => $cashierId]);

        return (int) $stmt->fetchColumn();
    }

    public static function cancelledCount(int $operatorId): int
    {
        $pdo = get_db_connection();
        $isAdmin = self::operatorRole($pdo, $operatorId) === 'admin';
        $query = $pdo->prepare("SELECT COUNT(*) FROM cashier_orders WHERE status = 'Cancelled'" . ($isAdmin ? '' : ' AND cashier_id = ?'));
        $query->execute($isAdmin ? [] : [$operatorId]);
        return (int)$query->fetchColumn();
    }

    public static function orderForCashier(int $orderId, int $cashierId, bool $forUpdate = false, array $additionalItems = []): array
    {
        $pdo = get_db_connection();
        if ($forUpdate && !$pdo->inTransaction()) { throw new LogicException('A locked pending review requires a transaction.'); }
        $isAdmin = self::operatorRole($pdo, $cashierId) === 'admin';
        // A locked review locks the order, not the display-only creator row.
        $sql = $forUpdate
            ? 'SELECT o.id, o.order_reference, o.cashier_id, o.status, o.subtotal, o.tax_rate, o.tax_amount, o.total,
                      o.created_at, o.updated_at FROM cashier_orders o
               WHERE o.id = :id AND (o.cashier_id = :cashier_id OR :is_admin = 1) LIMIT 1 FOR UPDATE'
            : 'SELECT o.id, o.order_reference, o.cashier_id, o.status, o.subtotal, o.tax_rate, o.tax_amount, o.total,
                      o.created_at, o.updated_at, u.full_name AS creator_name, u.role AS creator_role
               FROM cashier_orders o INNER JOIN users u ON u.id = o.cashier_id
               WHERE o.id = :id AND (o.cashier_id = :cashier_id OR :is_admin = 1) LIMIT 1';
        $stmt = $pdo->prepare($sql);
        $stmt->execute(['id' => $orderId, 'cashier_id' => $cashierId, 'is_admin' => (int)$isAdmin]);
        $order = $stmt->fetch();
        if (!$order) {
            throw new InvalidArgumentException('The selected order was not found.');
        }

        if (!$forUpdate) { return self::hydrateVisible([$order], false)[0]; }
        $creator = $pdo->prepare('SELECT full_name AS creator_name, role AS creator_role FROM users WHERE id=?');
        $creator->execute([$order['cashier_id']]);
        $order += $creator->fetch() ?: []; 

        $order['items'] = self::lockedOrderItems($pdo, $orderId, $additionalItems);
        return PendingOrderIntegrity::currentOrder($order, true);
    }

    /** Parent order must already be locked by the caller. */
    public static function lockedOrderItems(PDO $pdo, int $orderId, array $additionalItems = []): array
    {
        if (!$pdo->inTransaction()) { throw new LogicException('Order component locks require a transaction.'); }
        $items = $pdo->prepare(
            'SELECT id, variant_id, product_name_snapshot, product_image_snapshot,
                    size_snapshot, flavor_snapshot, unit_price_snapshot, quantity, line_total
             FROM cashier_order_items
             WHERE order_id = :order_id
             ORDER BY id'
        );
        $items->execute(['order_id' => $orderId]);
        $rows = $items->fetchAll();
        $addons = $pdo->prepare(
            'SELECT addon_id, addon_name_snapshot, unit_price_snapshot
             FROM cashier_order_item_addons
             WHERE order_item_id = :item_id
             ORDER BY addon_name_snapshot'
        );
        foreach ($rows as &$item) {
            $addons->execute(['item_id' => $item['id']]);
            $item['addons'] = $addons->fetchAll();
        }
        unset($item);

        CartRowLocks::acquire($pdo, [...$rows, ...$additionalItems]);
        // The parent lock serializes edits. Discover the catalog before taking child-range
        // locks, then use a current locking read and reject any stale discovery snapshot.
        $selection = static fn(array $rows): array => array_map(static fn(array $item): array => [
            (int)$item['id'], (int)$item['variant_id'],
            array_map('intval', array_column($item['addons'], 'addon_id')),
        ], $rows);
        $discovered = $selection($rows);
        $currentItems = $pdo->prepare($items->queryString . ' FOR UPDATE');
        $currentItems->execute(['order_id' => $orderId]);
        $rows = $currentItems->fetchAll();
        $currentAddons = $pdo->prepare($addons->queryString . ' FOR UPDATE');
        foreach ($rows as &$item) {
            $currentAddons->execute(['item_id' => $item['id']]);
            $item['addons'] = $currentAddons->fetchAll();
        }
        unset($item);
        if ($selection($rows) !== $discovered) {
            throw new InvalidArgumentException('The order changed during review. Reload the order and try again.');
        }
        return $rows;
    }

    public static function cancelOrder(int $orderId, int $cashierId): void
    {
        TransactionRetry::run(get_db_connection(), static fn() => self::cancelOrderAttempt($orderId, $cashierId));
    }

    private static function cancelOrderAttempt(int $orderId, int $cashierId): void
    {
        if ($orderId < 1 || $cashierId < 1) {
            throw new InvalidArgumentException('The selected order is invalid.');
        }
        $pdo = get_db_connection();
        $pdo->beginTransaction();
        try {
            $isAdmin = self::operatorRole($pdo, $cashierId) === 'admin';
            $select = $pdo->prepare(
                'SELECT status FROM cashier_orders
                 WHERE id = :id AND (cashier_id = :cashier_id OR :is_admin = 1) FOR UPDATE'
            );
            $select->execute(['id' => $orderId, 'cashier_id' => $cashierId, 'is_admin' => (int)$isAdmin]);
            $order = $select->fetch();
            if (!$order) {
                throw new InvalidArgumentException('The selected order was not found.');
            }
            if ($order['status'] === 'Pending') {
                $paymentCheck = $pdo->prepare(
                    'SELECT 1 FROM cashier_payments WHERE active_order_id = :order_id LIMIT 1'
                );
                $paymentCheck->execute(['order_id' => $orderId]);
                if ($paymentCheck->fetchColumn()) {
                    throw new InvalidArgumentException(
                        'This order cannot be cancelled while a payment is awaiting verification.'
                    );
                }
                $cancel = $pdo->prepare(
                    'UPDATE cashier_orders SET status = \'Cancelled\'
                     WHERE id = :id AND (cashier_id = :cashier_id OR :is_admin = 1) AND status = \'Pending\''
                );
                $cancel->execute(['id' => $orderId, 'cashier_id' => $cashierId, 'is_admin' => (int)$isAdmin]);
            }
            $pdo->commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    /** Verify order arithmetic and fingerprint projected draft prices or committed paid snapshots. */
    public static function paymentFingerprint(array $order): string
    {
        $cents = static function (string $amount): int {
            if (!preg_match('/^\d{1,10}\.\d{2}$/D', $amount)) {
                throw new InvalidArgumentException('A saved order amount is invalid. Review the order before payment.');
            }
            [$whole, $fraction] = explode('.', $amount, 2);
            return ((int)$whole * 100) + (int)$fraction;
        };
        $sum = 0;
        if (empty($order['items'])) { throw new InvalidArgumentException('The saved order is empty.'); }
        foreach ($order['items'] as $item) {
            $unit = $cents((string) $item['unit_price_snapshot']);
            foreach ($item['addons'] as $addon) { $unit += $cents((string) $addon['unit_price_snapshot']); }
            $quantity = (int) $item['quantity'];
            if ($quantity < 1 || $quantity > self::MAX_LINE_QUANTITY || $unit > intdiv(self::MAX_ORDER_CENTS, $quantity)) {
                throw new InvalidArgumentException('The saved order quantities are invalid.');
            }
            $line = $unit * $quantity;
            if ($line !== $cents((string) $item['line_total']) || $sum > self::MAX_ORDER_CENTS - $line) {
                throw new InvalidArgumentException('The saved order totals are inconsistent. Review the order before payment.');
            }
            $sum += $line;
        }
        $tax = $cents((string) $order['tax_amount']);
        $rate = TaxService::savedRate($order);
        if (($tax !== self::taxCents($sum, $rate))
            || $sum + $tax !== $cents((string) $order['total'])
            || $sum !== $cents((string) $order['subtotal'])) {
            throw new InvalidArgumentException('The saved order totals are inconsistent. Review the order before payment.');
        }
        return hash('sha256', json_encode([$order['id'], $order['cashier_id'], $order['subtotal'], $rate, $order['tax_amount'], $order['total'], $order['items']], JSON_THROW_ON_ERROR));
    }

    /** Added tax, rounded once to the nearest centavo (half up). */
    public static function taxCents(int $subtotalCents, ?string $rate = null): int
    {
        return TaxService::taxCents($subtotalCents, $rate ?? TaxService::currentRate());
    }

    private static function normalizeItems(array $items): array
    {
        if ($items === [] || count($items) > self::MAX_LINES || !array_is_list($items)) {
            throw new InvalidArgumentException('An order must contain between 1 and ' . self::MAX_LINES . ' product lines.');
        }
        $normalized = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                throw new InvalidArgumentException('An order line is invalid.');
            }
            $variantId = filter_var($item['variant_id'] ?? null, FILTER_VALIDATE_INT);
            $quantity = filter_var($item['quantity'] ?? null, FILTER_VALIDATE_INT);
            if ($variantId === false || $variantId < 1 || $quantity === false
                || $quantity < 1 || $quantity > self::MAX_LINE_QUANTITY
            ) {
                throw new InvalidArgumentException('A product or quantity in the order is invalid.');
            }
            $addonIds = $item['addon_ids'] ?? [];
            if (!is_array($addonIds) || !array_is_list($addonIds) || count($addonIds) > 25) {
                throw new InvalidArgumentException('Selected add-ons are invalid.');
            }
            $seen = [];
            foreach ($addonIds as $addonId) {
                $parsed = filter_var($addonId, FILTER_VALIDATE_INT);
                if ($parsed === false || $parsed < 1 || isset($seen[$parsed])) {
                    throw new InvalidArgumentException('A selected add-on is invalid or duplicated.');
                }
                $seen[$parsed] = (int) $parsed;
            }
            $savedItemId = $item['saved_item_id'] ?? null;
            if ($savedItemId !== null && (!is_int($savedItemId) && !is_string($savedItemId) || filter_var($savedItemId, FILTER_VALIDATE_INT) === false || (int)$savedItemId < 1)) {
                throw new InvalidArgumentException('The saved item identifier is invalid.');
            }
            $normalized[] = [
                'variant_id' => (int) $variantId,
                'quantity' => (int) $quantity,
                'addon_ids' => array_values($seen),
                ...($savedItemId !== null ? ['saved_item_id'=>(int)$savedItemId] : []),
            ];
        }

        return $normalized;
    }

    private static function pricedItems(PDO $pdo, array $items): array
    {
        $variantQuery = $pdo->prepare(
            'SELECT v.id, v.product_id, v.size, v.flavor, v.price,
                    p.name AS product_name, p.image_path, p.category_id
             FROM product_variants v
             INNER JOIN products p ON p.id = v.product_id
             WHERE v.id = :id AND v.is_active = 1 AND p.is_active = 1 FOR UPDATE'
        );
        $addonQuery = $pdo->prepare(
            'SELECT a.id, a.name, a.price
             FROM addons a
             WHERE a.id = :addon_id AND a.is_active = 1
               AND (
                   EXISTS (SELECT 1 FROM addon_products ap
                           WHERE ap.addon_id = a.id AND ap.product_id = :product_id)
                   OR (:category_id_check IS NOT NULL AND EXISTS (
                       SELECT 1 FROM addon_categories ac
                       WHERE ac.addon_id = a.id AND ac.category_id = :category_id_match
                   ))
               ) FOR UPDATE'
        );
        $pricedItems = [];
        foreach ($items as $item) {
            $variantQuery->execute(['id' => $item['variant_id']]);
            $variant = $variantQuery->fetch();
            if (!$variant) {
                throw new InvalidArgumentException('A selected product variant is no longer available.');
            }
            ProductPrice::requirePositive((string)$variant['price']);
            $selectedAddons = [];
            $addonPriceCents = 0;
            foreach ($item['addon_ids'] as $addonId) {
                $addonQuery->execute([
                    'addon_id' => $addonId,
                    'product_id' => $variant['product_id'],
                    'category_id_check' => $variant['category_id'],
                    'category_id_match' => $variant['category_id'],
                ]);
                $addon = $addonQuery->fetch();
                if (!$addon) {
                    throw new InvalidArgumentException('A selected add-on is no longer available for its product.');
                }
                $addon['price_cents'] = self::moneyToCents((string) $addon['price']);
                $addonPriceCents += $addon['price_cents'];
                $selectedAddons[] = $addon;
            }
            $pricedItems[] = [
                'variant_id' => (int) $variant['id'],
                'product_name' => (string) $variant['product_name'],
                'image_path' => $variant['image_path'] !== null ? (string) $variant['image_path'] : null,
                'size' => (string) $variant['size'],
                'flavor' => (string) $variant['flavor'],
                'unit_price_cents' => self::moneyToCents((string) $variant['price']),
                'addon_price_cents' => $addonPriceCents,
                'quantity' => $item['quantity'],
                'addons' => $selectedAddons,
            ];
        }

        return $pricedItems;
    }

    private static function insertOrderItems(PDO $pdo, int $orderId, array $items): void
    {
        $insertItem = $pdo->prepare(
            'INSERT INTO cashier_order_items
                (order_id, variant_id, product_name_snapshot, product_image_snapshot,
                 size_snapshot, flavor_snapshot, unit_price_snapshot, quantity, line_total)
             VALUES
                (:order_id, :variant_id, :product_name, :image_path,
                 :size, :flavor, :unit_price, :quantity, :line_total)'
        );
        $insertAddon = $pdo->prepare(
            'INSERT INTO cashier_order_item_addons
                (order_item_id, addon_id, addon_name_snapshot, unit_price_snapshot)
             VALUES (:item_id, :addon_id, :addon_name, :unit_price)'
        );
        foreach ($items as $item) {
            $insertItem->execute([
                'order_id' => $orderId,
                'variant_id' => $item['variant_id'],
                'product_name' => $item['product_name'],
                'image_path' => $item['image_path'],
                'size' => $item['size'],
                'flavor' => $item['flavor'],
                'unit_price' => self::formatCents($item['unit_price_cents']),
                'quantity' => $item['quantity'],
                'line_total' => self::formatCents($item['line_total_cents']),
            ]);
            $orderItemId = (int) $pdo->lastInsertId();
            foreach ($item['addons'] as $addon) {
                $insertAddon->execute([
                    'item_id' => $orderItemId,
                    'addon_id' => $addon['id'],
                    'addon_name' => $addon['name'],
                    'unit_price' => self::formatCents($addon['price_cents']),
                ]);
            }
        }
    }

    /** Update draft snapshots from server-priced selections, retaining row identity and creation metadata. */
    private static function updatePendingItems(PDO $pdo, int $orderId, array $items, array $savedOrder): void
    {
        $kept = [];
        foreach ($items as $item) {
            if (!isset($item['_saved_id'])) { self::insertOrderItems($pdo, $orderId, [$item]); continue; }
            $id = $item['_saved_id']; $kept[$id] = true;
            $pdo->prepare('UPDATE cashier_order_items SET product_name_snapshot=?,product_image_snapshot=?,size_snapshot=?,flavor_snapshot=?,unit_price_snapshot=?,quantity=?,line_total=? WHERE id=? AND order_id=?')
                ->execute([$item['product_name'],$item['image_path'],$item['size'],$item['flavor'],self::formatCents($item['unit_price_cents']),$item['quantity'],self::formatCents($item['line_total_cents']),$id,$orderId]);
            $query = $pdo->prepare('SELECT addon_id FROM cashier_order_item_addons WHERE order_item_id=?'); $query->execute([$id]);
            $oldIds = array_map('intval', $query->fetchAll(PDO::FETCH_COLUMN)); $newIds = array_map('intval', array_column($item['addons'], 'id'));
            foreach (array_diff($oldIds, $newIds) as $addonId) {
                $pdo->prepare('DELETE FROM cashier_order_item_addons WHERE order_item_id=? AND addon_id=?')->execute([$id,$addonId]);
            }
            foreach ($item['addons'] as $addon) {
                if (in_array((int)$addon['id'], $oldIds, true)) {
                    $pdo->prepare('UPDATE cashier_order_item_addons SET addon_name_snapshot=?,unit_price_snapshot=? WHERE order_item_id=? AND addon_id=?')
                        ->execute([$addon['name'],self::formatCents($addon['price_cents']),$id,$addon['id']]);
                } else {
                    $pdo->prepare('INSERT INTO cashier_order_item_addons(order_item_id,addon_id,addon_name_snapshot,unit_price_snapshot)VALUES(?,?,?,?)')
                        ->execute([$id,$addon['id'],$addon['name'],self::formatCents($addon['price_cents'])]);
                }
            }
        }
        foreach ($savedOrder['items'] as $old) {
            if (!isset($kept[$old['id']])) { $pdo->prepare('DELETE FROM cashier_order_items WHERE id=? AND order_id=?')->execute([$old['id'],$orderId]); }
        }
    }

    /** Freeze current draft prices in the same transaction as successful payment and inventory deduction. */
    public static function persistPendingPrices(PDO $pdo, array $order): void
    {
        if (!$pdo->inTransaction() || $order['status'] !== 'Pending') { throw new LogicException('Only a locked Pending order can be priced.'); }
        if ($order['has_unavailable_components'] ?? true) { throw new InvalidArgumentException('Resolve unavailable items or add-ons before checkout.'); }
        $pdo->prepare("UPDATE cashier_orders SET subtotal=?,tax_rate=?,tax_amount=?,total=? WHERE id=? AND status='Pending'")
            ->execute([$order['subtotal'],$order['tax_rate'],$order['tax_amount'],$order['total'],$order['id']]);
        foreach ($order['items'] as $item) {
            $pdo->prepare('UPDATE cashier_order_items SET product_name_snapshot=?,product_image_snapshot=?,size_snapshot=?,flavor_snapshot=?,unit_price_snapshot=?,line_total=? WHERE id=? AND order_id=?')
                ->execute([$item['product_name_snapshot'],$item['product_image_snapshot'],$item['size_snapshot'],$item['flavor_snapshot'],$item['unit_price_snapshot'],$item['line_total'],$item['id'],$order['id']]);
            foreach ($item['addons'] as $addon) {
                $pdo->prepare('UPDATE cashier_order_item_addons SET addon_name_snapshot=?,unit_price_snapshot=? WHERE order_item_id=? AND addon_id=?')
                    ->execute([$addon['addon_name_snapshot'],$addon['unit_price_snapshot'],$item['id'],$addon['addon_id']]);
            }
        }
    }

    private static function findRequestOrder(PDO $pdo, string $requestToken): ?array
    {
        $stmt = $pdo->prepare(
            'SELECT o.id, o.cashier_id
             FROM cashier_order_requests r
             INNER JOIN cashier_orders o ON o.id = r.order_id
             WHERE r.request_token = :token
             LIMIT 1'
        );
        $stmt->execute(['token' => $requestToken]);
        $order = $stmt->fetch();

        return $order ?: null;
    }

    private static function variantLabel(string $size, string $flavor): string
    {
        $label = implode(' / ', array_filter([$size, $flavor], static fn (string $value): bool => $value !== ''));

        return $label !== '' ? $label : 'Standard';
    }

    private static function moneyToCents(string $value): int
    {
        if (!preg_match('/^\d{1,8}(?:\.\d{1,2})?$/D', $value)) {
            throw new RuntimeException('A catalog price has an invalid format.');
        }
        [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '');

        return ((int) $whole * 100) + (int) str_pad($fraction, 2, '0');
    }

    private static function formatCents(int $cents): string
    {
        return intdiv($cents, 100) . '.' . str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }
}
