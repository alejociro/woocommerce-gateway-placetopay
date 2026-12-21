<?php

namespace PlacetoPay\PaymentMethod\Payment;

use Exception;
use PlacetoPay\PaymentMethod\Logger\GatewayLogger;
use PlacetoPay\PaymentMethod\Transactions\TransactionRepository;
use PlacetoPay\PlacetoPaySdk\Enums\StatusType;
use PlacetoPay\PlacetoPaySdk\PlacetoPay;
use WC_Order;
use WC_Order_Refund;
use WP_Error;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

/**
 * Refunds from the order (the refund button of WooCommerce) with a reverse of the approved transaction.
 *
 * WooCommerce creates the refund before asking the gateway and deletes it when the gateway returns an error, so
 * a rejected reverse does not change the order. The result of each reverse is kept in the meta of its refund:
 * every refund is kept, not only the last one.
 */
class RefundProcessor
{
    const REFUND_META = '_p2p_reverse';

    /**
     * @var callable(): PlacetoPay
     */
    private $client;

    /**
     * @var TransactionRepository
     */
    private $transactions;

    /**
     * @var GatewayLogger
     */
    private $logger;

    /**
     * @var string
     */
    private $clientName;

    public function __construct(callable $client, TransactionRepository $transactions, GatewayLogger $logger, string $clientName)
    {
        $this->client = $client;
        $this->transactions = $transactions;
        $this->logger = $logger;
        $this->clientName = $clientName;
    }

    /**
     * @return true|WP_Error
     */
    public function refund(WC_Order $order, float $amount, string $reason)
    {
        $transaction = $this->approvedTransaction($order);

        if (!$transaction) {
            return new WP_Error('p2p_refund', sprintf(
                __('The order has no approved payment of %s to refund.', 'woocommerce-gateway-translations'),
                $this->clientName
            ));
        }

        if ($amount <= 0) {
            return new WP_Error('p2p_refund', __('The amount to refund must be greater than zero.', 'woocommerce-gateway-translations'));
        }

        // With a partial payment the order has more than one transaction, the reverse is of only one of them.
        if ($transaction['amount'] > 0 && $amount - $transaction['amount'] > 0.001) {
            return new WP_Error('p2p_refund', sprintf(
                __('The amount is greater than the payment %1$s of %2$s, refund the rest from the console of %3$s.', 'woocommerce-gateway-translations'),
                $transaction['internal_reference'],
                $this->price($transaction['amount'], $transaction['currency']),
                $this->clientName
            ));
        }

        // Without an amount the whole transaction is reversed.
        $partial = abs($amount - $transaction['amount']) > 0.001;
        $reverseAmount = $partial ? ['currency' => $transaction['currency'], 'total' => $amount] : null;

        $this->logger->log('Refund requested', 'refund', 'info', [
            'event' => 'refund.request',
            'order_id' => $order->get_id(),
            'internal_reference' => $transaction['internal_reference'],
            'amount' => $amount,
            'partial' => $partial,
        ]);

        try {
            $response = ($this->client)()->reverse($transaction['internal_reference'], $reverseAmount);
        } catch (Exception $exception) {
            $this->logger->log('Refund failed', 'refund', 'error', [
                'event' => 'refund.failed',
                'order_id' => $order->get_id(),
                'message' => $exception->getMessage(),
            ]);

            return new WP_Error('p2p_refund', sprintf(
                __('The refund could not be requested to %1$s: %2$s', 'woocommerce-gateway-translations'),
                $this->clientName,
                $exception->getMessage()
            ));
        }

        $status = $response->status();
        $payment = $response->payment();
        $approved = $status->status() === StatusType::APPROVED->value
            && (!$payment || $payment->status()->status() === StatusType::APPROVED->value);
        $message = $payment ? $payment->status()->message() : $status->message();

        if (!$approved) {
            $this->logger->log('Refund rejected', 'refund', 'warning', [
                'event' => 'refund.rejected',
                'order_id' => $order->get_id(),
                'status' => $status->status(),
                'message' => $message,
            ]);

            return new WP_Error('p2p_refund', sprintf(
                __('%1$s rejected the refund: %2$s', 'woocommerce-gateway-translations'),
                $this->clientName,
                $message
            ));
        }

        $detail = [
            'status' => $payment ? $payment->status()->status() : $status->status(),
            'message' => $message,
            'internal_reference' => $payment?->internalReference(),
            'authorization' => $payment ? $payment->authorization() : '',
            'reversed_reference' => $transaction['internal_reference'],
            'amount' => $amount,
            'currency' => $transaction['currency'],
            'date' => $payment ? $payment->status()->date() : $status->date(),
        ];

        $this->storeInRefund($order, $amount, $detail);

        // Fully refunded, the attempt shows it in the transactions list.
        if (isset($transaction['id']) && (float) $order->get_remaining_refund_amount() <= 0) {
            $this->transactions->update($transaction['id'], ['status' => StatusType::REFUNDED->value]);
        }

        $order->add_order_note(sprintf(
            __('Refund of %1$s approved by %2$s. Authorization: %3$s. Reference: %4$s.%5$s', 'woocommerce-gateway-translations'),
            wc_price($amount, ['currency' => $transaction['currency']]),
            $this->clientName,
            $detail['authorization'] ?: '-',
            $detail['internal_reference'] ?: '-',
            $reason !== '' ? ' ' . sprintf(__('Reason: %s', 'woocommerce-gateway-translations'), $reason) : ''
        ));

        $this->logger->log('Refund approved', 'refund', 'info', [
            'event' => 'refund.approved',
            'order_id' => $order->get_id(),
            'internal_reference' => $detail['internal_reference'],
            'amount' => $amount,
        ]);

        return true;
    }

    /**
     * The approved transaction of the order: the newest approved attempt of the table, or the transaction id
     * saved by payment_complete() for the orders paid before the table existed.
     */
    private function approvedTransaction(WC_Order $order): ?array
    {
        foreach ($this->transactions->forOrder($order->get_id()) as $transaction) {
            if ($transaction['internal_reference'] && in_array($transaction['status'], [StatusType::APPROVED->value, StatusType::REFUNDED->value], true)) {
                $transaction['amount'] = $this->paidAmount($transaction) ?? $transaction['amount'];

                return $transaction;
            }
        }

        $internalReference = (int) $order->get_transaction_id();

        if (!$internalReference) {
            return null;
        }

        return [
            'internal_reference' => $internalReference,
            'amount' => (float) $order->get_total(),
            'currency' => $order->get_currency(),
        ];
    }

    /**
     * Amount of the approved transaction: with partial payments it is less than the amount of the session.
     */
    private function paidAmount(array $transaction): ?float
    {
        foreach ($transaction['response']['payment'] ?? [] as $payment) {
            if ((int) ($payment['internalReference'] ?? 0) === $transaction['internal_reference']
                && isset($payment['amount']['from']['total'])
            ) {
                return (float) $payment['amount']['from']['total'];
            }
        }

        return null;
    }

    private function price(float $amount, string $currency): string
    {
        return html_entity_decode(wp_strip_all_tags(wc_price($amount, ['currency' => $currency])));
    }

    /**
     * WooCommerce created the refund before calling the gateway, it is the newest refund of the order.
     */
    private function storeInRefund(WC_Order $order, float $amount, array $detail): void
    {
        foreach ($order->get_refunds() as $refund) {
            if ($refund instanceof WC_Order_Refund
                && !$refund->get_meta(self::REFUND_META)
                && abs((float) $refund->get_amount() - $amount) < 0.001
            ) {
                $refund->update_meta_data(self::REFUND_META, $detail);
                $refund->save();

                return;
            }
        }
    }
}
