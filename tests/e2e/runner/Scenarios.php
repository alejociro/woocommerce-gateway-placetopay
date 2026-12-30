<?php

namespace E2E;

/**
 * Scenarios of VERIFICATION.md. The buyer uses a real browser: adds the E2E product (stock 10) to the
 * cart, fills the checkout form, selects the gateway, pays on the checkout page of the payment service
 * test environment and goes back to the store. The runner checks the page the buyer sees and the order,
 * the stock and the notes in the store.
 */
class Scenarios
{
    const STOCK = Store::PRODUCT_STOCK;

    /**
     * @var Store
     */
    private $store;

    /**
     * @var Browser
     */
    private $browser;

    /**
     * @var int
     */
    private $productId;

    /**
     * @var array<int, array{scenario: string, check: string, result: string, detail: string}>
     */
    private $results = [];

    /**
     * @var string
     */
    private $current = '';

    public function __construct(Store $store, Browser $browser)
    {
        $this->store = $store;
        $this->browser = $browser;
    }

    /**
     * @return array<string, callable>
     */
    public function all(): array
    {
        return [
            'approved_on_return' => [$this, 'approvedOnReturn'],
            'approved_then_notification' => [$this, 'approvedThenNotification'],
            'approved_by_notification_only' => [$this, 'approvedByNotificationOnly'],
            'approved_by_cron_only' => [$this, 'approvedByCronOnly'],
            'rejected_then_retry' => [$this, 'rejectedThenRetry'],
            'pending_payment' => [$this, 'pendingPayment'],
            'partial_payment_then_balance' => [$this, 'partialPaymentThenBalance'],
            'partial_balance_by_cron_only' => [$this, 'partialBalanceByCronOnly'],
            'buyer_cancels_payment' => [$this, 'buyerCancelsPayment'],
            'unpaid_order_with_open_session' => [$this, 'unpaidOrderWithOpenSession'],
            'notification_invalid_signature' => [$this, 'notificationInvalidSignature'],
            'pending_orders_blocked' => [$this, 'pendingOrdersBlocked'],
            'maximum_amount_blocked' => [$this, 'maximumAmountBlocked'],
            'saved_card_of_another_gateway' => [$this, 'savedCardOfAnotherGateway'],
            'approved_return_to_my_orders' => [$this, 'approvedReturnToMyOrders'],
            'refund_partial_then_total' => [$this, 'refundPartialThenTotal'],
            'save_card_in_checkout' => [$this, 'saveCardInCheckout'],
            'pay_with_saved_card' => [$this, 'payWithSavedCard'],
            'add_card_from_my_account' => [$this, 'addCardFromMyAccount'],
            'delete_saved_card' => [$this, 'deleteSavedCard'],
        ];
    }

    public function run(string $name, callable $scenario, array $settings): void
    {
        $this->current = $name;
        $this->store->configure($settings);
        $this->productId = $this->store->productId();
        $this->store->resetCart($this->store->customerId());
        $this->browser->resetSession();

        try {
            $scenario();
        } catch (SkipScenario $skip) {
            $this->record('scenario', 'SKIP', $skip->getMessage());
        } catch (\Throwable $exception) {
            $this->record('scenario finished without errors', 'FAIL', $exception->getMessage());
        }
    }

    public function results(): array
    {
        return $this->results;
    }

    public function approvedOnReturn(): void
    {
        $orderId = $this->startPayment();

        $page = $this->browser->pay($this->store->processUrl($orderId), 'approved', $this->current);

        $this->checkApprovedPage($orderId, $page);
        $this->checkApproved($orderId);

        $order = $this->store->order($orderId);
        $this->check('approved transaction saved as transaction id', $order->transactionId !== '', $order->transactionId);

        $attempts = $this->store->transactions($orderId);
        $attempt = $attempts[0] ?? [];
        $this->check('one attempt recorded', count($attempts) === 1, (string) count($attempts));
        $this->check(
            'attempt approved with authorization and internal reference',
            ($attempt['status'] ?? '') === 'APPROVED'
                && ($attempt['authorization_code'] ?? '') !== ''
                && (string) ($attempt['internal_reference'] ?? '') === $order->transactionId
                && (string) ($attempt['request_id'] ?? '') === $order->requestId,
            json_encode(array_intersect_key($attempt, array_flip(['status', 'authorization_code', 'internal_reference', 'request_id'])))
        );
    }

    public function approvedThenNotification(): void
    {
        $orderId = $this->startPayment();

        $this->browser->pay($this->store->processUrl($orderId), 'approved', $this->current);
        $response = $this->notify($orderId);

        $this->check('notification accepted', $this->notificationSuccess($response) === true, $response);
        $this->checkApproved($orderId);
    }

    public function approvedByNotificationOnly(): void
    {
        $orderId = $this->startPayment();

        $this->browser->pay($this->store->processUrl($orderId), 'approved', $this->current, ['noReturn' => true]);
        $this->check('order still pending before the notification', $this->store->order($orderId)->status === 'pending', $this->store->order($orderId)->status);

        $response = $this->notify($orderId);

        $this->check('notification accepted', $this->notificationSuccess($response) === true, $response);
        $this->checkApproved($orderId);
    }

    public function approvedByCronOnly(): void
    {
        $orderId = $this->startPayment();

        $this->browser->pay($this->store->processUrl($orderId), 'approved', $this->current, ['noReturn' => true]);
        $this->store->runCron($orderId);

        $this->checkApproved($orderId);
    }

    public function rejectedThenRetry(): void
    {
        $orderId = $this->startPayment();

        $page = $this->browser->pay($this->store->processUrl($orderId), 'rejected', $this->current);
        $order = $this->store->order($orderId);

        $this->check('buyer sent back to the checkout', $this->samePath($page['storeRedirect'] ?? '', $this->store->checkoutUrl()), $page['storeRedirect'] ?? '');
        $this->checkNotice($page, $this->store->rejectedNotice());
        $this->check('order failed', $order->status === 'failed', $order->status);
        $this->check('rejection reason in the notes', $order->notesContaining('rechaz') > 0, implode(' | ', $order->notes));
        $this->check('stock not reduced', $this->stock() === self::STOCK, (string) $this->stock());
        $this->check('cart kept to retry', $this->browser->cartItems() === 1, (string) $this->browser->cartItems());

        $retryOrderId = $this->placeOrder("{$this->current}-retry", false);
        $page = $this->browser->pay($this->store->processUrl($retryOrderId), 'approved', "{$this->current}-retry-paid");

        $this->checkApprovedPage($retryOrderId, $page);
        $this->checkApproved($retryOrderId);

        $rejected = array_values(array_filter(
            array_merge($this->store->transactions($orderId), $this->store->transactions($retryOrderId)),
            function ($attempt) {
                return $attempt['status'] === 'REJECTED';
            }
        ));
        $this->check('rejected attempt recorded with its reason', isset($rejected[0]) && $rejected[0]['message'] !== '', json_encode($rejected));
    }

    public function pendingPayment(): void
    {
        $orderId = $this->startPayment();

        $page = $this->browser->pay($this->store->processUrl($orderId), 'pending', $this->current);
        $order = $this->store->order($orderId);

        $this->check('buyer sent to the order received page', strpos($page['storeRedirect'] ?? '', 'order-received') !== false, $page['storeRedirect'] ?? '');
        $this->checkOrderPage($orderId, $page, 'on-hold');
        $this->check('order on hold while the payment is confirmed', $order->status === 'on-hold', $order->status);
        $this->check('stock reserved for the pending payment', $this->stock() === self::STOCK - 1, (string) $this->stock());

        $response = $this->notify($orderId);
        $this->check('notification of the pending payment accepted', $this->notificationSuccess($response) === true, $response);

        // The test environment does not answer this status, it is set to check that the cron reads the session again.
        $this->store->setPaymentStatus($orderId, 'PENDING_VALIDATION');
        $this->check('cron includes the payment in validation', $this->store->isCheckedByCron($orderId));

        $this->store->runCron($orderId);
        $order = $this->store->order($orderId);
        $this->check('cron keeps the order on hold or resolves it', in_array($order->status, ['on-hold', 'processing', 'failed'], true), $order->status);
        $this->check('stock consistent with the result', $this->stock() === ($order->status === 'failed' ? self::STOCK : self::STOCK - 1), "{$order->status}, stock {$this->stock()}");
    }

    public function partialPaymentThenBalance(): void
    {
        $orderId = $this->startPayment();
        $paid = (int) (Store::PRODUCT_PRICE / 2);

        $page = $this->browser->pay($this->store->processUrl($orderId), 'approved', $this->current, ['amount' => $paid]);
        $order = $this->store->order($orderId);
        $details = $page['orderPage']['details'] ?? [];
        $this->info('order page', $details);

        $this->check('order pending to pay the balance', $order->status === 'pending', $order->status);
        $this->check('payment status APPROVED_PARTIAL', $order->paymentStatus === 'APPROVED_PARTIAL', $order->paymentStatus);
        $this->check('stock reduced with the first payment', $this->stock() === self::STOCK - 1, (string) $this->stock());
        $this->check('order page shows the amount paid', $this->hasAmount($details, $paid), json_encode($details));
        $this->check('order page shows the balance', $this->hasAmount($details, $this->store->orderTotal($orderId) - $paid), json_encode($details));

        $page = $this->browser->pay($this->store->processUrl($orderId), 'approved', "{$this->current}-balance");

        $this->checkApprovedPage($orderId, $page);
        $this->checkApproved($orderId);
    }

    public function partialBalanceByCronOnly(): void
    {
        $orderId = $this->startPayment();
        $paid = (int) (Store::PRODUCT_PRICE / 2);

        $this->browser->pay($this->store->processUrl($orderId), 'approved', $this->current, ['amount' => $paid]);
        $notes = count($this->store->order($orderId)->notes);
        $this->check('cron includes the order with a balance', $this->store->isCheckedByCron($orderId));

        $this->store->runCron($orderId);
        $order = $this->store->order($orderId);
        $this->check('cron keeps the order pending while there is a balance', $order->status === 'pending', $order->status);
        $this->check('payment status still APPROVED_PARTIAL', $order->paymentStatus === 'APPROVED_PARTIAL', $order->paymentStatus);
        $this->check('stock still reduced once', $this->stock() === self::STOCK - 1, (string) $this->stock());
        $this->check('cron does not repeat notes', count($order->notes) === $notes, implode(' | ', $order->notes));

        $this->browser->pay($this->store->processUrl($orderId), 'approved', "{$this->current}-balance", ['noReturn' => true]);
        $this->store->runCron($orderId);

        $this->checkApproved($orderId);
        $this->check('cron leaves out the paid order', !$this->store->isCheckedByCron($orderId));
    }

    public function buyerCancelsPayment(): void
    {
        $orderId = $this->startPayment();

        $page = $this->browser->cancel($this->store->processUrl($orderId), $this->current);
        $order = $this->store->order($orderId);

        $this->check('buyer sent back to the checkout', $this->samePath($page['storeRedirect'] ?? '', $this->store->checkoutUrl()), $page['storeRedirect'] ?? '');
        $this->checkNotice($page, $this->store->rejectedNotice());
        $this->check('order failed', $order->status === 'failed', $order->status);
        $this->check('stock not reduced', $this->stock() === self::STOCK, (string) $this->stock());
        $this->check('cart kept to retry', $this->browser->cartItems() === 1, (string) $this->browser->cartItems());
    }

    public function unpaidOrderWithOpenSession(): void
    {
        $orderId = $this->startPayment();

        $this->store->runUnpaidOrderCancellation($orderId);
        $order = $this->store->order($orderId);

        $this->check('order not cancelled while the session can be paid', $order->status === 'pending', $order->status);
        $this->check('stock not reduced', $this->stock() === self::STOCK, (string) $this->stock());
    }

    public function notificationInvalidSignature(): void
    {
        $orderId = $this->startPayment();

        $response = $this->notify($orderId, 'sha256:' . str_repeat('0', 64));
        $order = $this->store->order($orderId);

        $this->check('notification rejected', $this->notificationSuccess($response) === false, $response);
        $this->check('order unchanged', $order->status === 'pending', $order->status);
    }

    public function pendingOrdersBlocked(): void
    {
        $this->store->cancelOrdersAwaitingPayment($this->store->customerId());
        $orderId = $this->startPayment();

        $this->browser->pay($this->store->processUrl($orderId), 'pending', $this->current);
        $this->check('first order on hold', $this->store->order($orderId)->status === 'on-hold', $this->store->order($orderId)->status);

        $this->checkBlocked("{$this->current}-second", true, $this->store->checkoutMessage('pending_order'));
    }

    /**
     * The buyer has a default saved card of another gateway (WooCommerce preselects it) and pays with this one:
     * the order must keep this gateway as its payment method.
     */
    public function savedCardOfAnotherGateway(): void
    {
        $customerId = $this->store->customerId();
        $this->store->addSavedCardOfAnotherGateway($customerId);

        try {
            $orderId = $this->startPayment();
            $this->check('payment method of the order while paying', $this->store->paymentMethod($orderId) === $this->store->gatewayId(), $this->store->paymentMethod($orderId));

            $status = $this->browser->cartUpdate();
            $this->check('cart updated by the buyer while paying', $status === 200, (string) $status);
            $this->check('payment method kept after the cart update', $this->store->paymentMethod($orderId) === $this->store->gatewayId(), $this->store->paymentMethod($orderId));

            $status = $this->browser->checkoutRefresh();
            $this->check('checkout opened by the buyer while paying', $status === 200, (string) $status);
            $this->check('payment method kept after the checkout is opened', $this->store->paymentMethod($orderId) === $this->store->gatewayId(), $this->store->paymentMethod($orderId));

            $page = $this->browser->pay($this->store->processUrl($orderId), 'approved', $this->current);

            $this->checkApprovedPage($orderId, $page);
            $this->checkApproved($orderId);
            $this->check('payment method of the approved order', $this->store->paymentMethod($orderId) === $this->store->gatewayId(), $this->store->paymentMethod($orderId));
        } finally {
            $this->store->removeSavedCardsOfAnotherGateway($customerId);
        }
    }

    /**
     * The redirect page setting sends the buyer to the orders of My account instead of the order received page,
     * where WooCommerce does not empty the cart.
     */
    public function approvedReturnToMyOrders(): void
    {
        $orderId = $this->startPayment();

        $this->browser->pay($this->store->processUrl($orderId), 'approved', $this->current);

        $this->checkApproved($orderId);
        $items = $this->browser->cartItems();
        $this->check('cart emptied after the payment', $items === 0, (string) $items);
    }

    public function maximumAmountBlocked(): void
    {
        $total = Store::PRODUCT_PRICE * 1.19;
        $this->checkBlocked($this->current, true, $this->store->checkoutMessage('maximum_amount', $total));
    }

    /**
     * The buyer places the order and reaches the checkout page of the payment service.
     */
    public function refundPartialThenTotal(): void
    {
        $orderId = $this->startPayment();

        $page = $this->browser->pay($this->store->processUrl($orderId), 'approved', $this->current);
        $this->checkApprovedPage($orderId, $page);
        $this->checkApproved($orderId);

        $total = $this->store->orderTotal($orderId);
        $partial = floor($total / 2);
        $notes = 0;

        // The test environment rejects partial reverses of transactions not reconciled yet (same day).
        $refund = $this->store->refund($orderId, $partial);
        $order = $this->store->order($orderId);
        $this->check('order kept as paid after the partial refund', in_array($order->status, ['processing', 'completed'], true), $order->status);

        if ($refund['refunded']) {
            $notes++;
            $this->check('partial refund: reverse saved in the refund', ($refund['detail']['status'] ?? '') === 'APPROVED', json_encode($refund['detail']));
        } else {
            $this->record('partial refund rejected by the service', 'INFO', $refund['message']);
            $this->check('rejected refund: reason shown', $refund['message'] !== '', $refund['message']);
            $this->check('rejected refund: no refund kept in the order', $this->store->refundedAmount($orderId) === 0.0, (string) $this->store->refundedAmount($orderId));
        }

        $refund = $this->store->refund($orderId, $total - $this->store->refundedAmount($orderId));
        $order = $this->store->order($orderId);
        $notes++;
        $this->check('refund of the rest approved', $refund['refunded'], $refund['message']);
        $this->check('reverse saved in the refund', ($refund['detail']['status'] ?? '') === 'APPROVED', json_encode($refund['detail']));
        $this->check('order refunded', $order->status === 'refunded', $order->status);
        $this->check('a note for each approved refund', $order->notesContaining('Reembolso de') === $notes, implode(' | ', $order->notes));
    }

    /**
     * The buyer asks to save the card in the checkout: the card is saved in the payment service first (a session
     * cannot have a payment and a subscription) and the order is charged with it on the return.
     */
    public function saveCardInCheckout(): void
    {
        $customerId = $this->store->customerId();
        $this->store->removeSavedCards($customerId);

        $result = $this->browser->checkout(
            $this->store->checkoutUrl(),
            $this->productId,
            $this->store->gatewayId(),
            $this->store->billingAddress(),
            "{$this->current}-checkout",
            ['saveCard' => true]
        );
        $orderId = (int) ($result['orderId'] ?? 0);

        if (empty($result['processUrl']) || !$orderId) {
            throw new \RuntimeException('The order did not reach the payment service: ' . implode(' | ', $result['notices'] ?? []));
        }

        $order = $this->store->order($orderId);
        $this->check('while saving the card: order pending', $order->status === 'pending', $order->status);
        $this->check('while saving the card: stock not reduced', $this->stock() === self::STOCK, (string) $this->stock());

        $page = $this->browser->pay($result['processUrl'], 'approved', $this->current);

        $this->checkApprovedPage($orderId, $page);
        $this->checkApproved($orderId);

        $cards = $this->store->savedCards($customerId);
        $card = $cards[0] ?? [];
        $this->check('one card saved for the buyer', count($cards) === 1, json_encode($cards));
        $this->check(
            'card saved with its last digits and environment',
            ($card['last4'] ?? '') === '1111' && ($card['environment'] ?? '') === $this->store->environment() && !empty($card['hasToken']),
            json_encode($card)
        );
        $this->check('card linked to the order', in_array($card['id'] ?? 0, $this->store->orderPaymentTokens($orderId), true), json_encode($this->store->orderPaymentTokens($orderId)));

        $attempts = $this->store->transactions($orderId);
        $types = array_column($attempts, 'status', 'type');
        $this->check(
            'enrollment and charge of the card recorded in the order',
            ($types['subscription'] ?? '') === 'APPROVED' && ($types['collect'] ?? '') === 'APPROVED',
            json_encode($types)
        );
        $this->check('token not kept in the record', strpos(implode(' ', array_column($attempts, 'response')), '"value":"****"') !== false, '');
    }

    /**
     * The buyer pays with the saved card: no redirection to the payment service.
     */
    public function payWithSavedCard(): void
    {
        $card = $this->store->savedCards($this->store->customerId())[0] ?? null;

        if (!$card) {
            throw new SkipScenario('There is no saved card, run save_card_in_checkout first');
        }

        $result = $this->browser->checkout(
            $this->store->checkoutUrl(),
            $this->productId,
            $this->store->gatewayId(),
            $this->store->billingAddress(),
            "{$this->current}-checkout",
            ['savedToken' => $card['id']]
        );
        $orderId = (int) ($result['orderId'] ?? 0);

        $this->check('buyer not sent to the payment service', empty($result['processUrl']), $result['processUrl'] ?? '');
        $this->check('buyer sent to the order received page', strpos((string) ($result['storePage'] ?? ''), 'order-received') !== false || strpos((string) ($result['storePage'] ?? ''), 'pedido-recibido') !== false, ($result['storePage'] ?? '') . ' ' . implode(' | ', $result['notices'] ?? []));

        if (!$orderId) {
            throw new \RuntimeException('The order was not placed: ' . implode(' | ', $result['notices'] ?? []));
        }

        $this->checkOrderPage($orderId, $result, 'processing');

        $this->checkApproved($orderId);

        $attempts = $this->store->transactions($orderId);
        $attempt = $attempts[0] ?? [];
        $this->check(
            'one approved charge of the saved card recorded',
            count($attempts) === 1 && ($attempt['type'] ?? '') === 'collect' && ($attempt['status'] ?? '') === 'APPROVED' && (int) ($attempt['token_id'] ?? 0) === $card['id'],
            json_encode(array_intersect_key($attempt, array_flip(['type', 'status', 'token_id', 'message'])))
        );
        $this->check('card linked to the order', in_array($card['id'], $this->store->orderPaymentTokens($orderId), true), json_encode($this->store->orderPaymentTokens($orderId)));
        $this->check('cart emptied after the payment', $this->browser->cartItems() === 0, (string) $this->browser->cartItems());
    }

    /**
     * The buyer saves a card from My account, without buying.
     */
    public function addCardFromMyAccount(): void
    {
        $customerId = $this->store->customerId();
        $this->store->removeSavedCards($customerId);

        $result = $this->browser->addCard($this->store->addPaymentMethodUrl(), $this->store->gatewayId(), 'approved', $this->current);
        $this->info('payment methods', ['notices' => $result['notices'] ?? [], 'methods' => $result['savedMethods'] ?? []]);

        $cards = $this->store->savedCards($customerId);
        $enrollment = $this->store->enrollments($customerId)[0] ?? [];

        $this->check('card saved for the buyer', count($cards) === 1 && $cards[0]['last4'] === '1111', json_encode($cards));
        $this->check('card listed in My account', count(array_filter($result['savedMethods'] ?? [], function ($row) {
            return strpos($row, '1111') !== false;
        })) === 1, implode(' | ', $result['savedMethods'] ?? []));
        $this->check(
            'enrollment recorded with the card',
            ($enrollment['request_id'] ?? null) !== null && (int) ($enrollment['token_id'] ?? 0) === ($cards[0]['id'] ?? -1) && ($enrollment['last_digits'] ?? '') === '1111',
            json_encode(array_intersect_key($enrollment, array_flip(['status', 'message', 'token_id', 'last_digits', 'request_id'])))
        );
    }

    /**
     * The buyer deletes the saved card in My account: it is invalidated in the payment service too.
     */
    public function deleteSavedCard(): void
    {
        $customerId = $this->store->customerId();
        $card = $this->store->savedCards($customerId)[0] ?? null;

        if (!$card) {
            throw new SkipScenario('There is no saved card, run add_card_from_my_account first');
        }

        $result = $this->browser->deleteCard($this->store->paymentMethodsUrl(), $card['id'], $this->current);
        $this->info('payment methods', ['notices' => $result['notices'] ?? [], 'methods' => $result['savedMethods'] ?? []]);

        $this->check('card deleted from the store', !in_array($card['id'], array_column($this->store->savedCards($customerId), 'id'), true), json_encode($this->store->savedCards($customerId)));
        $this->check('card invalidated in the payment service', $this->store->loggedCardEvent('card.invalidated', $card['id']), 'no card.invalidated in the log of the gateway');
    }

    /**
     * @param array{saveCard?: bool} $options
     */
    private function startPayment(array $options = []): int
    {
        $orderId = $this->placeOrder($this->current, true, $options);
        $order = $this->store->order($orderId);

        $this->check('while paying: payment session created', $order->requestId !== '', $order->requestId);
        $this->check('while paying: order pending', $order->status === 'pending', $order->status);
        $this->check('while paying: stock not reduced', $this->stock() === self::STOCK, (string) $this->stock());
        $this->check('while paying: cart kept', $this->browser->cartItems() === 1, (string) $this->browser->cartItems());

        return $orderId;
    }

    /**
     * @param bool $addToCart false when the buyer pays again with the products already in the cart.
     */
    private function placeOrder(string $screenshot, bool $addToCart = true, array $options = []): int
    {
        $result = $this->browser->checkout(
            $this->store->checkoutUrl(),
            $addToCart ? $this->productId : null,
            $this->store->gatewayId(),
            $this->store->billingAddress(),
            "{$screenshot}-checkout",
            $options
        );

        $this->check('gateway offered in the checkout', in_array($this->store->gatewayId(), $result['methods'] ?? [], true), implode(', ', $result['methods'] ?? []));

        $orderId = (int) ($result['orderId'] ?? 0);

        if (!empty($result['processUrl'])) {
            // Only the lightbox needs the receipt page, the runs use redirection.
            $this->check('buyer sent straight to the payment service', empty($result['receiptPage']), 'went through the receipt page');
        }

        if (empty($result['processUrl']) || !$orderId) {
            throw new \RuntimeException('The order did not reach the payment service: ' . implode(' | ', $result['notices'] ?? []));
        }

        $requestId = $this->store->order($orderId)->requestId;
        $this->check('buyer sent to the payment service with the session of the order', strpos($result['processUrl'], "/{$requestId}/") !== false, $result['processUrl']);

        return $orderId;
    }

    private function checkBlocked(string $screenshot, bool $addToCart, string $expectedMessage): void
    {
        $result = $this->browser->checkout(
            $this->store->checkoutUrl(),
            $addToCart ? $this->productId : null,
            $this->store->gatewayId(),
            $this->store->billingAddress(),
            "{$screenshot}-checkout"
        );

        $notices = $result['notices'] ?? [];
        $this->info('checkout notices', $notices);

        $this->check('buyer does not reach the payment service', empty($result['processUrl']), $result['processUrl'] ?? '');
        $this->check('checkout shows the reason to the buyer', $expectedMessage !== '' && count(array_filter($notices, function ($notice) use ($expectedMessage) {
            return strpos($notice, $expectedMessage) !== false;
        })) > 0, "expected \"{$expectedMessage}\", shown " . json_encode($notices, JSON_UNESCAPED_UNICODE));
    }

    private function checkApprovedPage(int $orderId, array $page): void
    {
        $this->check('buyer sent to the order received page', strpos($page['storeRedirect'] ?? '', 'order-received') !== false, $page['storeRedirect'] ?? '');
        $this->checkOrderPage($orderId, $page, 'processing');
    }

    /**
     * Payment details of the order received page against the order.
     */
    private function checkOrderPage(int $orderId, array $page, string $status): void
    {
        $orderPage = $page['orderPage'] ?? null;

        if (!$orderPage) {
            $this->check('order received page shown', false, $page['finalUrl'] ?? '');

            return;
        }

        $details = $orderPage['details'];
        $order = $this->store->order($orderId);
        $values = array_values($details);
        $this->info('order page', ['notice' => $orderPage['notice']] + $details);

        $this->check('order page: message for the payment status', $orderPage['notice'] !== '', $orderPage['notice']);
        $this->check('order page: order status', in_array($this->store->orderStatusLabel($status), $values, true), json_encode($details));
        $this->check('order page: order number', in_array((string) $orderId, $values, true), json_encode($details));
        $this->check('order page: total', $this->hasAmount($details, $this->store->orderTotal($orderId)), json_encode($details));
        $this->check('order page: payment method', in_array($this->store->gatewayTitle(), $values, true), json_encode($details));

        if ($status === 'processing') {
            $this->check('order page: authorization of the payment', $order->authorization !== '' && in_array($order->authorization, $values, true), json_encode($details));
        }
    }

    private function checkNotice(array $page, string $expected): void
    {
        $notices = $page['notices'] ?? [];
        $this->info('notices', $notices);

        $this->check('buyer sees why the payment was not completed', count(array_filter($notices, function ($notice) use ($expected) {
            return strpos($notice, $expected) !== false;
        })) > 0, json_encode($notices));
    }

    private function checkApproved(int $orderId): void
    {
        $order = $this->store->order($orderId);

        $this->check("order {$orderId} processing", $order->status === 'processing', $order->status);
        $this->check('stock reduced once', $this->stock() === self::STOCK - 1, (string) $this->stock());
        $this->check('one approval note', $order->notesContaining($this->store->approvedNote()) === 1, implode(' | ', $order->notes));
    }

    /**
     * Sends the notification of the payment service to the store, the response body is returned.
     */
    private function notify(int $orderId, ?string $signature = null): string
    {
        $response = wp_remote_post($this->store->notificationUrl(), [
            'headers' => ['Content-Type' => 'application/json'],
            'body' => wp_json_encode($this->store->notification($orderId, $signature)),
            'timeout' => 60,
        ]);

        return is_wp_error($response) ? $response->get_error_message() : wp_remote_retrieve_body($response);
    }

    private function notificationSuccess(string $response): ?bool
    {
        $data = json_decode($response, true);

        return isset($data['success']) ? (bool) $data['success'] : null;
    }

    private function hasAmount(array $details, float $amount): bool
    {
        $digits = preg_replace('/\D/', '', number_format($amount, wc_get_price_decimals(), '', ''));

        foreach ($details as $value) {
            if (preg_replace('/\D/', '', (string) $value) === $digits) {
                return true;
            }
        }

        return false;
    }

    private function stock(): int
    {
        return $this->store->stock($this->productId);
    }

    private function samePath(string $url, string $expected): bool
    {
        return rtrim((string) parse_url($url, PHP_URL_PATH), '/') === rtrim((string) parse_url($expected, PHP_URL_PATH), '/');
    }

    private function info(string $label, array $data): void
    {
        $this->record($label, 'INFO', json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private function check(string $check, bool $passed, string $detail = ''): void
    {
        $this->record($check, $passed ? 'PASS' : 'FAIL', $passed ? '' : $detail);
    }

    private function record(string $check, string $result, string $detail): void
    {
        $this->results[] = [
            'scenario' => $this->current,
            'check' => $check,
            'result' => $result,
            'detail' => $detail,
        ];
    }
}
