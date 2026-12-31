<?php

namespace PlacetoPay\PaymentMethod\Payment;

use Exception;
use PlacetoPay\PaymentMethod\GatewaySettings;
use PlacetoPay\PaymentMethod\Logger\GatewayLogger;
use PlacetoPay\PaymentMethod\Order\OrderLock;
use PlacetoPay\PaymentMethod\Order\OrderMeta;
use PlacetoPay\PaymentMethod\Order\OrderRepository;
use PlacetoPay\PaymentMethod\Transactions\TransactionRecorder;
use PlacetoPay\PlacetoPaySdk\Exceptions\PlacetoPayServiceException;
use PlacetoPay\PlacetoPaySdk\Message\RedirectResponse;
use PlacetoPay\PlacetoPaySdk\PlacetoPay;
use WC_Order;
use WC_Payment_Token_CC;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

/**
 * Sends the payments of the orders to the service: the session where the buyer pays, or the charge of a saved card.
 */
class PaymentProcessor
{
    /**
     * Longer than the timeout of the requests to the service (15 seconds in the SDK).
     */
    const LOCK_WAIT_SECONDS = 30;

    /**
     * @var callable(): PlacetoPay
     */
    private $client;

    public function __construct(
        callable $client,
        private readonly PaymentRequestFactory $requests,
        private readonly PaymentResultHandler $results,
        private readonly TransactionRecorder $recorder,
        private readonly GatewayLogger $logger,
        private readonly GatewaySettings $settings,
        private readonly OrderRepository $orders,
        private readonly OrderLock $lock
    ) {
        $this->client = $client;
    }

    /**
     * @throws PlacetoPayServiceException When the service answers that the session was not created.
     * @throws Exception
     */
    public function createSession(WC_Order $order, string $returnUrl): RedirectResponse
    {
        $request = $this->requests->create($order, $returnUrl);

        $this->logger->log('Sending payment request to: ' . $this->settings->serviceUrl(), 'request', 'info', [
            'event' => 'payment.request_start',
            'order_id' => $order->get_id(),
        ]);

        try {
            $response = ($this->client)()->request($request);

            if (!$response->isSuccessful()) {
                $this->logger->log('Payment request failed', 'request', 'error', [
                    'event' => 'payment.request_failed',
                    'order_id' => $order->get_id(),
                    'status' => $response->status()->status(),
                    'message' => $response->status()->message(),
                ]);

                throw new PlacetoPayServiceException($response->status()->message());
            }

            $order->update_meta_data(OrderMeta::REQUEST_ID, $response->requestId());
            $order->update_meta_data(OrderMeta::STATUS, $response->status()->status());
            $order->update_meta_data(OrderMeta::PROCESS_URL, urlencode($response->processUrl()));
            $order->add_order_note(sprintf(__('Redirecting to %s', 'woocommerce-gateway-translations'), $this->settings->client()));
            $order->save();
        } catch (Exception $exception) {
            $this->recorder->sessionNotCreated($order, $request, $exception->getMessage());

            throw $exception;
        }

        $this->recorder->sessionCreated($order, $response, $request);

        return $response;
    }

    /**
     * Charges the order once: of two simultaneous requests the second waits for the result of the first and never
     * charges. A rejected charge leaves the order failed, to pay it with another card or payment method.
     *
     * @return WC_Order The order updated with the result, also when another request already paid it.
     * @throws Exception With the reason for the buyer when the order was not paid.
     */
    public function chargeCard(WC_Order $order, WC_Payment_Token_CC $token): WC_Order
    {
        $orderId = $order->get_id();
        $isFirst = $this->lock->acquire($orderId);

        if (!$isFirst && !$this->lock->acquire($orderId, self::LOCK_WAIT_SECONDS)) {
            throw $this->chargeInProgress($orderId);
        }

        try {
            $order = $this->orders->refresh($order);

            if (!$order->needs_payment()) {
                return $order;
            }

            if (!$isFirst) {
                throw $this->chargeInProgress($orderId);
            }

            $this->collect($order, $token);

            return $order;
        } finally {
            $this->lock->release($orderId);
        }
    }

    private function chargeInProgress(int $orderId): Exception
    {
        $this->logger->log('Simultaneous charge of the order avoided', 'request', 'warning', [
            'event' => 'payment.collect_simultaneous',
            'order_id' => $orderId,
        ]);

        return new Exception(__('Another payment of this order was being processed and was not completed. Check the order before trying again.', 'woocommerce-gateway-translations'));
    }

    /**
     * @throws Exception
     */
    private function collect(WC_Order $order, WC_Payment_Token_CC $token): void
    {
        $request = $this->requests->collect($order, $token->get_token());

        $this->logger->log('Charging saved card', 'request', 'info', [
            'event' => 'payment.collect_start',
            'order_id' => $order->get_id(),
            'token_id' => $token->get_id(),
        ]);

        try {
            $session = ($this->client)()->collect($request);

            if (!$session->requestId()) {
                throw new PlacetoPayServiceException($session->status()->message());
            }
        } catch (Exception $exception) {
            $this->recorder->sessionNotCreated($order, $request, $exception->getMessage(), TransactionRecorder::TYPE_COLLECT);
            $this->logger->log('Saved card charge failed', 'request', 'error', [
                'event' => 'payment.collect_failed',
                'order_id' => $order->get_id(),
                'message' => $exception->getMessage(),
            ]);

            throw new Exception(__('Payment error: ', 'woocommerce-gateway-translations') . $exception->getMessage());
        }

        $order->update_meta_data(OrderMeta::REQUEST_ID, $session->requestId());
        $order->add_payment_token($token);
        $order->add_order_note(sprintf(
            __('Charge of the saved card %1$s with %2$s.', 'woocommerce-gateway-translations'),
            $token->get_display_name(),
            $this->settings->client()
        ));
        $order->save();

        $this->recorder->collected($order, $session, $request, $token->get_id());
        $this->results->handle($order, $session, false);

        if ($order->has_status('failed')) {
            throw new Exception(sprintf(
                __('The payment with the saved card was rejected: %s', 'woocommerce-gateway-translations'),
                ($session->lastTransaction() ?? $session)->status()->message()
            ));
        }
    }
}
