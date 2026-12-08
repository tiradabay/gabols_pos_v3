<?php
declare(strict_types=1);
require_once __DIR__ . '/../Services/GCashPaymentService.php';

final class GCashCheckoutController
{
    private function stop(int $code, string $message, bool $reconcile = false): never
    {
        http_response_code($code);
        $failureMessage = $message;
        require APP_ROOT . '/app/Views/cashier/gcash_unavailable.php';
        exit;
    }

    private function guard(string $method): int
    {
        $operator = CashCheckoutAccess::requireOperator();
        header('Cache-Control: no-store, private');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: no-referrer');
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== $method) {
            header('Allow: ' . $method);
            $this->stop(405, 'Method not allowed.');
        }
        if (!CashCheckoutAccess::gcashEnabled()) {
            $this->stop(403, 'GCash payments are not activated.', $method === 'POST');
        }
        return (int)$operator['id'];
    }

    private function id(mixed $raw): int
    {
        $id = is_string($raw) ? filter_var($raw, FILTER_VALIDATE_INT) : false;
        if ($id === false || $id < 1) {
            throw new InvalidArgumentException('A valid saved order is required.');
        }
        return $id;
    }

    private function show(array $order, string $error = '', string $reference = '', ?string $previousTotal = null): void
    {
        $merchant = GCashPaymentService::ready();
        $fingerprint = CashierOrderService::paymentFingerprint($order);
        $key = (string)$order['id'];
        $entry = $_SESSION['gcash_checkout_tokens'][$key] ?? null;
        $previousTotal ??= is_string($entry['reviewed_total'] ?? null) ? $entry['reviewed_total'] : null;
        if (!is_array($entry) || ($entry['fingerprint'] ?? '') !== $fingerprint
            || ($entry['reviewed_total'] ?? '') !== (string)$order['total']
            || !is_int($entry['issued_at'] ?? null) || $entry['issued_at'] > time()
            || time() - $entry['issued_at'] >= 900) {
            $entry = ['token' => bin2hex(random_bytes(32)), 'fingerprint' => $fingerprint,
                'reviewed_total' => (string)$order['total'], 'issued_at' => time()];
            $_SESSION['gcash_checkout_tokens'] = array_slice($_SESSION['gcash_checkout_tokens'] ?? [], -19, null, true);
            $_SESSION['gcash_checkout_tokens'][$key] = $entry;
        }
        $csrfToken = generate_csrf_token();
        $requestToken = $entry['token'];
        $totalChanged = $previousTotal !== null && $previousTotal !== (string)$order['total'];
        require APP_ROOT . '/app/Views/cashier/gcash_checkout.php';
    }

    public function review(): void
    {
        $operator = $this->guard('GET');
        try {
            $orderId = $this->id($_GET['order_id'] ?? null);
            if (array_key_exists('payment_id', $_GET)) {
                // Read only the committed payment; never reconstruct success from a draft or a URL claim.
                $payment = CashierPaymentService::paymentReceipt($this->id($_GET['payment_id']), $operator, $_SESSION['user_role']);
                if ((int)$payment['order_id'] !== $orderId || $payment['method'] !== 'GCash'
                    || $payment['payment_status'] !== 'Successful' || $payment['order_status'] !== 'Paid') {
                    throw new InvalidArgumentException('A completed GCash payment for this order is required.');
                }
                $receiptUrl = app_url(CashCheckoutAccess::route('receipt?payment_id=' . (int)$payment['payment_id']));
                require APP_ROOT . '/app/Views/cashier/gcash_success.php';
                return;
            }
            $this->show(GCashPaymentService::review($orderId, $operator));
        } catch (InvalidArgumentException $e) {
            $this->stop(409, $e->getMessage());
        } catch (Throwable $e) {
            error_log('GCash review failed: ' . get_class($e));
            $this->stop(503, 'GCash checkout is temporarily unavailable. Check Payment History for any completed payment.');
        }
    }

    public function qr(): void
    {
        $this->guard(($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD' ? 'HEAD' : 'GET');
        $this->stop(410, 'Use the physical GCash QR displayed at the counter. Checkout no longer delivers a QR image.');
    }

    /** Revalidate the order review without QR files or extending an idle session. */
    public function reviewState(): void
    {
        $activity = $_SESSION['last_authenticated_activity'] ?? null;
        $operator = $this->guard('HEAD');
        if (is_int($activity)) { $_SESSION['last_authenticated_activity'] = $activity; }
        try {
            $id = $this->id($_GET['order_id'] ?? null);
            $entry = $_SESSION['gcash_checkout_tokens'][(string)$id] ?? null;
            $reviewToken = $_GET['review_token'] ?? null;
            if (!is_string($entry['fingerprint'] ?? null) || !is_int($entry['issued_at'] ?? null)
                || $entry['issued_at'] > time() || time() - $entry['issued_at'] >= 900
                || !is_string($reviewToken) || !preg_match('/^[a-f0-9]{64}$/D', $reviewToken)
                || !is_string($entry['token'] ?? null) || !hash_equals($entry['token'], $reviewToken)) {
                throw new InvalidArgumentException('Review the current order and exact amount before confirming payment.');
            }
            GCashPaymentService::review($id, $operator, $entry['fingerprint']);
            header('X-GCash-Review-State: current');
            http_response_code(204);
            exit;
        } catch (InvalidArgumentException $e) {
            header('X-GCash-Review-State: stale');
            $this->stop(409, $e->getMessage());
        } catch (Throwable $e) {
            header('X-GCash-Review-State: unavailable');
            error_log('GCash review validation failed: ' . get_class($e));
            $this->stop(503, 'The current checkout review could not be verified.');
        }
    }

    public function confirm(): void
    {
        $operator = $this->guard('POST');
        try {
            if (!is_string($_POST['csrf_token'] ?? null)) { throw new InvalidArgumentException('Invalid security token.'); }
            validate_csrf_token($_POST['csrf_token']);
        } catch (InvalidArgumentException $e) {
            $this->stop(403, $e->getMessage(), true);
        }
        $orderId = 0;
        $reference = '';
        $previousTotal = null;
        try {
            $orderId = $this->id($_POST['order_id'] ?? null);
            foreach (['request_token', 'order_fingerprint', 'gcash_reference'] as $key) {
                if (!is_string($_POST[$key] ?? null) || strlen($_POST[$key]) > 100) {
                    throw new InvalidArgumentException('Invalid GCash confirmation. Review the order again.');
                }
            }
            $reference = $_POST['gcash_reference'];
            $entry = $_SESSION['gcash_checkout_tokens'][(string)$orderId] ?? null;
            // The previous amount is trusted session data, never a hidden/browser amount field.
            $previousTotal = is_string($entry['reviewed_total'] ?? null) ? $entry['reviewed_total'] : null;
            if (($_POST['merchant_verified'] ?? null) !== '1') {
                throw new InvalidArgumentException('Verify the successful payment, exact amount, recipient, reference and correct order in merchant transaction history.');
            }
            if (!is_array($entry) || !is_int($entry['issued_at'] ?? null) || $entry['issued_at'] > time()
                || time() - $entry['issued_at'] >= 900 || !is_string($entry['token'] ?? null)
                || !hash_equals($entry['token'], $_POST['request_token']) || !is_string($entry['fingerprint'] ?? null)
                || !hash_equals($entry['fingerprint'], $_POST['order_fingerprint'])) {
                throw new InvalidArgumentException('The GCash review is missing, expired or does not match. Review the order again.');
            }
            $payment = GCashPaymentService::confirmManual($orderId, $operator, $reference, $entry['token'], $entry['fingerprint']);
            header('Location: ' . app_url(CashCheckoutAccess::route('checkout/gcash?order_id=' . $orderId
                . '&payment_id=' . (int)$payment['payment_id'])), true, 303);
            exit;
        } catch (InvalidArgumentException $e) {
            http_response_code(409);
            $error = $e->getMessage();
        } catch (Throwable $e) {
            error_log('GCash confirmation failed: ' . get_class($e));
            $this->stop(503, 'The POS confirmation result could not be verified. Check Payment History before retrying.', true);
        }
        try {
            // Render a new review only. Never automatically confirm a refreshed price or retain acknowledgement.
            $this->show(GCashPaymentService::review($orderId, $operator), $error, $reference, $previousTotal);
        } catch (Throwable $e) {
            $this->stop(409, $error, true);
        }
    }
}
