<?php

namespace PlacetoPay\PaymentMethod\Payment;

use PlacetoPay\PlacetoPaySdk\Entities\PaymentModifier;
use PlacetoPay\PlacetoPaySdk\Enums\StatusType;
use PlacetoPay\PlacetoPaySdk\Entities\Transaction;
use PlacetoPay\PlacetoPaySdk\Message\RedirectInformation;
use PlacetoPay\PaymentMethod\GatewaySettings;
use PlacetoPay\PaymentMethod\Logger\GatewayLogger;
use PlacetoPay\PaymentMethod\Order\OrderMeta;
use PlacetoPay\PaymentMethod\Order\UnpaidOrderGuard;
use PlacetoPay\PaymentMethod\Transactions\TransactionRecorder;
use WC_Order;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

class PaymentResultHandler
{
    const APPLIED = 'applied';

    const ALREADY_APPROVED = 'already_approved';

    const ORDER_ALREADY_COMPLETED = 'order_already_completed';

    const PARTIAL_PAYMENT_KEPT = 'partial_payment_kept';

    /**
     * @var GatewaySettings
     */
    private $settings;

    /**
     * @var GatewayLogger
     */
    private $logger;

    /**
     * @var PaymentNoteFormatter
     */
    private $notes;

    /**
     * @var TransactionRecorder
     */
    private $recorder;

    public function __construct(
        GatewaySettings $settings,
        GatewayLogger $logger,
        PaymentNoteFormatter $notes,
        TransactionRecorder $recorder
    ) {
        $this->settings = $settings;
        $this->logger = $logger;
        $this->notes = $notes;
        $this->recorder = $recorder;
    }

    /**
     * @return string One of the constants of this class.
     */
    public function handle(WC_Order $order, RedirectInformation $transactionInfo, bool $isNotification): string
    {
        $status = $transactionInfo->status()->status();
        $currentPaymentStatus = OrderMeta::get($order, OrderMeta::STATUS);

        // Every read of the session updates its attempt, also when the order was already processed.
        $this->recorder->sessionResolved($order, $transactionInfo);

        if ($isNotification && $currentPaymentStatus === StatusType::APPROVED->value) {
            $this->logger->log('Return already processed for order', 'response', 'info', [
                'event' => 'order.already_processed',
                'order_id' => $order->get_id(),
                'payment_status' => $currentPaymentStatus,
            ]);

            return self::ALREADY_APPROVED;
        }

        // Part of the order is already paid: an expired session or a rejected balance must not fail it.
        if (OrderMeta::hasPartialPayment($order)
            && !in_array($status, [StatusType::APPROVED->value, StatusType::APPROVED_PARTIAL->value], true)
        ) {
            $this->logger->log('Order with a partial payment kept', 'response', 'warning', [
                'event' => 'order.partial_payment_kept',
                'order_id' => $order->get_id(),
                'status' => $status,
            ]);
            $this->noteUnpaidBalance($order, $status);

            return self::PARTIAL_PAYMENT_KEPT;
        }

        $order->update_meta_data(OrderMeta::STATUS, $status);

        $this->logger->log('Processing order status update', 'response', 'info', [
            'event' => 'order.processing',
            'order_id' => $order->get_id(),
            'status' => $status,
        ]);

        if ($status === StatusType::APPROVED->value || $status === StatusType::APPROVED_PARTIAL->value) {
            $order->update_meta_data(OrderMeta::AUTHORIZATION, $this->authorizationCode($transactionInfo));
        }

        $order->save();

        switch ($status) {
            case StatusType::APPROVED->value:
            case StatusType::APPROVED_PARTIAL->value:
            case StatusType::PENDING->value:
                if ($order->get_status() === 'completed') {
                    $this->logger->log('Order already complete, aborting return', 'response', 'info', [
                        'event' => 'order.abort_complete',
                        'order_id' => $order->get_id(),
                    ]);

                    return self::ORDER_ALREADY_COMPLETED;
                }

                $this->applyApprovedOrPending($order, $transactionInfo, $status, $currentPaymentStatus);
                break;
            case StatusType::REJECTED->value:
                $this->markAsFailed($order, $transactionInfo);
                $this->logRejected($order, $transactionInfo, $status);
                break;
            case StatusType::FAILED->value:
                // The session can still be paid, keep it as pending to allow the buyer to retry.
                $order->update_meta_data(OrderMeta::STATUS, StatusType::PENDING->value);

                $this->logger->log('Payment failed set as pending to allow retry', 'response', 'warning', [
                    'event' => 'order.payment_failed',
                    'order_id' => $order->get_id(),
                    'status' => $status,
                ]);
                break;
            case StatusType::PENDING_VALIDATION->value:
                $this->markAsAwaitingConfirmation($order);
                break;
            case StatusType::ERROR->value:
            default:
                $this->markAsFailed($order, $transactionInfo);
                break;
        }

        $order->save();

        return self::APPLIED;
    }

    private function applyApprovedOrPending(
        WC_Order $order,
        RedirectInformation $transactionInfo,
        string $status,
        $currentPaymentStatus
    ): void {
        $order->update_meta_data(OrderMeta::TOTAL_PARTIAL, $this->balance($order, $transactionInfo));

        $paymentMethodNames = array_map(function (Transaction $transaction) {
            return $transaction->paymentMethodName();
        }, $transactionInfo->payment() ?? []);

        if ($paymentMethodNames !== []) {
            $order->update_meta_data(__('Payment type', 'woocommerce-gateway-translations'), implode(',', $paymentMethodNames));
        }

        $payerEmail = $transactionInfo->request()?->payer()
            ? $transactionInfo->request()->payer()->email()
            : null;

        if (!empty($payerEmail)) {
            $order->update_meta_data(
                sprintf(__('Payer %s email', 'woocommerce-gateway-translations'), $this->settings->client()),
                $payerEmail
            );
        }

        if ($status === StatusType::APPROVED->value) {
            if ($currentPaymentStatus !== StatusType::APPROVED->value) {
                $this->applyApproved($order, $transactionInfo, $status);
            }

            return;
        }

        $firstPayment = $transactionInfo->payment()[0] ?? null;

        if ($firstPayment && $firstPayment->status()->status() === StatusType::APPROVED->value) {
            if ($transactionInfo->lastApprovedTransaction()->refunded()) {
                $this->markAsRefunded($order);

                return;
            }

            // Part of the order is paid, the buyer can pay the balance with the same session.
            $order->update_meta_data(OrderMeta::STATUS, StatusType::APPROVED_PARTIAL->value);
            $order->update_status('pending', __('Payment pending', 'woocommerce-gateway-translations') . ': ' . $status);

            wc_maybe_reduce_stock_levels($order->get_id());

            return;
        }

        if ($this->hasPaymentInValidation($transactionInfo)) {
            $this->markAsAwaitingConfirmation($order);
        }
    }

    /**
     * Balance still to pay when the order is paid in partial payments. It is calculated from the total of the order:
     * the amount of the session is the one the buyer chose for the last payment.
     */
    private function balance(WC_Order $order, RedirectInformation $transactionInfo): float
    {
        $balance = (float) $order->get_total();

        foreach ($transactionInfo->payment() ?? [] as $transaction) {
            if ($transaction->status()->status() === StatusType::APPROVED->value) {
                $balance -= (float) ($transaction->amount()?->from()?->total() ?? 0);
            }
        }

        return max(0.0, round($balance, wc_get_price_decimals()));
    }

    private function applyApproved(WC_Order $order, RedirectInformation $transactionInfo, string $status): void
    {
        $payment = $transactionInfo->lastApprovedTransaction();
        $amount = $transactionInfo->request()?->payment()?->amount();

        if ($payment->refunded()) {
            $this->markAsRefunded($order);

            return;
        }

        $this->storePromotion($order, $payment);
        $order->add_order_note($this->notes->approved(
            $order->get_id(),
            $payment,
            $status,
            $amount?->total() ?? 0,
            (string) $amount?->currency()
        ));
        $order->update_meta_data('placetopay_response', json_encode($payment->toArray()));
        $order->payment_complete($payment->internalReference());

        $this->logger->log('Payment approved', 'response', 'info', [
            'event' => 'order.payment_approved',
            'order_id' => $order->get_id(),
            'status' => $status,
        ]);
    }

    /**
     * Tells the merchant, once per session, that the buyer can no longer pay the balance.
     */
    private function noteUnpaidBalance(WC_Order $order, string $status): void
    {
        $requestId = (string) OrderMeta::get($order, OrderMeta::REQUEST_ID);

        if (in_array(StatusType::fromName($status), UnpaidOrderGuard::OPEN_SESSION_STATUSES, true)
            || $requestId === (string) OrderMeta::get($order, OrderMeta::UNPAID_BALANCE_SESSION)
        ) {
            return;
        }

        $order->update_meta_data(OrderMeta::UNPAID_BALANCE_SESSION, $requestId);
        $order->save();
        $order->add_order_note(sprintf(
            __('The payment session ended with a balance of %s. The buyer can no longer pay it with this session.', 'woocommerce-gateway-translations'),
            wc_price((float) OrderMeta::get($order, OrderMeta::TOTAL_PARTIAL), ['currency' => $order->get_currency()])
        ));
    }

    private function markAsAwaitingConfirmation(WC_Order $order): void
    {
        if (!$order->has_status(['pending', 'failed'])) {
            return;
        }

        $order->update_status('on-hold', sprintf(
            __('Payment pending confirmation from %s.', 'woocommerce-gateway-translations'),
            $this->settings->client()
        ));
    }

    private function markAsFailed(WC_Order $order, RedirectInformation $transactionInfo): void
    {
        if ($order->is_paid()) {
            return;
        }

        $reason = $this->rejectionReason($transactionInfo);

        $order->update_status('failed', __('Payment rejected.', 'woocommerce-gateway-translations') . ($reason ? ' ' . $reason : ''));

        wc_maybe_increase_stock_levels($order->get_id());
    }

    private function hasPaymentInValidation(RedirectInformation $transactionInfo): bool
    {
        foreach ($transactionInfo->payment() ?? [] as $transaction) {
            if (in_array($transaction->status()->status(), [StatusType::PENDING->value, StatusType::PENDING_VALIDATION->value], true)) {
                return true;
            }
        }

        return false;
    }

    private function rejectionReason(RedirectInformation $transactionInfo): string
    {
        $firstPayment = $transactionInfo->payment()[0] ?? null;

        return (string) ($firstPayment ? $firstPayment->status()->message() : $transactionInfo->status()->message());
    }

    /**
     * Keeps the promotion WebCheckout applied so the buyer can see it, without recalculating any amount.
     * Law discounts (FEDERAL_GOVERNMENT) are not promotions and are left out.
     */
    private function storePromotion(WC_Order $order, Transaction $payment): void
    {
        $discount = $payment->discount();
        $paidAmount = $payment->amount() && $payment->amount()->from()
            ? $payment->amount()->from()->total()
            : null;

        if (!$discount
            || $paidAmount === null
            || $discount->amount() <= 0
            || $discount->type() === PaymentModifier::TYPE_FEDERAL_GOVERNMENT
        ) {
            return;
        }

        $order->update_meta_data(OrderMeta::PROMOTION_DISCOUNT, $discount->amount());
        $order->update_meta_data(OrderMeta::PROMOTION_PAID_AMOUNT, $paidAmount);

        $this->logger->log('Promotion discount stored', 'response', 'info', [
            'event' => 'order.promotion_stored',
            'order_id' => $order->get_id(),
            'discount' => $discount->amount(),
            'paid' => $paidAmount,
        ]);
    }

    private function markAsRefunded(WC_Order $order): void
    {
        $order->update_status('refunded', __('Payment refunded', 'woocommerce-gateway-translations'));

        $this->logger->log('Payment refunded', 'response', 'info', [
            'event' => 'payment.refunded',
            'order_id' => $order->get_id(),
        ]);
    }

    private function logRejected(WC_Order $order, RedirectInformation $transactionInfo, string $status): void
    {
        $firstPayment = $transactionInfo->payment()[0] ?? null;

        if (!$firstPayment) {
            return;
        }

        $this->logger->log('Payment rejected', 'response', 'warning', [
            'event' => 'order.payment_rejected',
            'order_id' => $order->get_id(),
            'status' => $status,
            'message' => $firstPayment->status()->message(),
        ]);
    }

    private function authorizationCode(RedirectInformation $transactionInfo): string
    {
        $payments = $transactionInfo->payment() ?? [];

        if ($payments === []) {
            return '';
        }

        if (!$this->settings->allowPartialPayments()) {
            return $payments[0]->authorization();
        }

        return implode(',', array_map(function (Transaction $transaction) {
            return $transaction->authorization();
        }, $payments));
    }
}
