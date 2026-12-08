<?php
declare(strict_types=1);
require_once __DIR__.'/../Services/CheckoutReviewService.php';

final class CashCheckoutController
{
    private const REVIEW_TTL_SECONDS = 900;

    private function currentReview(array $entry): bool
    {
        $issued = $entry['issued_at'] ?? null;
        return is_int($issued) && $issued <= time() && time() - $issued < self::REVIEW_TTL_SECONDS;
    }

    private function guard(string $method): void
    {
        CashCheckoutAccess::requireOperator();
        header('Cache-Control: no-store, private');
        header('X-Content-Type-Options: nosniff');
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== $method) {
            header('Allow: ' . $method); $this->stop(405, 'Method not allowed.');
        }
        if (!CashCheckoutAccess::enabled()) { $this->stop(403, 'Cash checkout is prepared but not activated.'); }
    }

    private function stop(int $status, string $message): never
    {
        http_response_code($status);
        echo '<!doctype html><html lang="en"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Cash checkout</title><body><h1>Cash checkout</h1><p>' . e($message) . '</p><a href="' . e(app_url(CashCheckoutAccess::route('orders'))) . '">Back to orders</a></body></html>';
        exit;
    }

    private function ownedOrder(mixed $id): array
    {
        $id = filter_var($id, FILTER_VALIDATE_INT);
        if ($id === false || $id < 1) { throw new InvalidArgumentException('A valid saved order is required.'); }
        return CashierOrderService::orderForCashier($id, (int) $_SESSION['user_id']);
    }

    private function reviewable(array $order): void
    {
        if ($order['status'] !== 'Pending') { throw new InvalidArgumentException('Only Pending orders can be checked out.'); }
        $q = get_db_connection()->prepare('SELECT 1 FROM cashier_payments WHERE active_order_id = ?');
        $q->execute([$order['id']]);
        if ($q->fetchColumn()) { throw new InvalidArgumentException('This order has a GCash payment awaiting verification.'); }
    }

    private function show(array $order, string $error = '', string $cashReceived = '', ?array $completedPayment = null): void
    {
        $completionData = null;
        $totalChanged = false; $previousTotal = null; $reviewConflict = '';
        if ($completedPayment !== null) {
            $fingerprint = '';
            $requestToken = '';
            $cashReceived = (string)$completedPayment['cash_received'];
            $completionData = $this->completionData($completedPayment);
        } else {
            $fingerprint = CashierOrderService::paymentFingerprint($order);
            $key = (string) $order['id'];
            $entry = $_SESSION['cash_checkout_tokens'][$key] ?? null;
            $oldTotal = is_string($entry['reviewed_total'] ?? null) ? $entry['reviewed_total'] : null;
            if (($oldTotal !== null && $oldTotal !== (string)$order['total']) || ($entry['requires_ack'] ?? false)) {
                if (!($order['has_unavailable_components'] ?? false)) {
                    try { $order = CheckoutReviewService::availableOrder((int)$order['id'], (int)$_SESSION['user_id']); }
                    catch (InvalidArgumentException $e) { $reviewConflict = $e->getMessage(); }
                }
                $fingerprint = CashierOrderService::paymentFingerprint($order);
            }
            if (!is_array($entry) || ($entry['fingerprint'] ?? '') !== $fingerprint || !$this->currentReview($entry)) {
                $previousTotal = $oldTotal !== null && $oldTotal !== (string)$order['total'] ? $oldTotal : ($entry['previous_total'] ?? null);
                $entry = ['fingerprint' => $fingerprint, 'token' => bin2hex(random_bytes(32)), 'issued_at' => time(),
                    'reviewed_total'=>(string)$order['total'], 'previous_total'=>$previousTotal,
                    'requires_ack'=>$previousTotal !== null && $previousTotal !== (string)$order['total']];
                // Keep a bounded set; paid retries still use database idempotency.
                $_SESSION['cash_checkout_tokens'] = array_slice($_SESSION['cash_checkout_tokens'] ?? [], -19, null, true);
                $_SESSION['cash_checkout_tokens'][$key] = $entry;
            }
            $previousTotal = $entry['previous_total'] ?? null;
            $totalChanged = ($entry['requires_ack'] ?? false) && $reviewConflict === '' && !($order['has_unavailable_components'] ?? false);
            // Never reflect an unissued token back into the payment form.
            $requestToken = $entry['token'];
        }
        $pendingReview = $completedPayment === null ? PendingOrderIntegrity::review($order) : null;
        $csrfToken = generate_csrf_token();
        require APP_ROOT . '/app/Views/cashier/checkout.php';
    }

    /** Only response/presentation changes; the shared service still commits the payment. */
    private function completionData(array $payment): array
    {
        $data = [
            'success' => true,
            'order_id' => (int)$payment['order_id'],
            'payment_id' => (int)$payment['payment_id'],
            'cash_received' => (string)$payment['cash_received'],
            'change_due' => (string)$payment['change_due'],
            'receipt_url' => app_url(CashCheckoutAccess::route('receipt?payment_id=' . (int)$payment['payment_id'])),
            'completed_url' => app_url(CashCheckoutAccess::route('checkout?order_id=' . (int)$payment['order_id'] . '&payment_id=' . (int)$payment['payment_id'])),
            'receipt_html' => null,
        ];
        $receiptRole = $_SESSION['user_role'];
        $isPosReceipt = true;
        // Render the same saved receipt used by historical receipt/reprint routes.
        ob_start();
        try {
            require APP_ROOT . '/app/Views/cashier/receipt.php';
            $data['receipt_html'] = ob_get_clean();
        } catch (Throwable $e) {
            ob_end_clean();
            error_log('Completed receipt rendering failed: ' . $e->getMessage());
            // The sale is already committed. Keep success and permit a read-only receipt retry.
        }
        return $data;
    }

    public function review(): void
    {
        $this->guard('GET');
        try {
            $order = $this->ownedOrder($_GET['order_id'] ?? null);
            if (array_key_exists('payment_id', $_GET)) {
                $paymentId = filter_var($_GET['payment_id'], FILTER_VALIDATE_INT);
                if ($paymentId === false || $paymentId < 1) { throw new InvalidArgumentException('A valid completed payment is required.'); }
                $payment = CashierPaymentService::paymentReceipt($paymentId, (int)$_SESSION['user_id'], $_SESSION['user_role']);
                if ((int)$payment['order_id'] !== (int)$order['id'] || $payment['payment_status'] !== 'Successful'
                    || $payment['order_status'] !== 'Paid' || $payment['method'] !== 'Cash') {
                    throw new InvalidArgumentException('A successful Cash payment for this order is required.');
                }
                $this->show($order, '', '', $payment);
                return;
            }
            $this->reviewable($order);
            $cash = $_SESSION['checkout_cash_prefill'][(string)$order['id']] ?? '';
            unset($_SESSION['checkout_cash_prefill'][(string)$order['id']]);
            $this->show($order, '', is_string($cash) ? $cash : '');
        } catch (InvalidArgumentException $e) { $this->stop(409, $e->getMessage()); }
        catch (Throwable $e) { error_log('Cash review failed: ' . $e->getMessage()); $this->stop(503, 'Checkout is temporarily unavailable. No payment was submitted.'); }
    }

    public function pay(): void
    {
        $this->guard('POST');
        try {
            $csrf = $_POST['csrf_token'] ?? null;
            if (!is_string($csrf)) { throw new InvalidArgumentException('Invalid security token.'); }
            validate_csrf_token($csrf);
        } catch (InvalidArgumentException $e) { $this->stop(403, $e->getMessage()); }
        $order = null; $cash = ''; $token = null;
        try {
            $order = $this->ownedOrder($_POST['order_id'] ?? null);
            $cash = $_POST['cash_received'] ?? null;
            $token = $_POST['request_token'] ?? null;
            $fingerprint = $_POST['order_fingerprint'] ?? null;
            if (!is_string($cash) || strlen($cash) > 32 || !is_string($token)
                || !is_string($fingerprint) || !preg_match('/^[a-f0-9]{64}$/D', $fingerprint)) {
                throw new InvalidArgumentException('Invalid payment submission. Reload the checkout review.');
            }
            $entry = $_SESSION['cash_checkout_tokens'][(string)$order['id']] ?? null;
            if (!is_array($entry) || !$this->currentReview($entry)
                || !is_string($entry['token'] ?? null) || !hash_equals($entry['token'], $token)
                || !is_string($entry['fingerprint'] ?? null) || !hash_equals($entry['fingerprint'], $fingerprint)) {
                throw new InvalidArgumentException('The checkout review is missing, expired or does not match. Reload the checkout review.');
            }
            if (($entry['requires_ack'] ?? false) && ($_POST['total_change_ack'] ?? null) !== '1') {
                throw new InvalidArgumentException('Review and acknowledge the updated total before confirming Cash payment.');
            }
            $payment = CashierPaymentService::payCash((int)$order['id'], (int)$_SESSION['user_id'], $cash, $token, $fingerprint);
            flash_message('success', 'Cash payment completed. Your saved receipt is ready.');
            if (str_contains(strtolower($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json')) {
                header('Content-Type: application/json; charset=UTF-8');
                echo json_encode($this->completionData($payment), JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
                exit;
            }
            header('Location: ' . app_url(CashCheckoutAccess::route('receipt?payment_id=' . (int)$payment['payment_id'])), true, 303);
            exit;
        } catch (InvalidArgumentException $e) { $error = $e->getMessage(); }
        catch (Throwable $e) {
            error_log('Cash checkout failed: ' . $e->getMessage());
            $error = 'Payment could not be confirmed. Use the same request to retry, or check saved orders before starting another payment.';
        }
        http_response_code(409);
        if ($order === null) { $this->stop(404, 'The saved order was not found for your account.'); }
        try {
            $order = $this->ownedOrder($order['id']);
            $this->reviewable($order);
            $this->show($order, $error, is_string($cash) ? $cash : '');
        } catch (InvalidArgumentException $e) { $this->stop(409, $error); }
    }

    public function receipt(): void
    {
        CashCheckoutAccess::requireOperator();
        $this->receiptForRole($_SESSION['user_role'], true);
    }

    public function adminReceipt(): void
    {
        $this->receiptForRole('admin');
    }

    private function receiptForRole(string $receiptRole, bool $isPosReceipt = false): void
    {
        RoleMiddleware::requireAccess();
        header('Cache-Control: no-store, private');
        header('X-Content-Type-Options: nosniff');
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
            header('Allow: GET');
            http_response_code(405);
            exit('Method not allowed.');
        }
        try {
            $id = filter_var($_GET['payment_id'] ?? null, FILTER_VALIDATE_INT);
            if ($id === false || $id < 1) { throw new InvalidArgumentException('A valid payment identifier is required.'); }
            // Reuse the saved receipt service, including its active-account and ownership checks.
            // Viewing a saved receipt does not activate or submit any payment method.
            $payment = CashierPaymentService::paymentReceipt($id, (int)$_SESSION['user_id'], $receiptRole);
            if ($payment['payment_status'] !== 'Successful' || $payment['order_status'] !== 'Paid') {
                http_response_code(409);
                exit('A paid receipt is available only after a successful payment.');
            }
            require APP_ROOT . '/app/Views/cashier/receipt.php';
        } catch (InvalidArgumentException $e) {
            http_response_code(404);
            echo 'The paid receipt was not found for your account.';
        } catch (Throwable $e) {
            error_log('Saved payment receipt failed: ' . $e->getMessage());
            http_response_code(503);
            echo 'The saved receipt is temporarily unavailable. Check payment history before attempting another payment.';
        }
    }
}
