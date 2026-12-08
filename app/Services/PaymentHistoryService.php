<?php
declare(strict_types=1);

require_once __DIR__ . '/PaymentTimestamp.php';

final class PaymentHistoryService
{
    private const PAGE_SIZE = 25;

    public static function filters(array $input, bool $isAdmin): array
    {
        $filters = [];
        foreach (['q', 'date_from', 'date_to', 'method', 'cashier_id', 'page', 'view'] as $key) {
            $value = $input[$key] ?? '';
            if (!is_string($value)) {
                throw new InvalidArgumentException('Invalid payment history filter.');
            }
            $filters[$key] = trim($value);
        }
        if (mb_strlen($filters['q']) > 100) {
            throw new InvalidArgumentException('Search must be 100 characters or fewer.');
        }
        foreach (['date_from', 'date_to'] as $key) {
            if ($filters[$key] === '') { continue; }
            if (!preg_match('/^[1-9][0-9]{3}-[0-9]{2}-[0-9]{2}$/D', $filters[$key])) {
                throw new InvalidArgumentException('Choose a valid date in YYYY-MM-DD format.');
            }
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $filters[$key], new DateTimeZone(PaymentTimestamp::TIMEZONE));
            if (!$date || $date->format('Y-m-d') !== $filters[$key]) {
                throw new InvalidArgumentException('Choose a valid date in YYYY-MM-DD format.');
            }
        }
        if ($filters['date_to'] !== '' && strlen((new DateTimeImmutable($filters['date_to'], new DateTimeZone(PaymentTimestamp::TIMEZONE)))->modify('+1 day')->format('Y')) !== 4) {
            throw new InvalidArgumentException('The end date exceeds the supported range.');
        }
        if ($filters['date_from'] !== '' && $filters['date_to'] !== ''
            && $filters['date_from'] > $filters['date_to']) {
            throw new InvalidArgumentException('The start date must be on or before the end date.');
        }
        if (!in_array($filters['method'], ['', 'Cash', 'GCash'], true)) {
            throw new InvalidArgumentException('Choose a valid payment method.');
        }
        if ($filters['view'] === '') { $filters['view'] = 'active'; }
        if (!in_array($filters['view'], ['active', 'archived', 'all'], true)) {
            throw new InvalidArgumentException('Choose Active, Archived, or All payments.');
        }
        // A cashier cannot widen their scope through the query string.
        $filters['cashier_id'] = $isAdmin ? $filters['cashier_id'] : '';
        if ($filters['cashier_id'] !== '' && (filter_var($filters['cashier_id'], FILTER_VALIDATE_INT) === false
            || (int)$filters['cashier_id'] < 1)) {
            throw new InvalidArgumentException('Choose a valid cashier.');
        }
        if ($filters['page'] === '') { $filters['page'] = '1'; }
        if (!ctype_digit($filters['page']) || strlen($filters['page']) > 7
            || (int)$filters['page'] < 1 || (int)$filters['page'] > 1000000) {
            throw new InvalidArgumentException('Choose a valid history page.');
        }
        return $filters;
    }

    public static function search(int $viewerId, string $role, array $input): array
    {
        if ($viewerId < 1 || !in_array($role, ['admin', 'cashier'], true)) {
            throw new InvalidArgumentException('A valid payment history account is required.');
        }
        $pdo = get_db_connection();
        $account = UserAccess::requirePermission($viewerId, 'payments');
        if (UserAccess::workspace($account) !== $role) { throw new InvalidArgumentException('The requested record scope is not available.'); }
        $filters = self::filters($input, $role === 'admin');
        return PaymentTimestamp::inManila($pdo, static function () use ($pdo, $viewerId, $role, $filters): array {
            // Do not join order items here: multiple details must not multiply payments.
            // The saved payment links its operator and order; current roles only authorize the viewer.
            $from = " FROM cashier_payments p
                      INNER JOIN users u ON u.id = p.cashier_id
                      INNER JOIN cashier_orders o ON o.id = p.order_id";
            $where = ["p.status = 'Successful'", "o.status = 'Paid'"];
            if ($filters['view'] !== 'all') {
                $where[] = 'o.is_archived = ' . ($filters['view'] === 'archived' ? '1' : '0');
            }
            $parameters = [];
            if ($role === 'cashier') {
                $where[] = 'p.cashier_id = :viewer_id';
                $parameters['viewer_id'] = $viewerId;
            } elseif ($filters['cashier_id'] !== '') {
                $where[] = 'p.cashier_id = :cashier_id';
                $parameters['cashier_id'] = (int)$filters['cashier_id'];
            }
            if ($filters['q'] !== '') {
                // Escape LIKE wildcards so searching for a reference is literal.
                $like = '%' . strtr($filters['q'], ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
                $search = ["o.order_reference LIKE :order_reference ESCAPE '!'", "p.gcash_reference LIKE :payment_reference ESCAPE '!'"];
                $parameters['order_reference'] = $like;
                $parameters['payment_reference'] = $like;
                $id = ltrim($filters['q'], '#');
                if (ctype_digit($id)) {
                    $search[] = 'p.id = :payment_id';
                    $search[] = 'o.id = :order_id';
                    $parameters['payment_id'] = $id;
                    $parameters['order_id'] = $id;
                }
                $where[] = '(' . implode(' OR ', $search) . ')';
            }
            if ($filters['date_from'] !== '') {
                $where[] = PaymentTimestamp::SQL . ' >= :date_from';
                $parameters['date_from'] = $filters['date_from'] . ' 00:00:00';
            }
            if ($filters['date_to'] !== '') {
                $where[] = PaymentTimestamp::SQL . ' < :date_to';
                $parameters['date_to'] = (new DateTimeImmutable($filters['date_to'], new DateTimeZone(PaymentTimestamp::TIMEZONE)))->modify('+1 day')->format('Y-m-d H:i:s');
            }
            if ($filters['method'] !== '') {
                $where[] = 'p.method = :method';
                $parameters['method'] = $filters['method'];
            }
            $from .= ' WHERE ' . implode(' AND ', $where);
            $count = $pdo->prepare('SELECT COUNT(*)' . $from);
            $count->execute($parameters);
            $total = (int)$count->fetchColumn();
            $pages = max(1, (int)ceil($total / self::PAGE_SIZE));
            $page = min((int)$filters['page'], $pages);
            $offset = ($page - 1) * self::PAGE_SIZE;
            $query = $pdo->prepare(
                'SELECT p.id AS payment_id, p.order_id, o.order_reference, ' . PaymentTimestamp::SQL . ' AS paid_at,
                        p.cashier_id, u.full_name AS cashier_name, p.method, p.gcash_reference,
                        o.subtotal, o.tax_amount, p.amount AS total, p.cash_received, p.change_due,
                        p.status AS payment_status, o.is_archived, o.archived_at'
                . $from . ' ORDER BY paid_at DESC, p.id DESC LIMIT ' . self::PAGE_SIZE . ' OFFSET ' . $offset
            );
            $query->execute($parameters);
            $cashiers = [];
            if ($role === 'admin') {
                // Include historical cashiers even when their account is now inactive.
                $cashiers = $pdo->query(
                    "SELECT u.id, u.full_name, u.username FROM users u
                     WHERE EXISTS (SELECT 1 FROM cashier_payments p
                        INNER JOIN cashier_orders o ON o.id = p.order_id
                        WHERE p.cashier_id = u.id AND p.status = 'Successful' AND o.status = 'Paid')
                     ORDER BY u.full_name, u.id"
                )->fetchAll();
            }
            return ['payments' => $query->fetchAll(), 'total' => $total, 'page' => $page,
                'pages' => $pages, 'page_size' => self::PAGE_SIZE, 'filters' => $filters, 'cashiers' => $cashiers];
        });
    }
}
