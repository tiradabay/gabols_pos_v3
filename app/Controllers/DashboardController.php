<?php

declare(strict_types=1);

require_once __DIR__ . '/../Services/InventoryNotificationService.php';
require_once __DIR__ . '/../Services/AdminProfileService.php';

class DashboardController
{
    public function __construct(private ?AdminProfileService $adminProfileService = null) {}

    public function adminDashboard(): void
    {
        RoleMiddleware::requireAccess();
        header('Cache-Control: no-store, private');
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
            header('Allow: GET'); http_response_code(405); exit('Method not allowed.');
        }

        $user = User::findById((int) ($_SESSION['user_id'] ?? 0));
        if (!$user || (int)$user['is_active'] !== 1) {
            http_response_code(403); exit('An active Admin account is required.');
        }
        $dashboardNow = new DateTimeImmutable('now', new DateTimeZone('Asia/Manila'));
        $analytics = SalesReportService::dashboard((int)$user['id'], $dashboardNow, $_GET);
        $chartAnalytics = $analytics['charts'];
        // Read the same current-user profile used by Settings; query parameters never select a profile.
        $adminProfile = ['full_name'=>$user['full_name'], 'username'=>$user['username'], 'picture_token'=>null];
        try { $adminProfile = ($this->adminProfileService ?? new AdminProfileService())->load((int)$user['id']); }
        catch (Throwable $e) { error_log('Admin header profile unavailable: ' . get_class($e)); }
        $adminDisplayName = trim($adminProfile['full_name']) !== '' ? $adminProfile['full_name'] : $adminProfile['username'];
        $title = 'Admin Dashboard';
        $lowStock = Inventory::lowStock();
        $lowStockCount = count($lowStock);
        $inventoryNotifications = InventoryNotificationService::snapshot((int)$user['id'], $lowStock, $dashboardNow);

        require APP_ROOT . '/app/Views/admin/dashboard.php';
    }

    public function inventoryNotifications(): void
    {
        RoleMiddleware::requireAccess();
        header('Cache-Control: no-store, private');
        header('X-Content-Type-Options: nosniff');
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
            header('Allow: GET');
            render_json(['error' => 'Method not allowed.'], 405);
        }
        try {
            render_json(InventoryNotificationService::snapshot((int)($_SESSION['user_id'] ?? 0)));
        } catch (InvalidArgumentException $e) {
            render_json(['error' => 'An active Admin account is required.'], 403);
        } catch (Throwable $e) {
            error_log('Inventory notifications unavailable: ' . get_class($e));
            render_json(['error' => 'Inventory notifications are temporarily unavailable.'], 500);
        }
    }

    public function cashierDashboard(): void
    {
        RoleMiddleware::requireAccess();
        header('Cache-Control: no-store, private');
        header('X-Content-Type-Options: nosniff');
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
            header('Allow: GET'); http_response_code(405); exit('Method not allowed.');
        }

        $user = User::findById((int) ($_SESSION['user_id'] ?? 0));
        if (!$user || (int)$user['is_active'] !== 1) {
            http_response_code(403); exit('An active Cashier account is required.');
        }
        // Ignore cashier/user IDs and date filters supplied in the URL. Scope comes from this session.
        $analytics = SalesReportService::cashierDashboard((int)$user['id'], null, $_GET);
        $chartAnalytics = $analytics['charts'];
        $cashierProfile = ['full_name'=>$user['full_name'], 'username'=>$user['username'], 'picture_token'=>null];
        try { $cashierProfile = (new AdminProfileService())->load((int)$user['id']); }
        catch (Throwable $e) { error_log('Cashier header profile unavailable: ' . get_class($e)); }
        $title = 'Cashier Dashboard';
        $pendingOrderCount = $analytics['pending_orders'];
        $recentOrders = CashierOrderService::recentOrders((int)$user['id']);

        require APP_ROOT . '/app/Views/cashier/dashboard.php';
    }
}
