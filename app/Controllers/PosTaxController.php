<?php
declare(strict_types=1);

/** Read-only preview verification. Saved pending tax remains part of the order snapshot. */
final class PosTaxController
{
    public function current(): void
    {
        header('Cache-Control: no-store, private');
        header('X-Content-Type-Options: nosniff');
        CashCheckoutAccess::requireOperator();
        header('Content-Type: application/json; charset=UTF-8');
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
            header('Allow: GET'); http_response_code(405);
            echo json_encode(['error' => 'Method not allowed.']); return;
        }
        try {
            $current = TaxService::currentRate();
            $data = ['current_rate' => $current, 'rate' => $current, 'source' => 'current'];
            if (array_key_exists('order_id', $_GET)) {
                $id = filter_var($_GET['order_id'], FILTER_VALIDATE_INT);
                if ($id === false || $id < 1) { throw new InvalidArgumentException('A valid saved order is required.'); }
                $order = CashierOrderService::orderForCashier($id, (int)$_SESSION['user_id']);
                if (!in_array($order['status'], ['Pending', 'Paid'], true)) {
                    throw new InvalidArgumentException('This order cannot be reviewed for payment.');
                }
                $data = array_merge($data, [
                    'source' => 'saved', 'rate' => TaxService::savedRate($order),
                    'order_id' => (int)$order['id'], 'status' => $order['status'],
                    'subtotal' => (string)$order['subtotal'], 'tax_amount' => (string)$order['tax_amount'],
                    'total' => (string)$order['total'],
                    'fingerprint' => PendingOrderIntegrity::selectionFingerprint($order),
                    'pricing_fingerprint' => CashierOrderService::paymentFingerprint($order),
                    'unavailable' => (bool)($order['has_unavailable_components'] ?? false),
                ]);
            }
            echo json_encode($data, JSON_THROW_ON_ERROR);
        } catch (InvalidArgumentException $e) {
            http_response_code(409); echo json_encode(['error' => 'The saved order cannot be verified. Reload the order review.']);
        } catch (Throwable $e) {
            error_log('Tax preview verification failed: ' . $e->getMessage());
            http_response_code(503); echo json_encode(['error' => 'Unable to verify current tax. Please retry.']);
        }
    }
}
