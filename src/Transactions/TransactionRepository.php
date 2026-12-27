<?php

namespace PlacetoPay\PaymentMethod\Transactions;

use RuntimeException;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

/**
 * Reads and writes the attempts of TransactionsTable. Dates are saved and returned in UTC.
 */
class TransactionRepository
{
    const COLUMNS = [
        'type',
        'request_id',
        'internal_reference',
        'order_id',
        'user_id',
        'reference',
        'amount',
        'currency',
        'status',
        'message',
        'authorization_code',
        'payment_method',
        'franchise',
        'last_digits',
        'installments',
        'environment',
        'token_id',
        'response',
    ];

    const PER_PAGE = 20;

    public function insert(array $data): int
    {
        global $wpdb;

        $now = current_time('mysql', true);
        $row = array_merge($this->only($data), ['created_at' => $now, 'updated_at' => $now]);

        if ($wpdb->insert(TransactionsTable::name(), $row) === false) {
            throw new RuntimeException($wpdb->last_error ?: 'The transaction could not be inserted.');
        }

        return (int) $wpdb->insert_id;
    }

    public function update(int $id, array $data): void
    {
        global $wpdb;

        $updated = $wpdb->update(
            TransactionsTable::name(),
            array_merge($this->only($data), ['updated_at' => current_time('mysql', true)]),
            ['id' => $id]
        );

        if ($updated === false) {
            throw new RuntimeException($wpdb->last_error ?: 'The transaction could not be updated.');
        }
    }

    public function find(int $id): ?array
    {
        global $wpdb;

        $row = $wpdb->get_row(
            $wpdb->prepare('SELECT * FROM ' . TransactionsTable::name() . ' WHERE id = %d', $id),
            ARRAY_A
        );

        return $row ? $this->cast($row) : null;
    }

    public function findByRequestId(int $requestId): ?array
    {
        global $wpdb;

        $row = $wpdb->get_row(
            $wpdb->prepare('SELECT * FROM ' . TransactionsTable::name() . ' WHERE request_id = %d', $requestId),
            ARRAY_A
        );

        return $row ? $this->cast($row) : null;
    }

    public function findEnrollment(string $reference, int $userId): ?array
    {
        global $wpdb;

        $row = $wpdb->get_row(
            $wpdb->prepare(
                'SELECT * FROM ' . TransactionsTable::name() . ' WHERE type = %s AND reference = %s AND user_id = %d ORDER BY id DESC LIMIT 1',
                TransactionRecorder::TYPE_SUBSCRIPTION,
                $reference,
                $userId
            ),
            ARRAY_A
        );

        return $row ? $this->cast($row) : null;
    }

    /**
     * Attempts of an order, newest first.
     */
    public function forOrder(int $orderId): array
    {
        global $wpdb;

        $rows = $wpdb->get_results(
            $wpdb->prepare('SELECT * FROM ' . TransactionsTable::name() . ' WHERE order_id = %d ORDER BY id DESC', $orderId),
            ARRAY_A
        );

        return array_map([$this, 'cast'], $rows ?: []);
    }

    /**
     * @param array{search?: string, status?: string, environment?: string, type?: string, from?: string, to?: string} $filters
     *        `from` and `to` are dates (Y-m-d) in UTC.
     * @return array{items: array[], total: int, page: int, pages: int}
     */
    public function search(array $filters, int $page = 1, int $perPage = self::PER_PAGE): array
    {
        global $wpdb;

        $where = ['1=1'];
        $values = [];

        foreach (['status', 'environment', 'type'] as $column) {
            if (!empty($filters[$column])) {
                $where[] = "{$column} = %s";
                $values[] = $filters[$column];
            }
        }

        if (!empty($filters['from'])) {
            $where[] = 'created_at >= %s';
            $values[] = $filters['from'] . ' 00:00:00';
        }

        if (!empty($filters['to'])) {
            $where[] = 'created_at <= %s';
            $values[] = $filters['to'] . ' 23:59:59';
        }

        $search = trim((string) ($filters['search'] ?? ''));

        if ($search !== '') {
            $conditions = ['reference = %s', 'authorization_code = %s'];
            array_push($values, $search, $search);

            if (ctype_digit($search)) {
                array_push($conditions, 'order_id = %d', 'request_id = %d', 'internal_reference = %d');
                array_push($values, (int) $search, (int) $search, (int) $search);
            }

            $where[] = '(' . implode(' OR ', $conditions) . ')';
        }

        $table = TransactionsTable::name();
        $whereSql = implode(' AND ', $where);
        $page = max(1, $page);
        $perPage = max(1, min(100, $perPage));

        $countSql = "SELECT COUNT(*) FROM {$table} WHERE {$whereSql}";
        $total = (int) $wpdb->get_var($values ? $wpdb->prepare($countSql, $values) : $countSql);

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM {$table} WHERE {$whereSql} ORDER BY id DESC LIMIT %d OFFSET %d",
                array_merge($values, [$perPage, ($page - 1) * $perPage])
            ),
            ARRAY_A
        );

        return [
            'items' => array_map([$this, 'cast'], $rows ?: []),
            'total' => $total,
            'page' => $page,
            'pages' => (int) ceil($total / $perPage),
        ];
    }

    private function only(array $data): array
    {
        $row = array_intersect_key($data, array_flip(self::COLUMNS));

        if (isset($row['message'])) {
            $row['message'] = mb_substr((string) $row['message'], 0, 255);
        }

        if (isset($row['response']) && is_array($row['response'])) {
            $row['response'] = wp_json_encode($row['response']);
        }

        return $row;
    }

    private function cast(array $row): array
    {
        foreach (['id', 'request_id', 'internal_reference', 'order_id', 'user_id', 'installments', 'token_id'] as $column) {
            $row[$column] = $row[$column] === null ? null : (int) $row[$column];
        }

        $row['amount'] = (float) $row['amount'];
        $row['response'] = $row['response'] ? json_decode($row['response'], true) : null;

        return $row;
    }
}
