<?php

namespace PlacetoPay\PaymentMethod\SavedCards;

use Exception;
use PlacetoPay\PaymentMethod\Logger\GatewayLogger;
use PlacetoPay\PaymentMethod\Payment\PaymentRequestFactory;
use PlacetoPay\PaymentMethod\Transactions\TransactionRecorder;
use PlacetoPay\PaymentMethod\Transactions\TransactionRepository;
use PlacetoPay\PlacetoPaySdk\PlacetoPay;
use WC_Customer;
use WC_Order;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

/**
 * Saving a card from My account → Payment methods, or from the checkout: a session of the service without a payment (subscription),
 * the buyer enters the card there and comes back to the store, where the tokenized card is saved.
 *
 * The enrollment is recorded in the transactions table with the type subscription and found on the return by
 * its reference and the user. From the checkout it has the order, charged with the card once it is saved: the
 * service does not allow a payment and a subscription in the same session.
 */
class CardEnrollment
{
    /**
     * @var callable(): PlacetoPay
     */
    private $client;

    /**
     * @var PaymentRequestFactory
     */
    private $requests;

    /**
     * @var SavedCards
     */
    private $cards;

    /**
     * @var TransactionRecorder
     */
    private $recorder;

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

    public function __construct(
        callable $client,
        PaymentRequestFactory $requests,
        SavedCards $cards,
        TransactionRecorder $recorder,
        TransactionRepository $transactions,
        GatewayLogger $logger,
        string $clientName
    ) {
        $this->client = $client;
        $this->requests = $requests;
        $this->cards = $cards;
        $this->recorder = $recorder;
        $this->transactions = $transactions;
        $this->logger = $logger;
        $this->clientName = $clientName;
    }

    /**
     * @param string $returnUrl Return of the service, the reference of the enrollment is added to it.
     * @param WC_Order|null $order The order to charge with the card once saved (saved in the checkout).
     * @return string URL of the session.
     * @throws Exception With the reason when the session could not be created.
     */
    public function start(int $userId, string $returnUrl, ?WC_Order $order = null): string
    {
        $reference = 'card-' . $userId . '-' . time();
        $orderId = $order ? $order->get_id() : null;
        $request = $this->requests->enrollment(new WC_Customer($userId), $reference, add_query_arg('reference', $reference, $returnUrl));

        try {
            $response = ($this->client)()->request($request);

            if (!$response->isSuccessful()) {
                throw new Exception($response->status()->message());
            }
        } catch (Exception $exception) {
            $this->recorder->enrollmentNotCreated($userId, $reference, $exception->getMessage(), $orderId);
            $this->logger->log('Card enrollment could not start', 'cards', 'error', [
                'event' => 'card.enrollment_failed',
                'user_id' => $userId,
                'order_id' => $orderId,
                'message' => $exception->getMessage(),
            ]);

            throw $exception;
        }

        $this->recorder->enrollmentCreated($userId, $reference, $response, $orderId);
        $this->logger->log('Card enrollment started', 'cards', 'info', [
            'event' => 'card.enrollment_started',
            'user_id' => $userId,
            'order_id' => $orderId,
            'request_id' => $response->requestId(),
        ]);

        return $response->processUrl();
    }

    /**
     * Return of the buyer from the service: saves the card when the service tokenized it.
     */
    public function finish(int $userId, string $reference): CardEnrollmentResult
    {
        $enrollment = $userId > 0 && $reference !== '' ? $this->transactions->findEnrollment($reference, $userId) : null;

        if (!$enrollment || !$enrollment['request_id']) {
            return new CardEnrollmentResult(message: __('The card enrollment was not found, try again.', 'woocommerce-gateway-translations'));
        }

        $repeated = $enrollment['token_id'] !== null;

        try {
            $session = ($this->client)()->query((int) $enrollment['request_id']);
        } catch (Exception $exception) {
            $this->logger->log('Card enrollment query failed', 'cards', 'error', [
                'event' => 'card.enrollment_query_failed',
                'user_id' => $userId,
                'request_id' => $enrollment['request_id'],
                'message' => $exception->getMessage(),
            ]);

            return new CardEnrollmentResult(null, $enrollment['order_id'], $repeated, sprintf(
                __('The result of the card enrollment could not be queried in %s, try again.', 'woocommerce-gateway-translations'),
                $this->clientName
            ));
        }

        $token = $this->cards->saveFromSession($userId, $session);
        $this->recorder->enrollmentResolved($enrollment['id'], $session, $token ? $token->get_id() : null);

        if (!$token) {
            $this->logger->log('Card not saved', 'cards', 'warning', [
                'event' => 'card.enrollment_not_approved',
                'user_id' => $userId,
                'request_id' => $enrollment['request_id'],
                'status' => $session->status()->status(),
                'message' => $session->status()->message(),
            ]);

            return new CardEnrollmentResult(null, $enrollment['order_id'], $repeated, sprintf(
                __('The card was not saved: %s', 'woocommerce-gateway-translations'),
                $session->status()->message()
            ));
        }

        return new CardEnrollmentResult($token, $enrollment['order_id'], $repeated);
    }
}
