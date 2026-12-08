<?php

declare(strict_types=1);
require_once __DIR__ . '/../Services/CancelledOrderService.php';
require_once __DIR__ . '/../Services/PaidOrderArchiveService.php';

class CashierController
{
    public function pos(): void
    {
        CashCheckoutAccess::requireOperator();
        $this->requireMethod('GET');

        $cashierId = (int) ($_SESSION['user_id'] ?? 0);
        $editingOrder = null;
        $editId = $this->queryId('edit');
        if ($editId > 0) {
            try {
                $editingOrder = CashierOrderService::orderForCashier($editId, $cashierId);
                if ($editingOrder['status'] !== 'Pending') {
                    flash_message('error', 'Only pending orders can be edited.');
                    redirect(CashCheckoutAccess::route('orders'));
                }
            } catch (InvalidArgumentException $exception) {
                flash_message('error', $exception->getMessage());
                redirect(CashCheckoutAccess::route('orders'));
            }
        }

        $title = ($_SESSION['user_role'] === 'admin' ? 'Admin' : 'Cashier') . ' POS';
        $csrfToken = generate_csrf_token();
        $requestToken = bin2hex(random_bytes(32));
        $catalog = CashierOrderService::catalog();
        $draftBelongsToOperator = (int)($_SESSION['cashier_cart_draft_user_id'] ?? 0) === $cashierId;
        $cartDraft = $draftBelongsToOperator ? ($_SESSION['cashier_cart_draft'] ?? null) : null;
        $draftOrderId = $draftBelongsToOperator ? (int)($_SESSION['cashier_cart_draft_order_id'] ?? 0) : 0;
        unset($_SESSION['cashier_cart_draft'], $_SESSION['cashier_cart_draft_order_id'], $_SESSION['cashier_cart_draft_user_id']);
        if (is_array($cartDraft)) {
            try {
                $editingOrder = $draftOrderId > 0 ? CashierOrderService::orderForCashier($draftOrderId, $cashierId) : null;
            } catch (InvalidArgumentException $exception) {
                $editingOrder = null; $cartDraft = null;
                flash_message('error', 'That pending-order draft is not available for your account.');
            }
        }
        $pendingReview = $editingOrder !== null ? PendingOrderIntegrity::review($editingOrder) : null;
        $initialCart = $this->initialCart($editingOrder, $cartDraft, $catalog);
        $pendingEditActions = is_array($cartDraft) ? ($_SESSION['pending_edit_draft'] ?? null) : null;
        unset($_SESSION['pending_edit_draft']);
        $editingOrderId = $editingOrder !== null ? (int) $editingOrder['id'] : null;

        require APP_ROOT . '/app/Views/cashier/pos.php';
    }

    public function orders(): void
    {
        CashCheckoutAccess::requireOperator();
        $this->requireMethod('GET');

        $cashierId = (int) ($_SESSION['user_id'] ?? 0);
        $isAdminOrders = $_SESSION['user_role'] === 'admin';
        // Read-only review transport for the Pending Orders dialog. Ownership is
        // enforced by the same service used by Edit and the payment endpoints.
        if (($_GET['review'] ?? null) === 'modal') {
            header('Cache-Control: no-store, private');
            header('X-Content-Type-Options: nosniff');
            try {
                $order = CashierOrderService::orderForCashier($this->queryId('view'), $cashierId);
                if ($order['status'] === 'Paid') {
                    // Saved snapshots only; never hydrate a Paid review through the active catalog.
                    $receipt = get_db_connection()->prepare("SELECT id FROM cashier_payments WHERE order_id = ? AND status = 'Successful'"
                        . ($isAdminOrders ? '' : ' AND cashier_id = ?') . ' ORDER BY id LIMIT 1');
                    $receipt->execute($isAdminOrders ? [(int)$order['id']] : [(int)$order['id'], $cashierId]);
                    $paidReceiptId = (int)$receipt->fetchColumn();
                    require APP_ROOT . '/app/Views/cashier/paid_order_modal_review.php';
                    return;
                }
                if (!in_array($order['status'], ['Pending', 'Cancelled'], true)) {
                    throw new InvalidArgumentException('That order cannot be reviewed here.');
                }
                $pendingReview = $order['status'] === 'Pending' ? PendingOrderIntegrity::review($order) : null;
                require APP_ROOT . '/app/Views/cashier/pending_order_modal_review.php';
            } catch (InvalidArgumentException $exception) {
                http_response_code(404);
                echo '<p role="alert">That order is not available for your account.</p>';
            }
            return;
        }
        try { $orderPage = CashierOrderService::orders($cashierId, $_GET); }
        catch (InvalidArgumentException $exception) {
            http_response_code(400); $orderListError = $exception->getMessage();
            $orderPage = ['orders' => [], 'total' => 0, 'page' => 1, 'pages' => 1, 'page_size' => 25,
                'filters' => CashierOrderService::pageFilters([])];
        }
        $orders = $orderPage['orders'];
        $pendingOrderCount = $orderPage['filters']['list'] === 'pending' && $orderPage['filters']['q'] === '' && !isset($orderListError)
            ? $orderPage['total'] : CashierOrderService::pendingCount($cashierId);
        $cancelledOrderCount = $orderPage['filters']['list'] === 'cancelled' && $orderPage['filters']['q'] === '' && !isset($orderListError)
            ? $orderPage['total'] : CashierOrderService::cancelledCount($cashierId);
        $viewId = $this->queryId('view');
        $viewOrder = null;
        if ($viewId > 0) {
            try {
                $viewOrder = CashierOrderService::orderForCashier($viewId, $cashierId);
            } catch (InvalidArgumentException $exception) {
                flash_message('error', $exception->getMessage());
                redirect(CashCheckoutAccess::route('orders'));
            }
        }
        $pendingReview = $viewOrder !== null && $viewOrder['status'] === 'Pending' ? PendingOrderIntegrity::review($viewOrder) : null;
        $csrfToken = generate_csrf_token();
        $title = 'Pending Orders';
        // Saved receipts remain available when a payment method is disabled.
        // Match receipt authorization: Admin sees all; Cashier sees only their own payments.
        $visibleOrderIds = array_map('intval', array_column($orders, 'id'));
        if ($viewOrder !== null) { $visibleOrderIds[] = (int)$viewOrder['id']; }
        $visibleOrderIds = array_values(array_unique($visibleOrderIds));
        $paidReceipts = [];
        if ($visibleOrderIds) {
            $receipts = get_db_connection()->prepare("SELECT p.order_id, p.id FROM cashier_payments p
                INNER JOIN cashier_orders o ON o.id = p.order_id
                WHERE p.status = 'Successful' AND o.status = 'Paid' AND p.order_id IN ("
                . implode(',', array_fill(0, count($visibleOrderIds), '?')) . ')'
                . ($isAdminOrders ? '' : ' AND p.cashier_id = ?'));
            $receipts->execute($isAdminOrders ? $visibleOrderIds : [...$visibleOrderIds, $cashierId]);
            $paidReceipts = $receipts->fetchAll(PDO::FETCH_KEY_PAIR);
        }

        require APP_ROOT . '/app/Views/cashier/orders.php';
    }

    public function saveOrder(): void
    {
        CashCheckoutAccess::requireOperator();
        $this->requireMethod('POST');
        if (($_POST['checkout_gcash'] ?? '') === '1' && !CashCheckoutAccess::gcashEnabled()) { http_response_code(403); exit('GCash payments are not activated.'); }

        $items = [];
        $orderId = null;
        $editActions = null;
        try {
            $this->validateCsrf();
            $itemsJson = $_POST['items_json'] ?? '';
            if (!is_string($itemsJson) || strlen($itemsJson) > 65536) {
                throw new InvalidArgumentException('The submitted order is invalid or too large.');
            }
            $decoded = json_decode($itemsJson, true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($decoded)) {
                throw new InvalidArgumentException('The submitted order items are invalid.');
            }
            $items = $decoded;
            $orderIdValue = $_POST['order_id'] ?? '';
            if (!is_string($orderIdValue) || ($orderIdValue !== '' && !ctype_digit($orderIdValue))) {
                throw new InvalidArgumentException('The selected order identifier is invalid.');
            }
            $orderId = $orderIdValue === '' ? null : (int) $orderIdValue;
            $token = $_POST['request_token'] ?? null;
            if (!is_string($token)) {
                throw new InvalidArgumentException('The order submission token is invalid.');
            }
            $editJson = $_POST['pending_edit_json'] ?? '';
            if (!is_string($editJson) || strlen($editJson) > 16384) { throw new InvalidArgumentException('Invalid pending-order edit actions.'); }
            if ($editJson !== '') {
                $editActions = json_decode($editJson, true, 512, JSON_THROW_ON_ERROR);
                if (!is_array($editActions)) { throw new InvalidArgumentException('Invalid pending-order edit actions.'); }
            }
            if (($_POST['checkout_gcash'] ?? '') === '1') { GCashPaymentService::ready(); }
            $order = CashierOrderService::savePendingOrder(
                (int) ($_SESSION['user_id'] ?? 0),
                $items,
                $orderId === null ? $token : null,
                $orderId,
                $editActions
            );
            unset($_SESSION['cashier_cart_draft'], $_SESSION['cashier_cart_draft_order_id'], $_SESSION['cashier_cart_draft_user_id']);
            if (($_POST['checkout_gcash'] ?? '') === '1') {
                if (!CashCheckoutAccess::gcashEnabled()) { throw new InvalidArgumentException('GCash payments are not activated.'); }
                redirect(CashCheckoutAccess::route('checkout/gcash?order_id=' . (int)$order['id']));
            }
            if (CashCheckoutAccess::enabled() && ($_POST['checkout_after_save'] ?? '') === '1') {
                $cash = $_POST['checkout_cash_received'] ?? '';
                if (is_string($cash) && strlen($cash) <= 32) {
                    $_SESSION['checkout_cash_prefill'][(string)$order['id']] = str_replace(',', '', $cash);
                }
                redirect(CashCheckoutAccess::route('checkout?order_id=' . (int)$order['id']));
            }
            flash_message('success', 'Pending order ' . $order['order_reference'] . ' saved. No payment or stock deduction was performed.');
            redirect(CashCheckoutAccess::route('orders?view=' . (int) $order['id']));
        } catch (JsonException $exception) {
            flash_message('error', 'The submitted order data could not be read. Please rebuild the order and try again.');
        } catch (InvalidArgumentException $exception) {
            flash_message('error', $exception->getMessage());
        } catch (PDOException $exception) {
            error_log('Cashier order save failed: ' . $exception->getMessage());
            flash_message('error', 'The pending order could not be saved. Check the application error log.');
        } catch (RuntimeException $exception) {
            error_log('Cashier order save failed: ' . $exception->getMessage());
            flash_message('error', 'The pending order could not be saved. Check the application error log.');
        }

        $_SESSION['pending_edit_draft'] = $editActions;
        $_SESSION['cashier_cart_draft'] = $items;
        $_SESSION['cashier_cart_draft_user_id'] = (int)($_SESSION['user_id'] ?? 0);
        if ($orderId !== null) {
            $_SESSION['cashier_cart_draft_order_id'] = $orderId;
        }
        redirect(CashCheckoutAccess::route('pos'));
    }

    public function cancelOrder(): void
    {
        CashCheckoutAccess::requireOperator();
        $this->requireMethod('POST');

        try {
            $this->validateCsrf();
            CashierOrderService::cancelOrder(
                $this->postId('order_id'),
                (int) ($_SESSION['user_id'] ?? 0)
            );
            flash_message('success', 'Pending order cancelled. No inventory was deducted.');
        } catch (InvalidArgumentException $exception) {
            flash_message('error', $exception->getMessage());
        } catch (PDOException $exception) {
            error_log('Cashier order cancellation failed: ' . $exception->getMessage());
            flash_message('error', 'The order could not be cancelled. Check the application error log.');
        } catch (RuntimeException $exception) {
            error_log('Cashier order cancellation failed: ' . $exception->getMessage());
            flash_message('error', 'The order could not be cancelled. Check the application error log.');
        }
        redirect(CashCheckoutAccess::route('orders'));
    }

    public function deleteCancelledOrder(): void
    {
        RoleMiddleware::requireAccess();
        CashCheckoutAccess::requireOperator();
        $this->requireMethod('POST');
        header('Cache-Control: no-store, private');
        try {
            $this->validateCsrf();
            $reference = $_POST['order_reference'] ?? null;
            if (!is_string($reference) || strlen($reference) > 40) {
                throw new InvalidArgumentException('A valid cancelled order reference is required.');
            }
            CancelledOrderService::delete($this->postId('order_id'), (int)$_SESSION['user_id'], $reference);
            flash_message('success', 'Cancelled order deleted permanently.');
        } catch (InvalidArgumentException $exception) {
            flash_message('error', $exception->getMessage());
        } catch (Throwable $exception) {
            error_log('Cancelled order deletion failed: ' . get_class($exception));
            flash_message('error', 'The cancelled order could not be deleted. No records were removed.');
        }
        redirect(CashCheckoutAccess::route('orders?list=cancelled'));
    }

    public function deleteSelectedCancelledOrders(): void
    {
        RoleMiddleware::requireAccess();
        CashCheckoutAccess::requireOperator();
        $this->requireMethod('POST');
        header('Cache-Control: no-store, private');
        try {
            $this->validateCsrf();
            $json = $_POST['orders_json'] ?? null;
            if (!is_string($json) || strlen($json) > 16384) { throw new InvalidArgumentException('The selected cancelled orders are invalid.'); }
            try { $selection = json_decode($json, true, 32, JSON_THROW_ON_ERROR); }
            catch (JsonException $exception) { throw new InvalidArgumentException('The selected cancelled orders are invalid.'); }
            if (!is_array($selection)) { throw new InvalidArgumentException('Select cancelled orders from the current page.'); }
            $result = CancelledOrderService::deleteSelected($selection, (int)$_SESSION['user_id']);
            $deleted = $result['deleted']; $skipped = $result['skipped'];
            $message = $deleted . ' cancelled ' . ($deleted === 1 ? 'order' : 'orders') . ' deleted.';
            if ($skipped > 0) { $message .= ' ' . $skipped . ' protected ' . ($skipped === 1 ? 'order was' : 'orders were') . ' skipped.'; }
            flash_message($deleted > 0 ? 'success' : 'error', $message);
        } catch (InvalidArgumentException $exception) {
            flash_message('error', $exception->getMessage());
        } catch (Throwable $exception) {
            error_log('Cancelled bulk deletion failed: ' . get_class($exception));
            flash_message('error', 'The selected cancelled orders could not be deleted. No records were removed.');
        }
        redirect(CashCheckoutAccess::route('orders?list=cancelled'));
    }

    public function archivePaidOrder(): void { $this->changePaidArchive(true); }
    public function restorePaidOrder(): void { $this->changePaidArchive(false); }

    private function changePaidArchive(bool $archived): void
    {
        RoleMiddleware::requireAccess();
        CashCheckoutAccess::requireOperator();
        $this->requireMethod('POST');
        header('Cache-Control: no-store, private');
        $filters = CashierOrderService::pageFilters(['list' => 'history']);
        try {
            $this->validateCsrf();
            $filters = CashierOrderService::pageFilters(array_replace($_POST, ['list' => 'history']));
            $reference = $_POST['order_reference'] ?? null;
            if (!is_string($reference)) { throw new InvalidArgumentException('A valid paid order reference is required.'); }
            PaidOrderArchiveService::setArchived(get_db_connection(), (int)$_SESSION['user_id'], $this->postId('order_id'), $reference, $archived);
            flash_message('success', $archived ? 'Paid order archived. Transaction and receipt preserved.' : 'Paid order restored to Active history.');
        } catch (InvalidArgumentException $exception) {
            flash_message('error', $exception->getMessage());
        } catch (Throwable $exception) {
            error_log('Paid order visibility change failed: ' . get_class($exception));
            flash_message('error', 'The order could not be archived or restored. No transaction data was changed.');
        }
        redirect(CashCheckoutAccess::route('orders?' . http_build_query($filters)));
    }

    public function payCash(): void
    {
        // Compatibility route: exactly the same gate, review and transaction path.
        (new CashCheckoutController())->pay();
    }

    public function submitGcashReference(): void
    {
        RoleMiddleware::requireAccess();
        $this->requireMethod('POST');
        if (!CashCheckoutAccess::gcashEnabled()) {
            http_response_code(403);
            exit('GCash payments are not activated.');
        }
        http_response_code(410);
        exit('Legacy GCash submission is disabled. Use merchant QR checkout.');
    }

    public function paymentReceipt(): void
    {
        RoleMiddleware::requireAccess();
        $this->requireMethod('GET');
        $paymentId = $this->queryId('payment_id');
        if ($paymentId < 1) {
            http_response_code(400);
            render_json(['error' => 'A valid payment identifier is required.'], 400);
        }
        try {
            $payment = CashierPaymentService::paymentReceipt(
                $paymentId,
                (int) ($_SESSION['user_id'] ?? 0),
                'cashier'
            );
            if ($payment['payment_status'] !== 'Successful') {
                render_json(['error' => 'Receipt data is available only for successful payments.'], 409);
            }
            header('Cache-Control: no-store, private');
            render_json(['payment' => $payment]);
        } catch (InvalidArgumentException $exception) {
            render_json(['error' => $exception->getMessage()], 404);
        }
    }

    private function initialCart(?array $order, mixed $draft, array $catalog): array
    {
        $saved = $order !== null ? PendingOrderIntegrity::review($order)['items'] : [];
        if (!is_array($draft)) { return $saved; }
        $plan = null;
        if ($order !== null) {
            try { $plan = PendingOrderIntegrity::editPlan($order, $draft, $_SESSION['pending_edit_draft'] ?? null); }
            catch (Throwable $e) { unset($_SESSION['pending_edit_draft']); return $saved; }
        }
        $byId = array_column($saved, null, 'saved_item_id');
        $catalog = array_column($catalog, null, 'variant_id');
        $result = [];
        foreach ($draft as $index => $item) {
            if (!is_array($item)) { continue; }
            $id = (int)($item['saved_item_id'] ?? $plan[$index]['id'] ?? 0);
            $quantity = (int)($item['quantity'] ?? 1);
            $addonIds = array_values(array_map('intval', is_array($item['addon_ids'] ?? null) ? $item['addon_ids'] : []));
            if (isset($byId[$id])) {
                $line = $byId[$id]; $line['quantity'] = $quantity;
                $old = array_column($line['addons'], null, 'id');
                $current = array_column($catalog[$line['variant_id']]['addons'] ?? [], null, 'id');
                $line['addons'] = [];
                foreach ($addonIds as $addonId) {
                    $line['addons'][] = $old[$addonId] ?? [
                        'id'=>$addonId, 'name'=>$current[$addonId]['name'] ?? 'Unavailable add-on',
                        'priceCents'=>isset($current[$addonId]) ? PendingOrderIntegrity::cents($current[$addonId]['price']) : 0,
                        'isSaved'=>false, 'unavailable'=>!isset($current[$addonId]),
                    ];
                }
                $line['addon_ids'] = $addonIds; $result[] = $line;
            } else {
                $result[] = ['variant_id'=>(int)($item['variant_id'] ?? 0),'quantity'=>$quantity,'addon_ids'=>$addonIds];
            }
        }
        return $result;
    }

    private function validateCsrf(): void
    {
        $token = $_POST['csrf_token'] ?? '';
        if (!is_string($token)) {
            throw new InvalidArgumentException('Invalid security token. Please try again.');
        }
        validate_csrf_token($token);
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

    private function postId(string $name): int
    {
        $value = filter_var($_POST[$name] ?? 0, FILTER_VALIDATE_INT);
        if ($value === false || $value < 1) {
            throw new InvalidArgumentException('A required order identifier is invalid.');
        }

        return $value;
    }
}
