<?php
declare(strict_types=1);

require_once __DIR__ . '/IngredientCostService.php';
require_once __DIR__ . '/PaymentTimestamp.php';

final class SalesReportService
{
    private const PAID_AT = PaymentTimestamp::SQL;

    public static function filters(array $input, ?DateTimeImmutable $now = null): array
    {
        $tz = new DateTimeZone(PaymentTimestamp::TIMEZONE);
        $today = ($now ?? new DateTimeImmutable('now', $tz))->setTimezone($tz)->setTime(0, 0);
        $values = [];
        foreach (['period', 'date_from', 'date_to', 'cashier_id', 'method'] as $key) {
            $value = $input[$key] ?? '';
            if (!is_string($value)) { throw new InvalidArgumentException('Invalid sales report filter.'); }
            $values[$key] = trim($value);
        }
        if ($values['period'] === '') {
            $values['period'] = $values['date_from'] !== '' || $values['date_to'] !== '' ? 'custom' : 'today';
        }
        switch ($values['period']) {
            case 'today': $from = $to = $today; break;
            case 'week':
                $from = $today->sub(new DateInterval('P' . ((int)$today->format('N') - 1) . 'D'));
                $to = $from->modify('+6 days');
                break;
            case 'month':
                $from = $today->modify('first day of this month');
                $to = $today->modify('last day of this month');
                break;
            case 'custom':
                $from = self::date($values['date_from'], $tz);
                $to = self::date($values['date_to'], $tz);
                break;
            default: throw new InvalidArgumentException('Choose Today, This week, This month, or a custom range.');
        }
        if ($from > $to) { throw new InvalidArgumentException('The start date must be on or before the end date.'); }
        $end = $to->modify('+1 day');
        if (strlen($end->format('Y')) !== 4) { throw new InvalidArgumentException('The end date exceeds the supported range.'); }
        if ($values['cashier_id'] !== '' && (filter_var($values['cashier_id'], FILTER_VALIDATE_INT) === false
            || (int)$values['cashier_id'] < 1)) {
            throw new InvalidArgumentException('Choose a valid cashier.');
        }
        if (!in_array($values['method'], ['', 'Cash', 'GCash'], true)) {
            throw new InvalidArgumentException('Choose a valid payment method.');
        }
        return ['period' => $values['period'], 'date_from' => $from->format('Y-m-d'),
            'date_to' => $to->format('Y-m-d'), 'cashier_id' => $values['cashier_id'], 'method' => $values['method'],
            'start_at' => $from->format('Y-m-d H:i:s'), 'end_exclusive' => $end->format('Y-m-d H:i:s')];
    }

    private static function date(string $value, DateTimeZone $tz): DateTimeImmutable
    {
        if (!preg_match('/^[1-9][0-9]{3}-[0-9]{2}-[0-9]{2}$/D', $value)) {
            throw new InvalidArgumentException('Choose both report dates in YYYY-MM-DD format.');
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, $tz);
        if (!$date || $date->format('Y-m-d') !== $value) {
            throw new InvalidArgumentException('Choose valid report dates.');
        }
        return $date;
    }

    private static function admin(PDO $pdo, int $adminId): void
    {
        UserAccess::requirePermission($adminId, ['reports','dashboard']);
    }

    /** Record ownership comes from the current database relationship, never a request filter. */
    public static function scopedFilters(int $viewerId, array $input, ?DateTimeImmutable $now = null): array
    {
        $account = UserAccess::requirePermission($viewerId, ['reports','dashboard']);
        if (!UserAccess::hasAllRecords($account)) { $input['cashier_id'] = (string)$viewerId; }
        return self::filters($input, $now);
    }

    /** One consistent, read-only snapshot; timestamp conversion is scoped to this connection. */
    private static function read(PDO $pdo, callable $callback): array
    {
        return PaymentTimestamp::inManila($pdo, static function () use ($pdo, $callback): array {
            $ownsTransaction = !$pdo->inTransaction();
            try {
                if ($ownsTransaction) {
                    $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
                    $pdo->beginTransaction();
                }
                $result = $callback();
                if ($ownsTransaction) { $pdo->commit(); }
                return $result;
            } catch (Throwable $e) {
                if ($ownsTransaction && $pdo->inTransaction()) { $pdo->rollBack(); }
                throw $e;
            }
        });
    }

    /** Canonical successful payment per Paid order; no detail joins at payment grain. */
    private static function source(array $filters): array
    {
        $where = ["p.status = 'Successful'", "o.status = 'Paid'",
            "NOT EXISTS (SELECT 1 FROM cashier_payments earlier
                WHERE earlier.order_id = p.order_id
                  AND EXISTS (SELECT 1 FROM users earlier_operator
                      WHERE earlier_operator.id = earlier.cashier_id)
                  AND earlier.status = 'Successful' AND earlier.id < p.id)",
            self::PAID_AT . ' >= :start_at', self::PAID_AT . ' < :end_at'];
        $parameters = ['start_at' => $filters['start_at'], 'end_at' => $filters['end_exclusive']];
        if ($filters['cashier_id'] !== '') {
            $where[] = 'p.cashier_id = :cashier_id';
            $parameters['cashier_id'] = (int)$filters['cashier_id'];
        }
        if ($filters['method'] !== '') {
            $where[] = 'p.method = :method';
            $parameters['method'] = $filters['method'];
        }
        // Historical inclusion follows saved order/payment facts, never the operator's current role.
        // Preserve the creator on the order and report the actual payment operator.
        return ['from' => "FROM cashier_payments p
            INNER JOIN users u ON u.id = p.cashier_id
            INNER JOIN cashier_orders o ON o.id = p.order_id",
            'where' => 'WHERE ' . implode(' AND ', $where), 'parameters' => $parameters];
    }

    private static function rows(PDO $pdo, array $source, string $select, string $joins = '', string $tail = ''): array
    {
        $q = $pdo->prepare($select . ' ' . $source['from'] . ' ' . $joins . ' ' . $source['where'] . ' ' . $tail);
        $q->execute($source['parameters']);
        return $q->fetchAll();
    }

    private static function totals(PDO $pdo, array $source): array
    {
        $result = self::rows($pdo, $source,
            'SELECT COUNT(*) AS paid_transactions, COALESCE(SUM(p.amount), 0.00) AS gross_sales,
                COALESCE(SUM(o.subtotal), 0.00) AS subtotal, COALESCE(SUM(o.tax_amount), 0.00) AS tax,
                COALESCE(SUM(o.total), 0.00) AS stored_total,
                CAST(COALESCE(ROUND(AVG(p.amount), 2), 0) AS DECIMAL(24,2)) AS average_transaction,
                COALESCE(SUM(CASE WHEN o.total <> o.subtotal + o.tax_amount OR p.amount <> o.total
                    THEN 1 ELSE 0 END), 0) AS inconsistent_transactions')[0];
        $result['paid_transactions'] = (int)$result['paid_transactions'];
        $result['inconsistent_transactions'] = (int)$result['inconsistent_transactions'];
        return $result;
    }

    private static function itemJoins(): string
    {
        return 'INNER JOIN cashier_order_items i ON i.order_id = o.id
            LEFT JOIN product_variants v ON v.id = i.variant_id
            LEFT JOIN products pr ON pr.id = v.product_id';
    }

    private static function products(PDO $pdo, array $source, ?int $limit = null): array
    {
        return self::rows($pdo, $source,
            'SELECT v.product_id, COALESCE(pr.name, i.product_name_snapshot) AS product_name,
                SUM(i.quantity) AS quantity, SUM(i.line_total) AS item_sales', self::itemJoins(),
            'GROUP BY v.product_id, COALESCE(pr.name, i.product_name_snapshot)
             ORDER BY quantity DESC, item_sales DESC, product_name, v.product_id' . ($limit === null ? '' : ' LIMIT ' . $limit));
    }

    private static function byDate(PDO $pdo, array $source): array
    {
        return self::rows($pdo, $source,
            'SELECT DATE(' . self::PAID_AT . ') AS sale_date, COUNT(*) AS paid_transactions,
                SUM(o.subtotal) AS subtotal, SUM(o.tax_amount) AS tax, SUM(p.amount) AS gross_sales', '',
            'GROUP BY sale_date ORDER BY sale_date DESC');
    }

    private static function recent(PDO $pdo, array $source): array
    {
        return self::rows($pdo, $source,
            'SELECT p.id AS payment_id, p.order_id, o.order_reference, u.full_name AS cashier_name,
                p.method, p.amount, ' . self::PAID_AT . ' AS paid_at', '',
            'ORDER BY paid_at DESC, p.id DESC LIMIT 5');
    }

    /** One claim per paid order; no recipe/current-cost joins in historical profit. Admin callers only. */
    private static function profit(PDO $pdo, array $source): array
    {
        $row=self::rows($pdo,$source,
            'SELECT COUNT(*) AS paid_transactions, COALESCE(SUM(p.amount),0.00) AS revenue,
                COALESCE(SUM(CASE WHEN c.cost_recorded_at IS NULL OR c.ingredient_cost IS NULL THEN 1 ELSE 0 END),0) AS uncosted_transactions,
                COALESCE(SUM(c.ingredient_cost),0) AS known_ingredient_cost',
            'LEFT JOIN inventory_deduction_claims c ON c.order_reference=o.order_reference')[0];
        $missing=(int)$row['uncosted_transactions'];
        return ['revenue'=>$row['revenue'],'ingredient_cost'=>$missing===0?$row['known_ingredient_cost']:null,
            'gross_profit'=>$missing===0?bcsub($row['revenue'],$row['known_ingredient_cost'],15):null,
            'known_ingredient_cost'=>$row['known_ingredient_cost'],'uncosted_transactions'=>$missing,
            'paid_transactions'=>(int)$row['paid_transactions']];
    }

    public static function report(int $adminId, array $input, ?DateTimeImmutable $now = null): array
    {
        $pdo = get_db_connection();
        self::admin($pdo, $adminId);
        $filters = self::scopedFilters($adminId, $input, $now);
        $ownRecords = !UserAccess::hasAllRecords(UserAccess::requirePermission($adminId, 'reports'));
        return self::read($pdo, static function () use ($pdo, $filters, $ownRecords, $adminId): array {
            $source = self::source($filters);
            $summary = self::totals($pdo, $source);
            $itemSummary = self::rows($pdo, $source,
                'SELECT COALESCE(SUM(i.quantity), 0) AS quantity, COALESCE(SUM(i.line_total), 0.00) AS item_sales',
                'INNER JOIN cashier_order_items i ON i.order_id = o.id')[0];
            $summary['items_sold'] = (int)$itemSummary['quantity'];
            $summary['item_sales'] = $itemSummary['item_sales'];
            $products = self::products($pdo, $source);
            $methods = self::rows($pdo, $source,
                'SELECT p.method, COUNT(*) AS paid_transactions, SUM(p.amount) AS gross_sales', '',
                'GROUP BY p.method ORDER BY gross_sales DESC, p.method');
            $methodMap = [];
            foreach ($methods as $method) { $methodMap[$method['method']] = $method; }
            foreach (['Cash', 'GCash'] as $method) {
                $methodMap[$method] ??= ['method' => $method, 'paid_transactions' => 0, 'gross_sales' => '0.00'];
            }
            $cashiersQuery = $pdo->prepare("SELECT u.id, u.full_name, u.username FROM users u
                WHERE EXISTS (SELECT 1 FROM cashier_payments p INNER JOIN cashier_orders o
                    ON o.id = p.order_id
                    WHERE p.cashier_id = u.id AND p.status = 'Successful' AND o.status = 'Paid')
                ".($ownRecords ? ' AND u.id = ?' : '')." ORDER BY u.full_name, u.id");
            $cashiersQuery->execute($ownRecords ? [$adminId] : []); $cashiers = $cashiersQuery->fetchAll();
            return ['filters' => $filters, 'summary' => $summary, 'profit' => self::profit($pdo, $source), 'products' => $products,
                'top_products' => array_slice($products, 0, 5), 'methods' => array_values($methodMap), 'cashiers' => $cashiers,
                'by_date' => self::byDate($pdo, $source),
                'by_cashier' => self::rows($pdo, $source,
                    'SELECT u.id AS cashier_id, u.full_name AS cashier_name, COUNT(*) AS paid_transactions,
                        SUM(p.amount) AS gross_sales', '', 'GROUP BY u.id, u.full_name ORDER BY gross_sales DESC, u.id'),
                'variants' => self::rows($pdo, $source,
                    'SELECT v.product_id, COALESCE(pr.name, i.product_name_snapshot) AS product_name,
                        i.variant_id, i.size_snapshot AS size, i.flavor_snapshot AS flavor,
                        SUM(i.quantity) AS quantity, SUM(i.line_total) AS item_sales', self::itemJoins(),
                    'GROUP BY v.product_id, COALESCE(pr.name, i.product_name_snapshot), i.variant_id,
                        i.size_snapshot, i.flavor_snapshot ORDER BY quantity DESC, item_sales DESC, product_name, i.variant_id'),
                'recent' => self::recent($pdo, $source)];
        });
    }

    public static function dashboard(int $adminId, ?DateTimeImmutable $now = null, ?array $chartInput = null): array
    {
        $pdo = get_db_connection();
        self::admin($pdo, $adminId);
        $now ??= new DateTimeImmutable('now', new DateTimeZone(PaymentTimestamp::TIMEZONE));
        $todayFilters = self::scopedFilters($adminId, ['period' => 'today'], $now);
        $monthFilters = self::scopedFilters($adminId, ['period' => 'month'], $now);
        $trendStart = (new DateTimeImmutable($todayFilters['date_from'], new DateTimeZone(PaymentTimestamp::TIMEZONE)))->modify('-6 days');
        $trendFilters = self::scopedFilters($adminId, ['period' => 'custom', 'date_from' => $trendStart->format('Y-m-d'),
            'date_to' => $todayFilters['date_to']], $now);
        return self::read($pdo, static function () use ($pdo, $adminId, $now, $chartInput, $todayFilters, $monthFilters, $trendFilters, $trendStart): array {
            $today = self::source($todayFilters);
            $daily = array_column(self::byDate($pdo, self::source($trendFilters)), null, 'sale_date');
            $trend = [];
            for ($day = 0; $day < 7; $day++) {
                $date = $trendStart->modify('+' . $day . ' days')->format('Y-m-d');
                $row = $daily[$date] ?? ['sale_date' => $date, 'paid_transactions' => 0,
                    'subtotal' => '0.00', 'tax' => '0.00', 'gross_sales' => '0.00'];
                $row['paid_transactions'] = (int)$row['paid_transactions'];
                $trend[] = $row;
            }
            $result = ['today' => self::totals($pdo, $today),
                'month' => self::totals($pdo, self::source($monthFilters)),
                'top_products' => self::products($pdo, $today, 5), 'recent' => self::recent($pdo, $today),
                'sales_trend' => $trend, 'trend_from' => $trendFilters['date_from'], 'trend_to' => $trendFilters['date_to'],
                'date' => $todayFilters['date_from'], 'month_from' => $monthFilters['date_from'],
                'month_to' => $monthFilters['date_to']];
            // The page's KPIs and selectable cards share one read-only snapshot.
            if ($chartInput !== null) {
                $result['charts'] = self::dashboardCharts($adminId, $chartInput, $now);
                $profitPeriod = in_array($chartInput['profit_period'] ?? null, ['today','week','month'], true) ? $chartInput['profit_period'] : 'today';
                $profitFilters = self::scopedFilters($adminId, ['period' => $profitPeriod], $now);
                $result['profit'] = self::profit($pdo, self::source($profitFilters));
                $result['profit_filters'] = $profitFilters;
            }
            return $result;
        });
    }

    /** Dashboard-only periods reuse the canonical paid-payment and product aggregations. */
    public static function dashboardCharts(int $adminId, array $input = [], ?DateTimeImmutable $now = null): array
    {
        $pdo = get_db_connection();
        self::admin($pdo, $adminId);
        $account = UserAccess::requirePermission($adminId, ['reports','dashboard']);
        return self::dashboardChartData($pdo, $input, $now, UserAccess::hasAllRecords($account) ? null : $adminId);
    }

    /** Shared calendar periods and paid aggregations; only trusted callers supply account scope. */
    private static function dashboardChartData(PDO $pdo, array $input, ?DateTimeImmutable $now, ?int $cashierId = null): array
    {
        $now ??= new DateTimeImmutable('now', new DateTimeZone(PaymentTimestamp::TIMEZONE));
        // Only dashboard period choices are accepted; account IDs and arbitrary dates are ignored.
        $periods = ['today', 'yesterday', 'week', 'month'];
        $trendPeriod = in_array($input['trend_period'] ?? null, $periods, true) ? $input['trend_period'] : 'week';
        $productsPeriod = in_array($input['products_period'] ?? null, $periods, true) ? $input['products_period'] : 'week';
        $periodFilters = static function (string $period) use ($now, $cashierId): array {
            $scope = $cashierId === null ? [] : ['cashier_id' => (string)$cashierId];
            if ($period !== 'yesterday') return self::filters(['period' => $period] + $scope, $now);
            $yesterday = $now->setTimezone(new DateTimeZone(PaymentTimestamp::TIMEZONE))->setTime(0, 0)->modify('-1 day')->format('Y-m-d');
            return self::filters(['period' => 'custom', 'date_from' => $yesterday, 'date_to' => $yesterday] + $scope, $now);
        };
        $trendFilters = $periodFilters($trendPeriod);
        $productFilters = $periodFilters($productsPeriod);
        return self::read($pdo, static function () use ($pdo, $trendPeriod, $productsPeriod, $trendFilters, $productFilters, $cashierId): array {
            $daily = array_column(self::byDate($pdo, self::source($trendFilters)), null, 'sale_date');
            $tz = new DateTimeZone(PaymentTimestamp::TIMEZONE);
            $dates = new DatePeriod(new DateTimeImmutable($trendFilters['date_from'], $tz),
                new DateInterval('P1D'), new DateTimeImmutable($trendFilters['end_exclusive'], $tz));
            $trend = [];
            foreach ($dates as $day) {
                $date = $day->format('Y-m-d');
                $trend[] = ['sale_date' => $date, 'gross_sales' => $daily[$date]['gross_sales'] ?? '0.00',
                    'paid_transactions' => (int)($daily[$date]['paid_transactions'] ?? 0)];
            }
            $products = self::products($pdo, self::source($productFilters), 5);
            // Load image metadata after aggregation, so it cannot multiply quantities or amounts.
            $ids = array_values(array_unique(array_filter(array_map(static fn($p) => (int)$p['product_id'], $products))));
            $images = [];
            if ($ids && $cashierId === null) {
                $query = $pdo->prepare('SELECT id, image_path FROM products WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
                $query->execute($ids);
                $images = $query->fetchAll(PDO::FETCH_KEY_PAIR);
            }
            foreach ($products as &$product) {
                $product['image_path'] = (string)($images[(int)$product['product_id']] ?? '');
            }
            unset($product);
            return ['trend_period' => $trendPeriod, 'products_period' => $productsPeriod,
                'trend_filters' => $trendFilters, 'product_filters' => $productFilters,
                'sales_trend' => $trend, 'top_products' => $products];
        });
    }

    /** The caller supplies only the authenticated session account, never a request filter. */
    public static function cashierDashboard(int $cashierId, ?DateTimeImmutable $now = null, ?array $chartInput = null): array
    {
        $pdo = get_db_connection();
        UserAccess::requirePermission($cashierId, 'dashboard');
        $now ??= new DateTimeImmutable('now', new DateTimeZone(PaymentTimestamp::TIMEZONE));
        $todayFilters = self::filters(['period' => 'today', 'cashier_id' => (string)$cashierId], $now);
        $trendStart = (new DateTimeImmutable($todayFilters['date_from'], new DateTimeZone(PaymentTimestamp::TIMEZONE)))->modify('-6 days');
        $trendFilters = self::filters(['period' => 'custom', 'cashier_id' => (string)$cashierId,
            'date_from' => $trendStart->format('Y-m-d'), 'date_to' => $todayFilters['date_to']], $now);
        return self::read($pdo, static function () use ($pdo, $cashierId, $todayFilters, $trendFilters, $trendStart, $chartInput, $now): array {
            $todaySource = self::source($todayFilters);
            $today = self::totals($pdo, $todaySource);
            $itemCount = self::rows($pdo, $todaySource, 'SELECT COALESCE(SUM(i.quantity), 0) AS quantity',
                'INNER JOIN cashier_order_items i ON i.order_id = o.id')[0];
            $today['items_sold'] = (int)$itemCount['quantity'];
            $daily = array_column(self::byDate($pdo, self::source($trendFilters)), null, 'sale_date');
            $trend = [];
            for ($day = 0; $day < 7; $day++) {
                $date = $trendStart->modify('+' . $day . ' days')->format('Y-m-d');
                $trend[] = ['sale_date' => $date, 'gross_sales' => $daily[$date]['gross_sales'] ?? '0.00',
                    'paid_transactions' => (int)($daily[$date]['paid_transactions'] ?? 0)];
            }
            $pending = $pdo->prepare("SELECT COUNT(*) FROM cashier_orders WHERE cashier_id = ? AND status = 'Pending'");
            $pending->execute([$cashierId]);
            $result = ['today' => $today, 'pending_orders' => (int)$pending->fetchColumn(),
                'top_products' => self::products($pdo, $todaySource, 5), 'sales_trend' => $trend,
                'date' => $todayFilters['date_from'], 'trend_from' => $trendFilters['date_from'],
                'trend_to' => $trendFilters['date_to']];
            if ($chartInput !== null) {
                $result['charts'] = self::dashboardChartData($pdo, $chartInput, $now, $cashierId);
            }
            return $result;
        });
    }

    /** Format SQL decimal amounts without converting money through floating point. */
    public static function money(string $value): string
    {
        if (!preg_match('/^\d+(?:\.\d{1,2})?$/D', $value)) { throw new InvalidArgumentException('Invalid report amount.'); }
        [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '');
        return '₱' . preg_replace('/\B(?=(\d{3})+(?!\d))/', ',', $whole) . '.' . str_pad($fraction, 2, '0');
    }
}
