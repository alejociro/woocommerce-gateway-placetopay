<?php

namespace PlacetoPay\PaymentMethod\Admin;

use Automattic\WooCommerce\Utilities\OrderUtil;
use PlacetoPay\PaymentMethod\Transactions\TransactionRecorder;
use PlacetoPay\PaymentMethod\Transactions\TransactionRepository;
use PlacetoPay\PlacetoPaySdk\Enums\StatusType;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

/**
 * The attempts of the transactions table as the admin page and the order show them: dates in the time zone of
 * the store, formatted amounts and translated statuses.
 */
class TransactionsView
{
    /**
     * Group of each status, the color of its badge.
     */
    const STATUS_GROUPS = [
        'APPROVED' => 'ok',
        'APPROVED_PARTIAL' => 'warning',
        'PENDING' => 'warning',
        'PENDING_VALIDATION' => 'warning',
        'PENDING_CONFIRMATION' => 'warning',
        'OK' => 'warning',
        'REFUNDED' => 'info',
        'REJECTED' => 'error',
        'FAILED' => 'error',
        'ERROR' => 'error',
        'PARTIAL_EXPIRED' => 'error',
        TransactionRecorder::STATUS_NOT_CREATED => 'error',
    ];

    /**
     * @var TransactionRepository
     */
    private $transactions;

    /**
     * @var array<string, string>
     */
    private $environments;

    public function __construct(TransactionRepository $transactions, array $environments)
    {
        $this->transactions = $transactions;
        $this->environments = $environments;
    }

    public static function statusLabels(): array
    {
        return [
            StatusType::APPROVED->value => __('Approved', 'woocommerce-gateway-translations'),
            StatusType::APPROVED_PARTIAL->value => __('Partially approved', 'woocommerce-gateway-translations'),
            StatusType::PENDING->value => __('Pending', 'woocommerce-gateway-translations'),
            StatusType::PENDING_VALIDATION->value => __('In validation', 'woocommerce-gateway-translations'),
            StatusType::REJECTED->value => __('Rejected', 'woocommerce-gateway-translations'),
            StatusType::REFUNDED->value => __('Refunded', 'woocommerce-gateway-translations'),
            StatusType::FAILED->value => __('Failed', 'woocommerce-gateway-translations'),
            StatusType::ERROR->value => __('Error', 'woocommerce-gateway-translations'),
            TransactionRecorder::STATUS_NOT_CREATED => __('Not created', 'woocommerce-gateway-translations'),
        ];
    }

    public static function typeLabels(): array
    {
        return [
            TransactionRecorder::TYPE_PAYMENT => __('Payment', 'woocommerce-gateway-translations'),
            TransactionRecorder::TYPE_COLLECT => __('Saved card payment', 'woocommerce-gateway-translations'),
            TransactionRecorder::TYPE_SUBSCRIPTION => __('Card enrollment', 'woocommerce-gateway-translations'),
        ];
    }

    public function search(array $filters, int $page): array
    {
        $result = $this->transactions->search($filters, $page);
        $result['items'] = array_map([$this, 'present'], $result['items']);

        return $result;
    }

    public function forOrder(int $orderId): array
    {
        return array_map([$this, 'present'], $this->transactions->forOrder($orderId));
    }

    public function present(array $transaction): array
    {
        $labels = self::statusLabels();
        $user = $transaction['user_id'] ? get_userdata($transaction['user_id']) : null;
        $created = strtotime($transaction['created_at'] . ' UTC');
        $updated = strtotime($transaction['updated_at'] . ' UTC');

        return [
            'id' => $transaction['id'],
            'type' => $transaction['type'],
            'typeLabel' => self::typeLabels()[$transaction['type']] ?? $transaction['type'],
            'customer' => $user ? $user->user_email : '',
            'date' => $created ? wp_date('Y-m-d H:i:s', $created) : $transaction['created_at'],
            'updated' => $updated ? wp_date('Y-m-d H:i:s', $updated) : $transaction['updated_at'],
            'orderId' => $transaction['order_id'],
            'orderUrl' => $transaction['order_id'] ? $this->orderUrl($transaction['order_id']) : '',
            'reference' => $transaction['reference'],
            'requestId' => $transaction['request_id'],
            'internalReference' => $transaction['internal_reference'],
            'amount' => $transaction['type'] === TransactionRecorder::TYPE_SUBSCRIPTION ? '' : $this->amount($transaction['amount'], $transaction['currency']),
            'status' => $transaction['status'],
            'statusLabel' => $labels[$transaction['status']] ?? $transaction['status'],
            'statusGroup' => self::STATUS_GROUPS[$transaction['status']] ?? 'info',
            'message' => $transaction['message'],
            'authorization' => $transaction['authorization_code'],
            'paymentMethod' => $transaction['payment_method'],
            'franchise' => $transaction['franchise'],
            'lastDigits' => $transaction['last_digits'],
            'installments' => $transaction['installments'],
            'environment' => $transaction['environment'],
            'environmentLabel' => $this->environments[$transaction['environment']] ?? $transaction['environment'],
            'response' => $transaction['response'],
        ];
    }

    private function amount(float $amount, string $currency): string
    {
        return html_entity_decode(wp_strip_all_tags(wc_price($amount, ['currency' => $currency])));
    }

    private function orderUrl(int $orderId): string
    {
        if (class_exists(OrderUtil::class)) {
            return OrderUtil::get_order_admin_edit_url($orderId);
        }

        return admin_url('post.php?post=' . $orderId . '&action=edit');
    }
}
