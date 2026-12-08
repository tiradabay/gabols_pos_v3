<?php
declare(strict_types=1);

final class SalesReportController
{
    public function index(): void
    {
        RoleMiddleware::requireAccess();
        header('Cache-Control: no-store, private');
        header('X-Content-Type-Options: nosniff');
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
            header('Allow: GET'); http_response_code(405); exit('Method not allowed.');
        }
        $adminId = (int)($_SESSION['user_id'] ?? 0);
        UserAccess::requirePermission($adminId, 'reports');
        $title = 'Sales Report';
        $error = '';
        $report = null;
        try { $report = SalesReportService::report($adminId, $_GET); }
        catch (InvalidArgumentException $e) { http_response_code(400); $error = $e->getMessage(); }
        $filters = $report['filters'] ?? SalesReportService::scopedFilters($adminId, []);
        require APP_ROOT . '/app/Views/admin/sales_report.php';
    }
}
