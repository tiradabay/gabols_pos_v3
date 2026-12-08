<?php

declare(strict_types=1);
require_once __DIR__ . '/ProductPrice.php';
require_once __DIR__ . '/PaymentTimestamp.php';
require_once __DIR__ . '/TransactionRetry.php';

class CashierPaymentService
{
    private const MAX_AMOUNT_CENTS = 999999999999;

    public static function payCash(int $orderId, int $cashierId, string $cashReceivedInput, string $requestToken, ?string $expectedOrderFingerprint = null): array
    {
        return TransactionRetry::run(get_db_connection(), static fn() => self::payCashAttempt($orderId, $cashierId, $cashReceivedInput, $requestToken, $expectedOrderFingerprint));
    }

    private static function payCashAttempt(
        int $orderId,
        int $cashierId,
        string $cashReceivedInput,
        string $requestToken,
        ?string $expectedOrderFingerprint = null
    ): array {
        self::assertPositiveId($orderId, 'order');
        self::assertPositiveId($cashierId, 'cashier');
        self::assertRequestToken($requestToken);
        $cashReceived = self::parseAmount($cashReceivedInput);
        $pdo = get_db_connection();
        $operatorRole = self::activeOperatorRole($pdo, $cashierId);
        $existing = self::findPaymentByToken($pdo, $requestToken);
        if ($existing !== null) {
            self::assertRetryMatches($existing, $orderId, $cashierId, 'Cash', $cashReceived, null);
            return self::paymentReceipt((int) $existing['id'], $cashierId, $operatorRole);
        }
        $pdo->beginTransaction();
        try {
            $operatorRole = self::activeOperatorRole($pdo, $cashierId);
            $order = self::lockOrder($pdo, $orderId, $cashierId);
            $savedOrder = CashierOrderService::orderForCashier($orderId, $cashierId, true);
            $existing = self::findPaymentByToken($pdo, $requestToken, true);
            if ($existing !== null) {
                self::assertRetryMatches($existing, $orderId, $cashierId, 'Cash', $cashReceived, null);
                $pdo->commit();
                return self::paymentReceipt((int) $existing['id'], $cashierId, $operatorRole);
            }

            self::assertPendingOrder($order);
            $savedFingerprint = CashierOrderService::paymentFingerprint($savedOrder);
            ProductPrice::assertCheckout($pdo, $savedOrder);
            if ($savedOrder['has_unavailable_components']) {
                throw new InvalidArgumentException('This order contains an unavailable item or add-on. Remove or replace it before checkout.');
            }
            if ($expectedOrderFingerprint !== null && !hash_equals(
                $savedFingerprint,
                $expectedOrderFingerprint
            )) {
                throw new InvalidArgumentException('The order changed after review. Review the saved order again before paying.');
            }
            $order = $savedOrder;
            if (self::hasActivePayment($pdo, $orderId)) {
                throw new InvalidArgumentException('This order already has a payment awaiting verification.');
            }
            $total = self::storedAmount((string) $order['total']);
            if ($cashReceived < $total) {
                throw new InvalidArgumentException('Cash received is less than the order total.');
            }

            CashierOrderService::persistPendingPrices($pdo, $savedOrder);
            $paymentId = self::insertPayment(
                $pdo,
                $order,
                $cashierId,
                'Cash',
                $total,
                $cashReceived,
                null,
                'Successful',
                null,
                $requestToken
            );
            InventoryDeductionService::deductPaidOrder(
                $pdo,
                (string) $order['order_reference'],
                self::orderItems($pdo, $orderId),
                $cashierId
            );
            self::markOrderPaid($pdo, $orderId);
            $pdo->commit();

            return self::paymentReceipt($paymentId, $cashierId, $operatorRole);
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($exception instanceof PDOException && $exception->getCode() === '23000') {
                $existing = self::findPaymentByToken($pdo, $requestToken);
                if ($existing !== null) {
                    self::assertRetryMatches($existing, $orderId, $cashierId, 'Cash', $cashReceived, null);
                    return self::paymentReceipt((int) $existing['id'], $cashierId, $operatorRole);
                }
            }
            throw $exception;
        }
    }

    /** Merchant receipt is manually verified by the authenticated operator; no browser amount is accepted. */
    public static function payVerifiedGcash(int $orderId, int $operatorId, string $referenceInput, string $requestToken, string $expectedFingerprint): array
    {
        return TransactionRetry::run(get_db_connection(), static fn() => self::payVerifiedGcashAttempt($orderId, $operatorId, $referenceInput, $requestToken, $expectedFingerprint));
    }

    private static function payVerifiedGcashAttempt(int $orderId, int $operatorId, string $referenceInput, string $requestToken, string $expectedFingerprint): array
    {
        require_once __DIR__ . '/GCashPaymentService.php';
        GCashPaymentService::ready();
        self::assertPositiveId($orderId, 'order'); self::assertPositiveId($operatorId, 'operator'); self::assertRequestToken($requestToken);
        if (!preg_match('/^[a-f0-9]{64}$/D', $expectedFingerprint)) { throw new InvalidArgumentException('Review the GCash order again.'); }
        $reference = self::normalizeGcashReference($referenceInput);
        $pdo = get_db_connection(); $role = self::activeOperatorRole($pdo, $operatorId);
        $retry = static function(array $existing) use ($orderId,$operatorId,$reference,$role): array {
            self::assertRetryMatches($existing,$orderId,$operatorId,'GCash',null,$reference);
            $receipt=self::paymentReceipt((int)$existing['id'],$operatorId,$role);
            if($receipt['payment_status']!=='Successful'||$receipt['order_status']!=='Paid'){throw new InvalidArgumentException('This is not a completed GCash payment.');}
            return $receipt;
        };
        $existing=self::findPaymentByToken($pdo,$requestToken);if($existing!==null){return $retry($existing);}
        $pdo->beginTransaction();
        try {
            self::activeOperatorRole($pdo,$operatorId); $order=self::lockOrder($pdo,$orderId,$operatorId);
            $order=CashierOrderService::orderForCashier($orderId,$operatorId,true);
            $existing=self::findPaymentByToken($pdo,$requestToken,true);if($existing!==null){$pdo->commit();return $retry($existing);}
            self::assertPendingOrder($order);
            ProductPrice::assertCheckout($pdo,$order);
            if($order['has_unavailable_components']){throw new InvalidArgumentException('Resolve unavailable items or add-ons before payment.');}
            if(!hash_equals(CashierOrderService::paymentFingerprint($order),$expectedFingerprint)){throw new InvalidArgumentException('The payable amount or order changed. Review the current amount before confirming merchant receipt.');}
            if(self::hasActivePayment($pdo,$orderId)){throw new InvalidArgumentException('This order already has a payment awaiting verification.');}
            $amount=self::storedAmount((string)$order['total']);
            CashierOrderService::persistPendingPrices($pdo,$order);
            $id=self::insertPayment($pdo,$order,$operatorId,'GCash',$amount,null,$reference,'Successful',null,$requestToken,$operatorId);
            InventoryDeductionService::deductPaidOrder($pdo,(string)$order['order_reference'],self::orderItems($pdo,$orderId),$operatorId);
            self::markOrderPaid($pdo,$orderId);$pdo->commit();return self::paymentReceipt($id,$operatorId,$role);
        }catch(Throwable $e){
            if($pdo->inTransaction()){$pdo->rollBack();}
            if($e instanceof PDOException&&$e->getCode()==='23000'){
                $existing=self::findPaymentByToken($pdo,$requestToken);if($existing!==null){return $retry($existing);}
                $q=$pdo->prepare('SELECT 1 FROM cashier_payments WHERE gcash_reference=?');$q->execute([$reference]);
                if($q->fetchColumn()){throw new InvalidArgumentException('This GCash reference has already been used.');}
            }
            throw $e;
        }
    }

    public static function submitGcashReference(int $orderId, int $cashierId, string $referenceInput, string $requestToken): array
    {
        return TransactionRetry::run(get_db_connection(), static fn() => self::submitGcashReferenceAttempt($orderId, $cashierId, $referenceInput, $requestToken));
    }

    private static function submitGcashReferenceAttempt(
        int $orderId,
        int $cashierId,
        string $referenceInput,
        string $requestToken
    ): array {
        self::assertPositiveId($orderId, 'order');
        self::assertPositiveId($cashierId, 'cashier');
        self::assertRequestToken($requestToken);
        $reference = self::normalizeGcashReference($referenceInput);
        $pdo = get_db_connection();
        $existing = self::findPaymentByToken($pdo, $requestToken);
        if ($existing !== null) {
            self::assertRetryMatches($existing, $orderId, $cashierId, 'GCash', null, $reference);
            return self::paymentReceipt((int) $existing['id'], $cashierId, 'cashier');
        }
        $pdo->beginTransaction();
        try {
            self::assertActiveUser($pdo, $cashierId, 'cashier');
            $order = self::lockOrder($pdo, $orderId, $cashierId);
            CashierOrderService::lockedOrderItems($pdo, $orderId);
            $existing = self::findPaymentByToken($pdo, $requestToken, true);
            if ($existing !== null) {
                self::assertRetryMatches($existing, $orderId, $cashierId, 'GCash', null, $reference);
                $pdo->commit();
                return self::paymentReceipt((int) $existing['id'], $cashierId, 'cashier');
            }

            self::assertPendingOrder($order);
            if (self::hasActivePayment($pdo, $orderId)) {
                throw new InvalidArgumentException('This order already has a GCash payment awaiting verification.');
            }
            $total = self::storedAmount((string) $order['total']);
            $paymentId = self::insertPayment(
                $pdo,
                $order,
                $cashierId,
                'GCash',
                $total,
                null,
                $reference,
                'PendingVerification',
                $orderId,
                $requestToken
            );
            $pdo->commit();

            return self::paymentReceipt($paymentId, $cashierId, 'cashier');
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($exception instanceof PDOException && $exception->getCode() === '23000') {
                $existing = self::findPaymentByToken($pdo, $requestToken);
                if ($existing !== null) {
                    self::assertRetryMatches($existing, $orderId, $cashierId, 'GCash', null, $reference);
                    return self::paymentReceipt((int) $existing['id'], $cashierId, 'cashier');
                }
                $referenceCheck = $pdo->prepare(
                    'SELECT 1 FROM cashier_payments WHERE gcash_reference = :reference LIMIT 1'
                );
                $referenceCheck->execute(['reference' => $reference]);
                if ($referenceCheck->fetchColumn()) {
                    throw new InvalidArgumentException('This GCash reference has already been submitted.');
                }
            }
            throw $exception;
        }
    }

    public static function verifyGcashPayment(int $paymentId, int $adminId, bool $approve): array
    {
        return TransactionRetry::run(get_db_connection(), static fn() => self::verifyGcashPaymentAttempt($paymentId, $adminId, $approve));
    }

    private static function verifyGcashPaymentAttempt(int $paymentId, int $adminId, bool $approve): array
    {
        self::assertPositiveId($paymentId, 'payment');
        self::assertPositiveId($adminId, 'administrator');
        $pdo = get_db_connection();
        $paymentOrder = $pdo->prepare('SELECT order_id FROM cashier_payments WHERE id = :id');
        $paymentOrder->execute(['id' => $paymentId]);
        $orderId = (int) $paymentOrder->fetchColumn();
        if ($orderId < 1) {
            throw new InvalidArgumentException('The selected GCash payment was not found.');
        }

        $pdo->beginTransaction();
        try {
            self::assertActiveUser($pdo, $adminId, 'admin', 'payments');
            $orderQuery = $pdo->prepare(
                'SELECT id, order_reference, cashier_id, status, total
                 FROM cashier_orders WHERE id = :id FOR UPDATE'
            );
            $orderQuery->execute(['id' => $orderId]);
            $order = $orderQuery->fetch();
            $lockedItems = self::orderItems($pdo, $orderId);
            $paymentQuery = $pdo->prepare(
                'SELECT * FROM cashier_payments WHERE id = :id AND order_id = :order_id FOR UPDATE'
            );
            $paymentQuery->execute(['id' => $paymentId, 'order_id' => $orderId]);
            $payment = $paymentQuery->fetch();
            if (!$order || !$payment || $payment['method'] !== 'GCash') {
                throw new InvalidArgumentException('The selected GCash payment was not found.');
            }
            if ($payment['status'] !== 'PendingVerification') {
                $pdo->commit();
                return self::paymentReceipt($paymentId, $adminId, 'admin');
            }
            if ($order['status'] !== 'Pending'
                || (int) $payment['active_order_id'] !== $orderId
            ) {
                throw new InvalidArgumentException('The order is no longer available for payment verification.');
            }

            if ($approve) {
                InventoryDeductionService::deductPaidOrder(
                    $pdo,
                    (string) $order['order_reference'],
                    $lockedItems,
                    $adminId
                );
                $updatePayment = $pdo->prepare(
                    'UPDATE cashier_payments
                     SET status = \'Successful\', active_order_id = NULL,
                         successful_order_id = :order_id, verified_by = :admin_id,
                         verified_at = CURRENT_TIMESTAMP
                     WHERE id = :id AND status = \'PendingVerification\''
                );
                $updatePayment->execute([
                    'order_id' => $orderId,
                    'admin_id' => $adminId,
                    'id' => $paymentId,
                ]);
                self::markOrderPaid($pdo, $orderId);
            } else {
                $reject = $pdo->prepare(
                    'UPDATE cashier_payments
                     SET status = \'Rejected\', active_order_id = NULL,
                         verified_by = :admin_id, verified_at = CURRENT_TIMESTAMP
                     WHERE id = :id AND status = \'PendingVerification\''
                );
                $reject->execute(['admin_id' => $adminId, 'id' => $paymentId]);
            }
            $pdo->commit();

            return self::paymentReceipt($paymentId, $adminId, 'admin');
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    public static function awaitingGcashVerification(): array
    {
        $pdo = get_db_connection();
        return PaymentTimestamp::inManila($pdo, static fn(): array => $pdo->query(
            'SELECT p.id AS payment_id, p.order_id, o.order_reference,
                    p.cashier_id, p.amount, p.gcash_reference, p.created_at
             FROM cashier_payments p
             INNER JOIN cashier_orders o ON o.id = p.order_id
             WHERE p.method = \'GCash\' AND p.status = \'PendingVerification\'
             ORDER BY p.created_at, p.id'
        )->fetchAll());
    }

    public static function paymentReceipt(int $paymentId, int $userId, string $role): array
    {
        self::assertPositiveId($paymentId, 'payment');
        self::assertPositiveId($userId, 'user');
        if (!in_array($role, ['cashier', 'admin'], true)) {
            throw new InvalidArgumentException('The payment receipt access role is invalid.');
        }
        self::assertActiveUser(get_db_connection(), $userId, $role, 'payments');

        return PaymentTimestamp::inManila(get_db_connection(), static function () use ($paymentId, $userId, $role): array {
            $query = get_db_connection()->prepare(
                'SELECT p.id AS payment_id, p.order_id, p.cashier_id, p.method, p.amount,
                        p.cash_received, p.change_due, p.gcash_reference, p.status AS payment_status,
                        p.verified_by, p.verified_at, p.created_at AS payment_created_at,
                        CASE WHEN p.status = \'Successful\' THEN ' . PaymentTimestamp::SQL . ' ELSE NULL END AS paid_at,
                        o.order_reference, o.status AS order_status, o.subtotal, o.tax_rate, o.tax_amount, o.total,
                        o.created_at AS order_created_at, u.full_name AS cashier_name
                 FROM cashier_payments p
                 INNER JOIN cashier_orders o ON o.id = p.order_id
                 INNER JOIN users u ON u.id = p.cashier_id
                 WHERE p.id = :payment_id'
                 . ($role === 'cashier' ? ' AND p.cashier_id = :user_id' : '')
                 . ' LIMIT 1'
            );
            $parameters = ['payment_id' => $paymentId];
            if ($role === 'cashier') {
                $parameters['user_id'] = $userId;
            }
            $query->execute($parameters);
            $receipt = $query->fetch();
            if (!$receipt) {
                throw new InvalidArgumentException('The payment receipt was not found.');
            }

            $items = get_db_connection()->prepare(
                'SELECT id, product_name_snapshot, product_image_snapshot,
                        size_snapshot, flavor_snapshot, unit_price_snapshot,
                        quantity, line_total
                 FROM cashier_order_items WHERE order_id = :order_id ORDER BY id'
            );
            $items->execute(['order_id' => $receipt['order_id']]);
            $receipt['items'] = $items->fetchAll();
            $addons = get_db_connection()->prepare(
                'SELECT addon_id, addon_name_snapshot, unit_price_snapshot
                 FROM cashier_order_item_addons WHERE order_item_id = :item_id ORDER BY addon_name_snapshot'
            );
            foreach ($receipt['items'] as &$item) {
                $addons->execute(['item_id' => $item['id']]);
                $item['addons'] = $addons->fetchAll();
            }
            unset($item);

            return $receipt;
        });
    }

    private static function lockOrder(PDO $pdo, int $orderId, int $cashierId): array
    {
        $query = $pdo->prepare(
            'SELECT id, order_reference, cashier_id, status, total
             FROM cashier_orders
             WHERE id = :id AND (cashier_id = :cashier_id OR :is_admin = 1)
             FOR UPDATE'
        );
        $query->execute([
            'id' => $orderId, 'cashier_id' => $cashierId,
            'is_admin' => (int)(self::activeOperatorRole($pdo, $cashierId) === 'admin'),
        ]);
        $order = $query->fetch();
        if (!$order) {
            throw new InvalidArgumentException('The selected order was not found for this cashier.');
        }

        return $order;
    }

    private static function assertPendingOrder(array $order): void
    {
        if ($order['status'] !== 'Pending') {
            throw new InvalidArgumentException('Only a pending order can be paid.');
        }
    }

    private static function activeOperatorRole(PDO $pdo, int $userId): string
    {
        return UserAccess::workspace(UserAccess::requirePermission($userId, ['pos','orders','payments']));
    }

    private static function assertActiveUser(PDO $pdo, int $userId, string $role, string $permission = 'pos'): void
    {
        $account = UserAccess::requirePermission($userId, $permission);
        if (UserAccess::workspace($account) !== $role) { throw new InvalidArgumentException('The requested record scope is not available.'); }
    }

    private static function hasActivePayment(PDO $pdo, int $orderId): bool
    {
        $query = $pdo->prepare(
            'SELECT 1 FROM cashier_payments WHERE active_order_id = :order_id LIMIT 1'
        );
        $query->execute(['order_id' => $orderId]);

        return (bool) $query->fetchColumn();
    }

    private static function insertPayment(
        PDO $pdo,
        array $order,
        int $cashierId,
        string $method,
        int $amount,
        ?int $cashReceived,
        ?string $reference,
        string $status,
        ?int $activeOrderId,
        string $requestToken,
        ?int $verifiedBy = null
    ): int {
        $changeDue = $cashReceived === null ? null : $cashReceived - $amount;
        $insert = $pdo->prepare(
            'INSERT INTO cashier_payments
                (order_id, cashier_id, method, amount, cash_received, change_due,
                 gcash_reference, status, active_order_id, successful_order_id, request_token, verified_by, verified_at)
             VALUES
                (:order_id, :cashier_id, :method, :amount, :cash_received, :change_due,
                 :reference, :status, :active_order_id, :successful_order_id, :request_token, :verified_by, IF(:verification_operator IS NULL, NULL, CURRENT_TIMESTAMP))'
        );
        $insert->execute([
            'order_id' => $order['id'],
            'cashier_id' => $cashierId,
            'method' => $method,
            'amount' => self::formatAmount($amount),
            'cash_received' => $cashReceived === null ? null : self::formatAmount($cashReceived),
            'change_due' => $changeDue === null ? null : self::formatAmount($changeDue),
            'reference' => $reference,
            'status' => $status,
            'active_order_id' => $activeOrderId,
            'successful_order_id' => $status === 'Successful' ? (int) $order['id'] : null,
            'request_token' => $requestToken,
            'verified_by' => $verifiedBy,
            'verification_operator' => $verifiedBy,
        ]);

        return (int) $pdo->lastInsertId();
    }

    private static function markOrderPaid(PDO $pdo, int $orderId): void
    {
        $update = $pdo->prepare(
            'UPDATE cashier_orders SET status = \'Paid\'
             WHERE id = :id AND status = \'Pending\''
        );
        $update->execute(['id' => $orderId]);
        if ($update->rowCount() !== 1) {
            throw new RuntimeException('The pending order status changed during payment processing.');
        }
    }

    private static function orderItems(PDO $pdo, int $orderId): array
    {
        $rows = CashierOrderService::lockedOrderItems($pdo, $orderId);
        if ($rows === []) { throw new InvalidArgumentException('The pending order has no saved product lines.'); }
        foreach ($rows as &$item) { $item['addon_ids'] = array_map('intval', array_column($item['addons'], 'addon_id')); }
        unset($item);
        return $rows;
    }

    private static function findPaymentByToken(
        PDO $pdo,
        string $requestToken,
        bool $lockCurrent = false
    ): ?array
    {
        $query = $pdo->prepare(
            'SELECT id, order_id, cashier_id, method, cash_received, gcash_reference
             FROM cashier_payments WHERE request_token = :token LIMIT 1'
             . ($lockCurrent ? ' FOR UPDATE' : '')
        );
        $query->execute(['token' => $requestToken]);
        $payment = $query->fetch();

        return $payment ?: null;
    }

    private static function assertRetryMatches(
        array $payment,
        int $orderId,
        int $cashierId,
        string $method,
        ?int $cashReceived,
        ?string $reference
    ): void {
        $matchesPayment = $payment['method'] === $method
            && (int) $payment['order_id'] === $orderId
            && (int) $payment['cashier_id'] === $cashierId;
        if ($method === 'Cash') {
            $matchesPayment = $matchesPayment
                && self::storedAmount((string) $payment['cash_received']) === $cashReceived;
        } else {
            $matchesPayment = $matchesPayment && $payment['gcash_reference'] === $reference;
        }
        if (!$matchesPayment) {
            throw new InvalidArgumentException('This payment request token has already been used.');
        }
    }

    private static function parseAmount(string $input): int
    {
        $input = trim($input);
        if (!preg_match('/^\d{1,10}(?:\.\d{1,2})?$/D', $input)) {
            throw new InvalidArgumentException('Enter a valid peso amount with no more than two decimal places.');
        }
        [$whole, $fraction] = array_pad(explode('.', $input, 2), 2, '');
        $amount = ((int) $whole * 100) + (int) str_pad($fraction, 2, '0');
        if ($amount > self::MAX_AMOUNT_CENTS) {
            throw new InvalidArgumentException('The cash amount exceeds the supported limit.');
        }

        return $amount;
    }

    private static function storedAmount(string $amount): int
    {
        if (!preg_match('/^\d{1,10}\.\d{2}$/D', $amount)) {
            throw new RuntimeException('A saved order or payment has an invalid currency value.');
        }
        [$whole, $fraction] = explode('.', $amount, 2);

        return ((int) $whole * 100) + (int) $fraction;
    }

    private static function formatAmount(int $amount): string
    {
        if ($amount < 0 || $amount > self::MAX_AMOUNT_CENTS) {
            throw new InvalidArgumentException('The amount exceeds the supported currency range.');
        }

        return intdiv($amount, 100) . '.' . str_pad((string) ($amount % 100), 2, '0', STR_PAD_LEFT);
    }

    private static function normalizeGcashReference(string $reference): string
    {
        $reference = strtoupper(trim($reference));
        if (!preg_match('/^[A-Z0-9-]{6,100}$/D', $reference)) {
            throw new InvalidArgumentException('Enter a valid GCash reference number.');
        }

        return $reference;
    }

    private static function assertRequestToken(string $requestToken): void
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $requestToken)) {
            throw new InvalidArgumentException('The payment request token is invalid.');
        }
    }

    private static function assertPositiveId(int $id, string $label): void
    {
        if ($id < 1) {
            throw new InvalidArgumentException('A valid ' . $label . ' is required.');
        }
    }
}
