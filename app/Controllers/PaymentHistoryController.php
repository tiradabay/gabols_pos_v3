<?php
declare(strict_types=1);

require_once __DIR__ . '/../Services/PaidOrderArchiveService.php';

final class PaymentHistoryController
{
    public function admin(): void { $this->index('admin'); }
    public function cashier(): void { $this->index('cashier'); }

    private function index(string $role): void
    {
        RoleMiddleware::requireAccess();
        header('Cache-Control: no-store, private');
        header('X-Content-Type-Options: nosniff');
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
            header('Allow: GET');
            http_response_code(405);
            exit('Method not allowed.');
        }
        $viewerId = (int)($_SESSION['user_id'] ?? 0);
        UserAccess::requirePermission($viewerId, 'payments');
        $error = '';
        $historyPath = $role . '/payments';
        $title = 'Payment History';
        try {
            // Reject invalid filters before running bounded retention maintenance.
            PaymentHistoryService::filters($_GET, $role === 'admin');
            PaidOrderArchiveService::runDue(get_db_connection(), $viewerId, $role);
            $history = PaymentHistoryService::search($viewerId, $role, $_GET);
        } catch (InvalidArgumentException $exception) {
            http_response_code(400);
            $error = $exception->getMessage();
            // Show a clear filter error without silently returning unfiltered data.
            $history = ['payments' => [], 'total' => 0, 'page' => 1, 'pages' => 1, 'page_size' => 25,
                'filters' => PaymentHistoryService::filters([], $role === 'admin'), 'cashiers' => []];
        }
        require APP_ROOT . '/app/Views/payments/history.php';
    }
}
