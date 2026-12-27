<?php

namespace PlacetoPay\PaymentMethod\Transactions;

use PlacetoPay\PaymentMethod\Logger\SensitiveData;
use PlacetoPay\PaymentMethod\Payment\PaymentNoteFormatter;
use PlacetoPay\PlacetoPaySdk\Entities\Token;
use PlacetoPay\PlacetoPaySdk\Entities\Transaction;
use PlacetoPay\PlacetoPaySdk\Enums\StatusType;
use PlacetoPay\PlacetoPaySdk\Message\RedirectInformation;
use PlacetoPay\PlacetoPaySdk\Message\RedirectResponse;
use Throwable;
use WC_Order;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

/**
 * Writes each payment attempt in the transactions table: when the payment session is created (or could not be
 * created) and each time its result is read (return of the buyer, notification, scheduled task or status query).
 * Also the charges of saved cards and the enrollments of cards (from My account, or from the checkout before
 * the order is charged with the new card).
 *
 * The table is a record for the merchant: a failure writing it is logged and never stops the payment.
 */
class TransactionRecorder
{
    const TYPE_PAYMENT = 'payment';

    const TYPE_COLLECT = 'collect';

    /**
     * Enrollment of a card: from My account it has no order, from the checkout it has the order to charge.
     */
    const TYPE_SUBSCRIPTION = 'subscription';

    /**
     * Status of an attempt whose payment session could not be created, it has no request id.
     */
    const STATUS_NOT_CREATED = 'NOT_CREATED';

    /**
     * @var TransactionRepository
     */
    private $transactions;

    /**
     * @var string
     */
    private $environment;

    /**
     * @var callable(string, array): void
     */
    private $onError;

    public function __construct(TransactionRepository $transactions, string $environment, callable $onError)
    {
        $this->transactions = $transactions;
        $this->environment = $environment;
        $this->onError = $onError;
    }

    public function sessionCreated(WC_Order $order, RedirectResponse $response, array $request): void
    {
        $this->safely(['order_id' => $order->get_id()], function () use ($order, $response, $request) {
            $this->transactions->insert(array_merge($this->orderData($order, $request), [
                'request_id' => $response->requestId(),
                // The service answers OK to the creation, the payment of the session is still pending.
                'status' => StatusType::PENDING->value,
                'message' => $response->status()->message(),
            ]));
        });
    }

    public function sessionNotCreated(WC_Order $order, array $request, string $message, string $type = self::TYPE_PAYMENT): void
    {
        $this->safely(['order_id' => $order->get_id()], function () use ($order, $request, $message, $type) {
            $this->transactions->insert(array_merge($this->orderData($order, $request), [
                'type' => $type,
                'status' => self::STATUS_NOT_CREATED,
                'message' => $message,
            ]));
        });
    }

    /**
     * Charge of a saved card: the session is created and resolved in the same request.
     */
    public function collected(WC_Order $order, RedirectInformation $session, array $request, int $tokenId): void
    {
        $this->safely(['order_id' => $order->get_id()], function () use ($order, $session, $request, $tokenId) {
            $this->transactions->insert(array_merge($this->orderData($order, $request), $this->sessionData($session), [
                'type' => self::TYPE_COLLECT,
                'request_id' => $session->requestId() ?: null,
                'token_id' => $tokenId,
            ]));
        });
    }

    /**
     * @param int|null $orderId The order to pay with the card, when the buyer saves it in the checkout.
     */
    public function enrollmentCreated(int $userId, string $reference, RedirectResponse $response, ?int $orderId = null): void
    {
        $this->safely(['user_id' => $userId], function () use ($userId, $reference, $response, $orderId) {
            $this->transactions->insert(array_merge($this->enrollmentData($userId, $reference, $orderId), [
                'request_id' => $response->requestId(),
                'status' => StatusType::PENDING->value,
                'message' => $response->status()->message(),
            ]));
        });
    }

    public function enrollmentNotCreated(int $userId, string $reference, string $message, ?int $orderId = null): void
    {
        $this->safely(['user_id' => $userId], function () use ($userId, $reference, $message, $orderId) {
            $this->transactions->insert(array_merge($this->enrollmentData($userId, $reference, $orderId), [
                'status' => self::STATUS_NOT_CREATED,
                'message' => $message,
            ]));
        });
    }

    public function enrollmentResolved(int $id, RedirectInformation $session, ?int $tokenId): void
    {
        $this->safely(['transaction_id' => $id], function () use ($id, $session, $tokenId) {
            $this->transactions->update($id, array_merge($this->sessionData($session), $this->cardData($session), [
                'token_id' => $tokenId,
            ]));
        });
    }

    /**
     * Updates the attempt with the session result. Sessions created before the table existed are added.
     */
    public function sessionResolved(WC_Order $order, RedirectInformation $session): void
    {
        $requestId = $session->requestId();

        if (!$requestId) {
            return;
        }

        $this->safely(['order_id' => $order->get_id()], function () use ($order, $session, $requestId) {
            $data = $this->sessionData($session);
            $existing = $this->transactions->findByRequestId($requestId);

            if ($existing) {
                $this->transactions->update($existing['id'], $data);

                return;
            }

            $amount = $session->request()?->payment()?->amount();

            $this->transactions->insert(array_merge($data, [
                'type' => self::TYPE_PAYMENT,
                'request_id' => $requestId,
                'order_id' => $order->get_id(),
                'user_id' => $order->get_customer_id() ?: null,
                'reference' => (string) $session->request()?->payment()?->reference(),
                'amount' => $amount ? $amount->total() : $order->get_total(),
                'currency' => $amount ? $amount->currency() : $order->get_currency(),
                'environment' => $this->environment,
            ]));
        });
    }

    private function orderData(WC_Order $order, array $request): array
    {
        return [
            'type' => self::TYPE_PAYMENT,
            'order_id' => $order->get_id(),
            'user_id' => $order->get_customer_id() ?: null,
            'reference' => (string) ($request['payment']['reference'] ?? $order->get_order_number()),
            'amount' => $request['payment']['amount']['total'] ?? $order->get_total(),
            'currency' => $request['payment']['amount']['currency'] ?? $order->get_currency(),
            'environment' => $this->environment,
        ];
    }

    private function enrollmentData(int $userId, string $reference, ?int $orderId): array
    {
        return [
            'type' => self::TYPE_SUBSCRIPTION,
            'order_id' => $orderId,
            'user_id' => $userId,
            'reference' => $reference,
            'environment' => $this->environment,
        ];
    }

    /**
     * Franchise and last digits of the card of an enrollment, there is no transaction to take them from.
     */
    private function cardData(RedirectInformation $session): array
    {
        $card = $session->subscription()?->parseInstrument();

        if (!$card instanceof Token) {
            return [];
        }

        return [
            'payment_method' => $card->franchiseName(),
            'franchise' => $card->franchise(),
            'last_digits' => substr(preg_replace('/\D/', '', $card->lastDigits()), -4),
        ];
    }

    private function sessionData(RedirectInformation $session): array
    {
        // The approved transaction is the one of the payment, without one the last attempt tells why it failed.
        $transaction = $session->lastApprovedTransaction() ?? $session->lastTransaction();
        $status = $session->status();

        $data = [
            'status' => $status->status(),
            'message' => $this->message($session, $transaction),
            'response' => SensitiveData::mask([
                'status' => $status->toArray(),
                'payment' => array_map(fn (Transaction $payment) => $payment->toArray(), $session->payment()),
                'subscription' => $session->subscription()?->toArray(),
            ]),
        ];

        if ($transaction) {
            $additionalData = $transaction->additionalData();
            $installments = (new PaymentNoteFormatter())->installments($additionalData);

            $data = array_merge($data, [
                'internal_reference' => $transaction->internalReference(),
                'authorization_code' => $transaction->authorization(),
                'payment_method' => $transaction->paymentMethodName(),
                'franchise' => $transaction->franchise(),
                'last_digits' => substr(preg_replace('/\D/', '', (string) ($additionalData['lastDigits'] ?? '')), -4),
                'installments' => $installments > 0 ? $installments : null,
            ]);
        }

        return $data;
    }

    /**
     * Some rejections have only the code of the processor as the message of the transaction ("37"), the
     * message of the session explains them better.
     */
    private function message(RedirectInformation $session, ?Transaction $transaction): string
    {
        $message = $transaction ? trim($transaction->status()->message()) : '';

        if ($message === '' || ctype_digit($message) || $message === $transaction->status()->reason()) {
            return $session->status()->message();
        }

        return $message;
    }

    private function safely(array $context, callable $write): void
    {
        try {
            $write();
        } catch (Throwable $exception) {
            ($this->onError)('Transaction record failed', array_merge([
                'event' => 'transaction.record_failed',
            ], $context, [
                'message' => $exception->getMessage(),
            ]));
        }
    }
}
