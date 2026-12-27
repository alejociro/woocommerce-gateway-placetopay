<?php

namespace PlacetoPay\PaymentMethod\Order;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

/**
 * Lock of an order between simultaneous requests (double click, return opened twice). It is a lock of the database
 * connection: MySQL releases it when the request ends, also when it ends with an error.
 */
class OrderLock
{
    /**
     * @param int $seconds Time to wait for the request that has the lock.
     */
    public function acquire(int $orderId, int $seconds = 0): bool
    {
        global $wpdb;

        return $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', $this->name($orderId), $seconds)) === '1';
    }

    public function release(int $orderId): void
    {
        global $wpdb;

        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $this->name($orderId)));
    }

    /**
     * The locks are shared by every database of the server and their names are limited to 64 characters.
     */
    private function name(int $orderId): string
    {
        global $wpdb;

        return 'p2p_order_' . md5(DB_NAME . $wpdb->prefix . $orderId);
    }
}
