<?php

namespace PlacetoPay\PaymentMethod\Admin;

use PlacetoPay\PaymentMethod\GatewayMethod;
use PlacetoPay\PaymentMethod\Order\OrderMeta;
use PlacetoPay\PaymentMethod\Transactions\TransactionRepository;
use Throwable;
use WC_Order;
use WP_Post;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

/**
 * Box of the order edit screen with the payment of the order, its attempts and a button to query the current
 * status of the payment session, for the orders paid with the gateway.
 */
class OrderPaymentBox
{
    const QUERY_ACTION = 'query_status';

    const RESULT_PARAM = 'payment_status_checked';

    /**
     * @var GatewayMethod
     */
    private $gateway;

    public function __construct(GatewayMethod $gateway)
    {
        $this->gateway = $gateway;
    }

    public function register(): void
    {
        add_action('add_meta_boxes', [$this, 'add'], 10, 2);
        add_action('admin_post_' . $this->action(), [$this, 'queryStatus']);
        add_action('admin_notices', [$this, 'showQueryResult']);
    }

    /**
     * @param string $screen
     * @param WP_Post|WC_Order|mixed $object The post of the order without HPOS, the order with HPOS.
     */
    public function add($screen, $object): void
    {
        $order = $object instanceof WC_Order ? $object : ($object instanceof WP_Post ? wc_get_order($object->ID) : null);

        if (!$order instanceof WC_Order || $order->get_payment_method() !== $this->gateway->id) {
            return;
        }

        add_meta_box(
            $this->gateway->id . '-payment',
            sprintf(__('Payment with %s', 'woocommerce-gateway-translations'), $this->gateway->getClient()),
            function () use ($order) {
                $this->render($order);
            },
            $screen,
            'normal',
            'default'
        );
    }

    public function render(WC_Order $order): void
    {
        $view = new TransactionsView(new TransactionRepository(), $this->gateway->getEnvironments());
        $attempts = $view->forOrder($order->get_id());
        $requestId = OrderMeta::get($order, OrderMeta::REQUEST_ID);

        echo '<div class="p2p-order-payment">';

        if ($attempts === []) {
            echo '<p>' . esc_html__('The payment attempts of this order were made before this version, they are not listed here.', 'woocommerce-gateway-translations') . '</p>';
        } else {
            $this->renderSummary($attempts[0]);
            $this->renderAttempts($attempts);
        }

        if ($requestId) {
            printf(
                '<p><a class="button" href="%s">%s</a></p>',
                esc_url($this->queryUrl($order)),
                esc_html(sprintf(__('Query the status in %s', 'woocommerce-gateway-translations'), $this->gateway->getClient()))
            );
        }

        echo '</div>';
    }

    public function queryStatus(): void
    {
        $orderId = absint($_GET['order_id'] ?? 0);

        if (!current_user_can('edit_shop_orders') || !check_admin_referer($this->action() . '_' . $orderId)) {
            wp_die(esc_html__('You are not allowed to do this.', 'woocommerce-gateway-translations'), 403);
        }

        $order = wc_get_order($orderId);

        if (!$order instanceof WC_Order) {
            wp_die(esc_html__('The order does not exist.', 'woocommerce-gateway-translations'), 404);
        }

        try {
            $result = $this->gateway->queryPaymentStatus($order);
        } catch (Throwable $exception) {
            $result = 'error';
        }

        wp_safe_redirect(add_query_arg(self::RESULT_PARAM, rawurlencode($result), $order->get_edit_order_url()));
        exit;
    }

    public function showQueryResult(): void
    {
        if (!isset($_GET[self::RESULT_PARAM])) {
            return;
        }

        $result = sanitize_text_field(wp_unslash($_GET[self::RESULT_PARAM]));

        if ($result === 'error') {
            printf(
                '<div class="notice notice-error is-dismissible"><p>%s</p></div>',
                esc_html(sprintf(__('The status could not be queried in %s, try again.', 'woocommerce-gateway-translations'), $this->gateway->getClient()))
            );

            return;
        }

        $labels = TransactionsView::statusLabels();

        printf(
            '<div class="notice notice-success is-dismissible"><p>%s</p></div>',
            esc_html(sprintf(
                __('Status queried in %1$s: %2$s.', 'woocommerce-gateway-translations'),
                $this->gateway->getClient(),
                $labels[$result] ?? $result
            ))
        );
    }

    private function renderSummary(array $attempt): void
    {
        $card = trim($attempt['paymentMethod'] . ($attempt['lastDigits'] ? ' •••• ' . $attempt['lastDigits'] : ''));
        $rows = [
            __('Status', 'woocommerce-gateway-translations') => $this->badge($attempt),
            __('Amount', 'woocommerce-gateway-translations') => esc_html($attempt['amount']),
            __('Payment', 'woocommerce-gateway-translations') => esc_html($card),
            __('Installments', 'woocommerce-gateway-translations') => esc_html((string) ($attempt['installments'] ?: '')),
            __('Authorization', 'woocommerce-gateway-translations') => esc_html($attempt['authorization']),
            __('Request id', 'woocommerce-gateway-translations') => esc_html((string) $attempt['requestId']),
            __('Internal reference', 'woocommerce-gateway-translations') => esc_html((string) $attempt['internalReference']),
            __('Environment', 'woocommerce-gateway-translations') => esc_html($attempt['environmentLabel']),
            __('Message', 'woocommerce-gateway-translations') => esc_html($attempt['message']),
        ];

        echo '<table class="p2p-order-payment__summary"><tbody>';

        foreach ($rows as $label => $value) {
            if ($value === '') {
                continue;
            }

            printf('<tr><th>%s</th><td>%s</td></tr>', esc_html($label), $value);
        }

        echo '</tbody></table>';
    }

    private function renderAttempts(array $attempts): void
    {
        printf('<h4>%s</h4>', esc_html(sprintf(
            _n('%d attempt', '%d attempts', count($attempts), 'woocommerce-gateway-translations'),
            count($attempts)
        )));

        echo '<table class="widefat striped p2p-order-payment__attempts"><thead><tr>';

        foreach ([__('Date', 'woocommerce-gateway-translations'), __('Status', 'woocommerce-gateway-translations'), __('Amount', 'woocommerce-gateway-translations'), __('Request id', 'woocommerce-gateway-translations'), __('Message', 'woocommerce-gateway-translations')] as $column) {
            printf('<th>%s</th>', esc_html($column));
        }

        echo '</tr></thead><tbody>';

        foreach ($attempts as $attempt) {
            printf(
                '<tr><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td></tr>',
                esc_html($attempt['date']),
                $this->badge($attempt),
                esc_html($attempt['amount']),
                esc_html((string) $attempt['requestId']),
                esc_html($attempt['message'])
            );
        }

        echo '</tbody></table>';
        $this->styles();
    }

    private function badge(array $attempt): string
    {
        return sprintf(
            '<span class="p2p-order-payment__badge p2p-order-payment__badge--%s">%s</span>',
            esc_attr($attempt['statusGroup']),
            esc_html($attempt['statusLabel'])
        );
    }

    private function styles(): void
    {
        echo '<style>
            .p2p-order-payment__summary th { text-align: left; padding: 4px 16px 4px 0; color: #646970; font-weight: 400; }
            .p2p-order-payment__summary td { padding: 4px 0; }
            .p2p-order-payment h4 { margin: 16px 0 8px; }
            .p2p-order-payment__badge { display: inline-block; padding: 1px 8px; border-radius: 999px; font-size: 12px; white-space: nowrap; }
            .p2p-order-payment__badge--ok { background: #edfaef; color: #005c12; }
            .p2p-order-payment__badge--warning { background: #fcf9e8; color: #8a6d00; }
            .p2p-order-payment__badge--error { background: #fcf0f1; color: #d63638; }
            .p2p-order-payment__badge--info { background: #f0f6fc; color: #2271b1; }
        </style>';
    }

    private function action(): string
    {
        return str_replace('-', '_', $this->gateway->id) . '_' . self::QUERY_ACTION;
    }

    private function queryUrl(WC_Order $order): string
    {
        return wp_nonce_url(
            add_query_arg(['action' => $this->action(), 'order_id' => $order->get_id()], admin_url('admin-post.php')),
            $this->action() . '_' . $order->get_id()
        );
    }
}
