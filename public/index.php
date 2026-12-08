<?php

declare(strict_types=1);

require_once __DIR__ . '/../app/Helpers/HttpErrorHandling.php';
require_once __DIR__ . '/../bootstrap.php';
require_once APP_ROOT . '/app/Helpers/Validation.php';
require_once APP_ROOT . '/app/Helpers/Response.php';
require_once APP_ROOT . '/app/Helpers/CashCheckoutAccess.php';
require_once APP_ROOT . '/app/Models/User.php';
require_once APP_ROOT . '/app/Services/AuthenticationService.php';
require_once APP_ROOT . '/app/Services/StoreInformationService.php';
require_once APP_ROOT . '/app/Services/SmtpEmailService.php';
require_once APP_ROOT . '/app/Services/PasswordRecoveryQueue.php';
require_once APP_ROOT . '/app/Services/PasswordRecoveryService.php';
require_once APP_ROOT . '/app/Middleware/AuthMiddleware.php';
require_once APP_ROOT . '/app/Middleware/RoleMiddleware.php';
require_once APP_ROOT . '/app/Controllers/AuthController.php';
require_once APP_ROOT . '/app/Controllers/PasswordRecoveryController.php';
require_once APP_ROOT . '/app/Controllers/DashboardController.php';
require_once APP_ROOT . '/app/Models/Catalog.php';
require_once APP_ROOT . '/app/Models/Inventory.php';
require_once APP_ROOT . '/app/Services/StockAvailabilityService.php';
require_once APP_ROOT . '/app/Services/InventoryDeductionService.php';
require_once APP_ROOT . '/app/Services/CashierOrderService.php';
require_once APP_ROOT . '/app/Services/CashierPaymentService.php';
require_once APP_ROOT . '/app/Services/PaymentHistoryService.php';
require_once APP_ROOT . '/app/Services/SalesReportService.php';
require_once APP_ROOT . '/app/Services/ProductImageUploadService.php';
require_once APP_ROOT . '/app/Controllers/ManagementController.php';
require_once APP_ROOT . '/app/Controllers/CashierController.php';
require_once APP_ROOT . '/app/Controllers/CashCheckoutController.php';
require_once APP_ROOT . '/app/Controllers/PosTaxController.php';
require_once APP_ROOT . '/app/Controllers/PaymentHistoryController.php';
require_once APP_ROOT . '/app/Controllers/GCashCheckoutController.php';
require_once APP_ROOT . '/app/Controllers/GCashSettingsController.php';
require_once APP_ROOT . '/app/Controllers/SalesReportController.php';
require_once APP_ROOT . '/app/Services/AdminSettingsService.php';
require_once APP_ROOT . '/app/Services/AdminProfileService.php';
require_once APP_ROOT . '/app/Controllers/AdminSettingsController.php';
require_once APP_ROOT . '/app/Controllers/CashierProfileController.php';

require_once APP_ROOT . '/app/Controllers/PublicHomeController.php';

$routeMap = require APP_ROOT . '/routes/web.php';

$normalizedPath = DeploymentUrl::requestPath((string)($_SERVER['REQUEST_URI'] ?? '/'), APP_BASE_URL);

$route = $normalizedPath === null ? null : ($routeMap[$normalizedPath] ?? null);

if ($route === null) {
    http_response_code(404);
    echo 'Page not found.';
    exit;
}

if ($normalizedPath === '/login/process' && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('/login');
}

$controllerName = $route['controller'];
$methodName = $route['method'];

$controller = new $controllerName();
$controller->$methodName();
