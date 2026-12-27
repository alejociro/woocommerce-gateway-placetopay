<?php

namespace PlacetoPay\PaymentMethod\Order;

use WC_Order;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

class OrderRepository
{
    const PENDING_STATUSES = ['wc-pending', 'wc-on-hold'];

    /**
     * @param int|string|null $orderId
     */
    public function find($orderId): ?WC_Order
    {
        if (empty($orderId)) {
            return null;
        }

        $order = wc_get_order($orderId);

        return $order instanceof WC_Order ? $order : null;
    }

    public function findByOrderKey(string $orderKey): ?WC_Order
    {
        if ($orderKey === '') {
            return null;
        }

        return $this->find(wc_get_order_id_by_order_key($orderKey));
    }

    /**
     * @return WC_Order[]
     */
    public function findAwaitingConfirmationByCustomer(int $customerId, string $paymentMethod, int $limit): array
    {
        if (!$customerId) {
            return [];
        }

        return wc_get_orders([
            'customer_id' => $customerId,
            'payment_method' => $paymentMethod,
            'status' => ['wc-on-hold'],
            'limit' => $limit,
            'orderby' => 'date',
            'order' => 'DESC',
        ]);
    }

    /**
     * @return WC_Order[]
     */
    public function findPendingWithPaymentSession(string $paymentMethod): array
    {
        $orders = wc_get_orders([
            'payment_method' => $paymentMethod,
            'status' => self::PENDING_STATUSES,
            'limit' => -1,
        ]);

        return array_values(array_filter($orders, function ($order) {
            return $order instanceof WC_Order && !empty(OrderMeta::get($order, OrderMeta::REQUEST_ID));
        }));
    }

    /**
     * The order as it is in the database, another request could have changed it after it was loaded in this one.
     */
    public function refresh(WC_Order $order): WC_Order
    {
        clean_post_cache($order->get_id());
        // Only the orders tables have this cache, the store of the posts ignores the call.
        $order->get_data_store()->clear_cached_data([$order->get_id()]);

        $fresh = new WC_Order($order->get_id());
        $fresh->read_meta_data(true);

        return $fresh;
    }
}
