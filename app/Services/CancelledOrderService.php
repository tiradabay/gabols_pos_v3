<?php
declare(strict_types=1);
require_once __DIR__ . '/CashierOrderService.php';

/** Permanent removal is limited to cancelled drafts with no financial evidence. */
final class CancelledOrderService
{
    private const LINKED_RECORDS = 'This cancelled order cannot be permanently deleted because financial or inventory records are linked to it.';

    public static function delete(int $orderId, int $adminId, string $reference): void
    {
        if ($orderId < 1 || $adminId < 1 || $reference === '') {
            throw new InvalidArgumentException('A valid cancelled order is required.');
        }
        $pdo = get_db_connection();
        TransactionRetry::run($pdo, static function () use ($pdo, $orderId, $adminId, $reference): void {
            $pdo->beginTransaction();
            try {
                if (CashierOrderService::operatorRole($pdo, $adminId) !== 'admin') {
                    throw new InvalidArgumentException('Only an Administrator can permanently delete cancelled orders.');
                }
                // Serialize against normal edits, cancellation and payment confirmation.
                $order = self::lockOrder($pdo, $orderId);
                if (!$order || $order['status'] !== 'Cancelled' || !hash_equals($order['order_reference'], $reference)) {
                    throw new InvalidArgumentException('Only the selected Cancelled order can be permanently deleted.');
                }
                if (self::hasDependencies($pdo, $orderId, $reference)) { throw new InvalidArgumentException(self::LINKED_RECORDS); }
                self::deleteDraftRows($pdo, $orderId);
                $pdo->commit();
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) { $pdo->rollBack(); }
                throw $exception;
            }
        });
    }

    /** Bound one request to a visible page; duplicates never expand the deletion count. */
    public static function deleteSelected(array $selection, int $adminId): array
    {
        if (!array_is_list($selection) || count($selection) < 1 || count($selection) > 50 || $adminId < 1) {
            throw new InvalidArgumentException('Select between 1 and 50 cancelled orders from the current page.');
        }
        $selected = [];
        foreach ($selection as $entry) {
            if (!is_array($entry) || (!is_int($entry['id'] ?? null) && !is_string($entry['id'] ?? null))) {
                throw new InvalidArgumentException('The selected cancelled orders are invalid.');
            }
            $id = filter_var($entry['id'], FILTER_VALIDATE_INT);
            $reference = $entry['reference'] ?? null;
            if ($id === false || $id < 1 || !is_string($reference) || $reference === '' || strlen($reference) > 40
                || (isset($selected[$id]) && $selected[$id] !== $reference)) {
                throw new InvalidArgumentException('The selected cancelled orders are invalid.');
            }
            $selected[$id] = $reference;
        }
        ksort($selected, SORT_NUMERIC);
        $pdo = get_db_connection();
        return TransactionRetry::run($pdo, static function () use ($pdo, $selected, $adminId): array {
            $pdo->beginTransaction();
            try {
                if (CashierOrderService::operatorRole($pdo, $adminId) !== 'admin') {
                    throw new InvalidArgumentException('Only an Administrator can permanently delete cancelled orders.');
                }
                // Take every parent lock in ID order before dependency locks or writes.
                $locked = [];
                foreach ($selected as $id => $reference) { $locked[$id] = self::lockOrder($pdo, $id); }
                $eligible = []; $skipped = 0;
                foreach ($selected as $id => $reference) {
                    $order = $locked[$id];
                    if (!$order || $order['status'] !== 'Cancelled' || !hash_equals($order['order_reference'], $reference)
                        || self::hasDependencies($pdo, $id, $reference)) {
                        ++$skipped; continue;
                    }
                    $eligible[] = $id;
                }
                foreach ($eligible as $id) { self::deleteDraftRows($pdo, $id); }
                $pdo->commit();
                return ['deleted' => count($eligible), 'skipped' => $skipped];
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) { $pdo->rollBack(); }
                throw $exception;
            }
        });
    }

    private static function lockOrder(PDO $pdo, int $id): array|false
    {
        $query = $pdo->prepare('SELECT status, order_reference FROM cashier_orders WHERE id = ? FOR UPDATE');
        $query->execute([$id]); return $query->fetch();
    }

    private static function hasDependencies(PDO $pdo, int $id, string $reference): bool
    {
        // Every payment state is evidence, including rejected and pending verification.
        // Current locking reads preserve all reconciliation, costing and inventory records.
        $checks = [
            ['SELECT id FROM cashier_payments WHERE order_id = ? OR active_order_id = ? OR successful_order_id = ? LIMIT 1 FOR UPDATE', [$id, $id, $id]],
            ['SELECT order_reference FROM inventory_deduction_claims WHERE order_reference = ? FOR UPDATE', [$reference]],
            ['SELECT id FROM ingredient_movements WHERE order_reference = ? LIMIT 1 FOR UPDATE', [$reference]],
        ];
        foreach ($checks as [$sql, $parameters]) {
            $query = $pdo->prepare($sql); $query->execute($parameters);
            if ($query->fetchColumn() !== false) { return true; }
        }
        return false;
    }

    private static function deleteDraftRows(PDO $pdo, int $id): void
    {
        // Actual child FK order; never delete financial/inventory evidence to make a draft eligible.
        $query = $pdo->prepare('DELETE a FROM cashier_order_item_addons a INNER JOIN cashier_order_items i ON i.id = a.order_item_id WHERE i.order_id = ?'); $query->execute([$id]);
        $query = $pdo->prepare('DELETE FROM cashier_order_items WHERE order_id = ?'); $query->execute([$id]);
        $query = $pdo->prepare('DELETE FROM cashier_order_requests WHERE order_id = ?'); $query->execute([$id]);
        $query = $pdo->prepare("DELETE FROM cashier_orders WHERE id = ? AND status = 'Cancelled'"); $query->execute([$id]);
        if ($query->rowCount() !== 1) { throw new RuntimeException('The cancelled order changed. Refresh the list.'); }
    }
}
