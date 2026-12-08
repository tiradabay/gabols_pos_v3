<?php

declare(strict_types=1);

require_once __DIR__ . '/../Services/PublicCatalogService.php';
require_once __DIR__ . '/../Services/StoreInformationService.php';

final class PublicHomeController
{
    public function index(): void
    {
        if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
            header('Allow: GET, HEAD');
            http_response_code(405);
            echo 'This page is read-only.';
            return;
        }
        header('Cache-Control: no-store');
        $catalogError = false;
        try {
            $catalog = PublicCatalogService::menu();
        } catch (Throwable $exception) {
            error_log('Public catalog unavailable: ' . $exception->getMessage());
            $catalogError = true;
            $catalog = ['products' => [], 'categories' => [], 'featured' => [], 'best_sellers' => false];
        }
        $store = StoreInformationService::receiptInformation();
        $search = is_string($_GET['search'] ?? null) ? mb_substr(trim($_GET['search']), 0, 100) : '';
        $category = is_string($_GET['category'] ?? null) && ctype_digit($_GET['category'])
            ? (int) $_GET['category'] : 0;
        if (!in_array($category, array_map('intval', array_column($catalog['categories'], 'id')), true)) {
            $category = 0;
        }
        $matches = static fn(array $product): bool =>
            ($category === 0 || $product['category_id'] === $category)
            && ($search === '' || mb_stripos($product['name'] . ' ' . $product['category'] . ' ' . $product['description'], $search) !== false);
        require APP_ROOT . '/app/Views/public/home.php';
    }
}
