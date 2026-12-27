<?php

namespace PlacetoPay\PaymentMethod;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

use PlacetoPay\PlacetoPaySdk\Enums\StatusType;
use PlacetoPay\PlacetoPaySdk\Exceptions\PlacetoPayServiceException;
use PlacetoPay\PlacetoPaySdk\Message\RedirectInformation;
use PlacetoPay\PlacetoPaySdk\PlacetoPay;
use Exception;
use PlacetoPay\PaymentMethod\Checkout\CheckoutValidator;
use PlacetoPay\PaymentMethod\Checkout\RedirectionScript;
use PlacetoPay\PaymentMethod\Constants\Country;
use PlacetoPay\PaymentMethod\Constants\Discount;
use PlacetoPay\PaymentMethod\Constants\Environment;
use PlacetoPay\PaymentMethod\Cron\PendingOrdersProcessor;
use PlacetoPay\PaymentMethod\Logger\GatewayLogger;
use PlacetoPay\PaymentMethod\Notification\NotificationHandler;
use PlacetoPay\PaymentMethod\Order\OrderLock;
use PlacetoPay\PaymentMethod\Order\OrderMeta;
use PlacetoPay\PaymentMethod\Order\OrderRepository;
use PlacetoPay\PaymentMethod\Order\UnpaidOrderGuard;
use PlacetoPay\PaymentMethod\Payment\PaymentNoteFormatter;
use PlacetoPay\PaymentMethod\Payment\PaymentProcessor;
use PlacetoPay\PaymentMethod\Payment\PaymentRequestFactory;
use PlacetoPay\PaymentMethod\Payment\PaymentResultHandler;
use PlacetoPay\PaymentMethod\Payment\RefundProcessor;
use PlacetoPay\PaymentMethod\Payment\TaxResolver;
use PlacetoPay\PaymentMethod\SavedCards\CardEnrollment;
use PlacetoPay\PaymentMethod\SavedCards\SavedCards;
use PlacetoPay\PaymentMethod\Transactions\TransactionRecorder;
use PlacetoPay\PaymentMethod\Transactions\TransactionRepository;
use WC_HTTPS;
use WC_Order;
use WC_Payment_Gateway;

class GatewayMethod extends WC_Payment_Gateway
{
    const VERSION = '3.2.1';

    const META_AUTHORIZATION_CUS = OrderMeta::AUTHORIZATION;

    const META_REQUEST_ID = OrderMeta::REQUEST_ID;

    const META_STATUS = OrderMeta::STATUS;

    const META_PROCESS_URL = OrderMeta::PROCESS_URL;

    /**
     * URI endpoint namespace via wordpress for the notification of the service
     * @var array
     */
    const PAYMENT_ENDPOINT_NAMESPACE = 'placetopay-payment/v2';

    /**
     * URI endpoint namespace via wordpress for the notification of the service
     * @var array
     */
    const PAYMENT_ENDPOINT_CALLBACK = '/callback/';

    /**
     * Name of action to draw view with order data after payment process
     */
    const NOTIFICATION_RETURN_PAGE = 'placetopay_notification_return_page';

    const EXPIRATION_TIME_MINUTES_LIMIT = 2880;

    /**
     * Value of the payment result parameter of the checkout URL when the payment was not completed.
     */
    const PAYMENT_RESULT_REJECTED = 'rejected';

    const ALLOWED_SIGNATURE_ALGORITHMS = NotificationHandler::ALLOWED_SIGNATURE_ALGORITHMS;

    /**
     * Value of the payment result parameter of the checkout URL when the card to pay the order was not saved.
     */
    const PAYMENT_RESULT_CARD_NOT_SAVED = 'card_not_saved';

    /**
     * @var GatewaySettings
     */
    private $gatewaySettings;

    /**
     * @var GatewayLogger
     */
    private $gatewayLogger;

    /**
     * Instance of placetopay to manage the connection with the webservice
     * @var PlacetoPay|null
     */
    private $placetopay;

    /**
     * @var OrderRepository
     */
    private $orders;

    /**
     * @var PaymentResultHandler|null
     */
    private $resultHandler;

    /**
     * @var TransactionRecorder|null
     */
    private $recorder;

    /**
     * @var SavedCards|null
     */
    private $savedCards;

    private $payment_button_image;

    /**
     * @var bool
     */
    private static $paymentHooksRegistered = false;

    /**
     * GatewayMethod constructor.
     */
    public function __construct()
    {
        $this->configPaymentMethod();
        $this->init();
    }

    /**
     * Set the configuration for parent class \WC_Payment_Gateway
     * @return void
     */
    public function configPaymentMethod()
    {
        $this->id = CountryConfig::CLIENT_ID;
        $this->title = CountryConfig::CLIENT;
        $this->method_title = CountryConfig::CLIENT;
        $this->method_description = __('Sells online safely and agile', 'woocommerce-gateway-translations');
        $this->supports = ['products', 'refunds'];

        $this->initFormFields();

        if ($this->get_option('saved_cards') === 'yes') {
            array_push($this->supports, 'tokenization', 'add_payment_method');
        }

        $this->has_fields = $this->supports('tokenization');
        $this->settings['endpoint'] = home_url('/wp-json/') . self::getPaymentEndpoint();

        $this->description = sprintf(__('Pay securely through %s.', 'woocommerce-gateway-translations'), $this->getClient());
        $this->payment_button_image = $this->get_option('payment_button_image');
        $this->icon = $this->getImageUrl();

        $environmentMode = $this->get_option('enviroment_mode');
        $testMode = in_array($environmentMode, [Environment::TEST, Environment::DEV, Environment::UAT], true)
            || (defined('WP_DEBUG') && WP_DEBUG);

        $this->gatewaySettings = new GatewaySettings(array_merge(CountryConfig::getConfiguration($this), [
            'client' => $this->getClient(),
            'country_code' => $this->getCountry(),
            'currency' => get_woocommerce_currency() ?? 'COP',
            'login' => $this->get_option('login'),
            'tran_key' => $this->get_option('tran_key'),
            'service_url' => $this->resolveServiceUrl($environmentMode),
            'environment' => $environmentMode,
            'test_mode' => $testMode,
            'skip_result' => $this->get_option('skip_result') === 'yes',
            'use_lightbox' => $this->get_option('use_lightbox') === 'yes',
            'redirect_page_id' => $this->get_option('redirect_page_id'),
            'discount' => $this->get_option('discount'),
            'invoice' => $this->get_option('invoice'),
            'merchant_email' => get_option('woocommerce_email_from_address'),
        ]));

        $this->gatewayLogger = new GatewayLogger(CountryConfig::CLIENT_ID, $testMode);
        $this->orders = new OrderRepository();
    }

    public function getScheduleTaskPath(): string
    {
        return WP_PLUGIN_DIR . '/woocommerce-gateway-translations/cron/ProcessPendingOrderCron.php';
    }

    /**
     * Configuration initial
     * @return void
     */
    public function init()
    {
        add_action('woocommerce_update_options_payment_gateways_' . $this->id, [$this, 'process_admin_options']);

        if (self::$paymentHooksRegistered) {
            return;
        }

        self::$paymentHooksRegistered = true;

        add_action('woocommerce_receipt_' . $this->id, [$this, 'receiptPage']);
        add_action('woocommerce_api_' . $this->getClassName(true), [$this, 'checkResponse']);
        add_action('placetopay_init', [$this, 'successfulRequest']);
        add_filter('woocommerce_cancel_unpaid_order', [$this, 'cancelUnpaidOrder'], 10, 2);
        add_action('woocommerce_store_api_cart_update_order_from_request', [$this, 'keepPaymentMethodWhilePaying']);
        add_action('woocommerce_store_api_checkout_update_order_meta', [$this, 'keepPaymentMethodWhilePaying']);
        add_action('woocommerce_api_' . $this->getClassName(true) . '_cards', [$this, 'cardEnrollmentReturn']);
        $this->savedCards()->register();
    }

    /**
     * Settings Options
     * @return void
     */
    public function initFormFields()
    {
        $this->form_fields = array_merge(include(__DIR__ . '/config/form-fields.php'), $this->savedCardsFields());
        $this->init_settings();
    }

    /**
     * Same fields for every white label, the site of the merchant in the service must have the tokenization.
     */
    private function savedCardsFields(): array
    {
        return [
            'saved_cards' => [
                'title' => __('Card tokenization', 'woocommerce-gateway-translations'),
                'type' => 'checkbox',
                'label' => __('Allow the buyers to save their cards and pay with them without leaving the store.', 'woocommerce-gateway-translations'),
                'default' => 'no',
                'description' => sprintf(
                    __('The site of the store in %s must have the tokenization enabled.', 'woocommerce-gateway-translations'),
                    $this->getClient()
                ),
            ],
        ];
    }

    public function payment_fields()
    {
        parent::payment_fields();

        if ($this->supports('tokenization') && is_checkout()) {
            $this->tokenization_script();
            $this->saved_payment_methods();
            $this->save_payment_method_checkbox();
        }
    }

    public function add_payment_method()
    {
        try {
            $url = $this->cardEnrollment()->start(get_current_user_id(), $this->cardEnrollmentReturnUrl());
        } catch (Exception $exception) {
            wc_add_notice(sprintf(
                __('The card could not be saved with %1$s: %2$s', 'woocommerce-gateway-translations'),
                $this->getClient(),
                $exception->getMessage()
            ), 'error');

            return ['result' => 'failure'];
        }

        // Not "success": WooCommerce would show that the card was added before the buyer enters it.
        return ['result' => 'redirect', 'redirect' => $url];
    }

    /**
     * Return of the buyer from the service after entering the card to save. When it was saved in the checkout
     * the order is charged with it.
     */
    public function cardEnrollmentReturn(): void
    {
        $userId = get_current_user_id();

        if (!$userId) {
            auth_redirect();
        }

        $result = $this->cardEnrollment()->finish($userId, sanitize_text_field(wp_unslash($_GET['reference'] ?? '')));
        $order = $result->orderId ? wc_get_order($result->orderId) : null;

        if (!$order instanceof WC_Order) {
            if ($result->token) {
                wc_add_notice(__('Payment method successfully added.', 'woocommerce'));
            } else {
                wc_add_notice($result->message, 'error');
            }

            wp_safe_redirect(wc_get_account_endpoint_url('payment-methods'));
            exit;
        }

        // A reload of the return must not charge the order again.
        if (!$order->needs_payment() || $result->repeated) {
            wp_safe_redirect($order->needs_payment() ? wc_get_checkout_url() : $this->paidOrderUrl($order));
            exit;
        }

        if (!$result->token) {
            $this->backToCheckout(self::PAYMENT_RESULT_CARD_NOT_SAVED, $result->message);
        }

        try {
            $payment = $this->payWithSavedCard($order, $result->token->get_id());
        } catch (Exception $exception) {
            $this->backToCheckout(self::PAYMENT_RESULT_REJECTED, $exception->getMessage());
        }

        wp_safe_redirect($payment['redirect']);
        exit;
    }

    /**
     * The checkout block does not show the notices of the session (a notice left there makes the next order of
     * the buyer fail), it shows the message of the result in the URL (block/checkout.js).
     */
    private function backToCheckout(string $result, string $message): void
    {
        if (!self::usesCheckoutBlock()) {
            wc_add_notice($message, 'error');
        }

        wp_safe_redirect(add_query_arg(self::paymentResultParam(), $result, wc_get_checkout_url()));
        exit;
    }

    private function cardEnrollmentReturnUrl(): string
    {
        return add_query_arg('wc-api', $this->getClassName() . '_cards', home_url('/'));
    }

    public static function cardNotSavedMessage(): string
    {
        return __('Your card was not saved and the order was not charged, you can try again or pay with another payment method.', 'woocommerce-gateway-translations');
    }

    public function getImageUrl(): ?string
    {
        $url = $this->payment_button_image;

        if (empty($url)) {
            $image = CountryConfig::IMAGE;
        } elseif ($this->checkValidUrl($url)) {
            // format: https://www.domain.test/image.svg
            $image = $url;
        } elseif ($this->checkDirectory($url)) {
            // format: /folder/image.svg
            $image = home_url('/wp-content/uploads/') . $url;
        } else {
            // format: image
            $image = 'https://static.placetopay.com/' . $url . '.svg';
        }

        return $image;
    }

    protected function checkDirectory(string $path): bool
    {
        return substr($path, 0, 1) === '/';
    }

    protected function checkValidUrl(string $url): bool
    {
        return filter_var($url, FILTER_VALIDATE_URL);
    }

    /**
     * @return array|mixed
     */
    public static function getOrderStatusLabels($status = null)
    {
        $labels = [
            'pending' => __('Pending', 'woocommerce-gateway-translations'),
            'processing' => __('Approved', 'woocommerce-gateway-translations'),
            'on-hold' => __('Pending', 'woocommerce-gateway-translations'),
            'completed' => __('Approved', 'woocommerce-gateway-translations'),
            'refunded' => __('Refunded', 'woocommerce-gateway-translations'),
            'cancelled' => __('Cancelled', 'woocommerce-gateway-translations'),
            'failed' => __('Failed', 'woocommerce-gateway-translations'),
        ];

        if ($status) {
            return $labels[$status];
        }

        return $labels;
    }

    /**
     * Endpoint for the notification
     *
     * @return mixed
     */
    public function endpointPlacetoPay(\WP_REST_Request $req)
    {
        $handler = new NotificationHandler(
            $this->gatewaySettings,
            $this->gatewayLogger,
            $this->orders,
            $this->resultHandler(),
            [$this, 'client']
        );

        return $handler->handle($req->get_params());
    }

    /**
     * Parameter of the checkout URL with the result of a payment that was not completed, one per white label
     * so the gateways of different clients installed in the same store do not read each other's result.
     */
    public static function paymentResultParam(): string
    {
        return str_replace('-', '_', CountryConfig::CLIENT_ID) . '_result';
    }

    public static function rejectedPaymentMessage(): string
    {
        return __('Your payment was rejected, you can try again with the same or another payment method.', 'woocommerce-gateway-translations');
    }

    private static function usesCheckoutBlock(): bool
    {
        return function_exists('has_block') && has_block('woocommerce/checkout', wc_get_page_id('checkout'));
    }

    public static function validateVersionSupportBlocks(): bool
    {
        return self::wooCommerceVersionCompare(8.3) &&
            class_exists('\Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry');
    }

    /**
     * Before process submit, check fields
     */
    public function checkoutFieldProcess()
    {
        if (($_POST['payment_method'] ?? '') !== $this->id) {
            return;
        }

        $this->checkoutValidator()->validateCheckoutRequest($_POST, (float) WC()->cart->total);
    }

    /**
     * Process the payment for an order
     *
     * @param int $orderId
     * @return array|null
     */
    public function process_payment($orderId)
    {
        $order = wc_get_order($orderId);
        $paymentStatus = OrderMeta::get($order, OrderMeta::STATUS);

        if (self::validateVersionSupportBlocks()) {
            $this->checkoutValidator()->validateOrder($order);
        }

        if ($paymentStatus === StatusType::APPROVED_PARTIAL->value && $order->get_status() === 'pending') {
            return [
                'result' => 'success',
                'redirect' => urldecode((string) OrderMeta::get($order, OrderMeta::PROCESS_URL))
            ];
        }

        $tokenId = $this->postedTokenId();

        if ($tokenId) {
            return $this->payWithSavedCard($order, $tokenId);
        }

        if ($this->wantsToSaveCard($order)) {
            return $this->saveCardAndPay($order);
        }

        try {
            $response = $this->paymentProcessor()->createSession($order, $this->getPaymentReturnUrl($order));
        } catch (PlacetoPayServiceException $exception) {
            throw new Exception(__('Payment error: ', 'woocommerce-gateway-translations') . $exception->getMessage());
        } catch (Exception $exception) {
            $this->logger('Unhandled payment exception', 'request', 'error', [
                'event' => 'payment.request_exception',
                'order_id' => $order->get_id(),
                'message' => $exception->getMessage(),
            ]);

            wc_add_notice(__('Payment error: Server error internal.', 'woocommerce-gateway-translations'), 'error');

            return null;
        }

        // The lightbox opens the payment on the receipt page, with redirection the buyer goes straight to it.
        return [
            'result' => 'success',
            'redirect' => $this->gatewaySettings->useLightbox()
                ? add_query_arg('redirect-url', urlencode($response->processUrl()), $order->get_checkout_payment_url(true))
                : $response->processUrl(),
        ];
    }

    /**
     * Id of the saved card chosen in the checkout (`wc-{id}-payment-token`, also sent by the checkout block).
     */
    private function postedTokenId(): int
    {
        $tokenId = wc_clean(wp_unslash($_POST['wc-' . $this->id . '-payment-token'] ?? ''));

        return $this->supports('tokenization') && $tokenId !== 'new' ? absint($tokenId) : 0;
    }

    private function wantsToSaveCard(WC_Order $order): bool
    {
        $save = $_POST['wc-' . $this->id . '-new-payment-method'] ?? false;

        return $this->supports('tokenization')
            && $order->get_customer_id() > 0
            && filter_var($save, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * The buyer asked to save the card in the checkout: the card is saved first in a session of the service
     * (a session cannot have a payment and a subscription) and the order is charged with it on the return.
     *
     * @throws Exception When the session could not be created.
     */
    private function saveCardAndPay(WC_Order $order): array
    {
        try {
            $url = $this->cardEnrollment()->start((int) $order->get_customer_id(), $this->cardEnrollmentReturnUrl(), $order);
        } catch (Exception $exception) {
            throw new Exception(__('Payment error: ', 'woocommerce-gateway-translations') . $exception->getMessage());
        }

        $order->add_order_note(sprintf(
            __('Redirecting to %s to save the card, the order is charged with it on the return.', 'woocommerce-gateway-translations'),
            $this->getClient()
        ));
        $order->save();

        return ['result' => 'success', 'redirect' => $url];
    }

    /**
     * @throws Exception When the card cannot be used or the charge is not approved.
     */
    private function payWithSavedCard(WC_Order $order, int $tokenId): array
    {
        $token = $this->savedCards()->find($tokenId, get_current_user_id());

        if (!$token || $token->get_user_id() !== $order->get_customer_id()) {
            throw new Exception(__('The saved card cannot be used, choose another payment method.', 'woocommerce-gateway-translations'));
        }

        $order = $this->paymentProcessor()->chargeCard($order, $token);
        $this->clearCartAfterPayment($order);

        return ['result' => 'success', 'redirect' => $this->paidOrderUrl($order)];
    }

    private function paidOrderUrl(WC_Order $order): string
    {
        return add_query_arg([
            'order_key' => $order->get_order_key(),
            'payment_method' => CountryConfig::CLIENT_ID,
        ], $this->getRedirectUrl($order));
    }

    /**
     * After of process_payment, generate the payment block modal with form datas to sending
     *
     * @param $orderId
     */
    public function receiptPage($orderId): void
    {
        $order = $this->orders->find($orderId);

        if ($order) {
            $this->enqueueRedirectionScript($order);
        }
    }

    /**
     * Check if the response server is correct, callback
     * @return void
     */
    public function checkResponse()
    {
        @ob_clean();

        if (!empty($_REQUEST)) {
            header('HTTP/1.1 200 OK');
            do_action("placetopay_init", $_REQUEST);

            return;
        }

        wp_die(sprintf(__("%s Request Failure", 'woocommerce-gateway-translations'), $this->getClient()));
    }

    /**
     * After checkResponse, Process response and update order information
     */
    public function successfulRequest(array $params): void
    {
        // When the user is returned to the page specified by redirectUrl
        if (!empty($params['key']) && !empty($params['wc-api']) && !empty($params['order_id'])) {
            $order = $this->orders->find($params['order_id']);
            $requestId = $order ? OrderMeta::get($order, OrderMeta::REQUEST_ID) : '';

            if ($requestId) {
                try {
                    $transactionInfo = $this->client()->query((int) $requestId);
                } catch (Exception $exception) {
                    $transactionInfo = null;
                    $this->logger('Return session query failed', 'response', 'error', [
                        'event' => 'return.query_failed',
                        'order_id' => $order->get_id(),
                        'request_id' => $requestId,
                        'message' => $exception->getMessage(),
                    ]);
                }

                if ($transactionInfo) {
                    $this->returnProcess($params, $transactionInfo);
                }
            }
        }

        $redirectUrl = add_query_arg([
            'msg' => urlencode(__(
                'There was an error on the request. please contact the website administrator.',
                'woocommerce-gateway-translations'
            )),
            'type' => 'woocommerce-info'
        ], wc_get_checkout_url());

        wp_redirect($redirectUrl);

        exit;
    }

    public function returnProcess(array $params, RedirectInformation $transactionInfo, $isNotificationRequest = false)
    {
        $order = $this->findReturnOrder($params);

        if (!$order) {
            return;
        }

        $result = $this->resultHandler()->handle($order, $transactionInfo, (bool) $isNotificationRequest);

        if ($isNotificationRequest) {
            $this->logger(
                'Return completed for notification',
                'response',
                'info',
                [
                    'event' => 'return.completed',
                    'order_id' => $order->get_id(),
                    'status' => $transactionInfo->status()->status(),
                    'result' => $result,
                ]
            );

            return;
        }

        if ($order->has_status('failed')) {
            $this->backToCheckout(self::PAYMENT_RESULT_REJECTED, self::rejectedPaymentMessage());
        }

        $this->clearCartAfterPayment($order);

        wp_redirect($this->paidOrderUrl($order));

        exit;
    }

    /**
     * WooCommerce empties the cart only on the order received page (wc_clear_cart_after_payment), the buyer can
     * be sent to another page (redirect page setting). Same rule: the order of the checkout of the buyer went
     * through (not pending, failed or cancelled).
     */
    private function clearCartAfterPayment(WC_Order $order): void
    {
        if (!WC()->session || !WC()->cart || $order->has_status(['pending', 'failed', 'cancelled'])) {
            return;
        }

        $checkoutOrderIds = [
            (int) WC()->session->get('store_api_draft_order', 0),
            (int) WC()->session->get('order_awaiting_payment', 0),
        ];

        if (!in_array($order->get_id(), $checkoutOrderIds, true)) {
            return;
        }

        if (apply_filters('woocommerce_should_clear_cart_after_payment', true)) {
            WC()->cart->empty_cart();
        }
    }

    /**
     * Check if it has transactions with status pending and generate a message warning
     * @return void
     */
    public function checkoutMessage()
    {
        $order = $this->checkoutValidator()->findLastPendingOrder(get_current_user_id());

        if (!$order) {
            return;
        }

        $message = sprintf(
            __(
                'At this time your order #%s display a checkout transaction which is pending receipt of confirmation from your financial institution,
                please wait a few minutes and check back later to see if your payment was successfully confirmed. For more information about the current
                state of your operation you may contact our customer service line or send your concerns to the email %s and ask for the status of the transaction',
                'woocommerce-gateway-translations'
            ),
            (string)$order->get_id(),
            $this->gatewaySettings->merchantEmail()
        );

        echo "<div class='shop_table order_details'>
                <p scope='row'>{$message}</p>
            </div>";
    }

    /**
     * Check if Gateway can be display
     *
     * @return bool
     */
    public function is_available()
    {
        if ($this->enabled !== 'yes') {
            return false;
        }

        if (!$this->gatewaySettings->isTestMode()
            && (!$this->gatewaySettings->login() || !$this->gatewaySettings->tranKey())
        ) {
            return false;
        }

        return true;
    }

    public function logger(string $message, string $type, string $level = 'info', array $context = []): void
    {
        $this->gatewayLogger->log($message, $type, $level, $context);
    }

    /**
     * Return redirect url
     *
     * @param \WC_Order $order
     * @return false|string
     */
    public function getRedirectUrl($order)
    {
        $redirectPageId = $this->gatewaySettings->redirectPageId();

        if ($redirectPageId == 'default' || !$redirectPageId) {
            return $order->get_checkout_order_received_url();
        }

        if ($redirectPageId === 'my-orders') {
            return wc_get_account_endpoint_url(get_option('woocommerce_myaccount_orders_endpoint', 'orders'));
        }

        return get_permalink($redirectPageId);
    }

    /**
     * @param int|WC_Order $order
     * @return bool
     */
    public static function isPendingStatusOrder($order)
    {
        $order = $order instanceof WC_Order ? $order : wc_get_order($order);

        return $order instanceof WC_Order && OrderMeta::hasPendingPayment($order);
    }

    /**
     * Return the payment endpoint for url request-back
     * @return string
     */
    public static function getPaymentEndpoint()
    {
        return self::PAYMENT_ENDPOINT_NAMESPACE . self::PAYMENT_ENDPOINT_CALLBACK;
    }

    /**
     * @param $order
     * @return string
     */
    public static function getOrderNumber($order)
    {
        /** @var \WC_Order $order */
        return $order->get_order_number();
    }

    /**
     * While the order is placed and paid, it is still the order of the checkout in the session and the cart is
     * kept: a cart update or a checkout read of the Store API (opening the checkout page) replaces its payment
     * method with the default one of the buyer, only the id, the title is kept. It can happen while the payment
     * session is being created, before the order has its request id. The checkout sets the id and the title
     * together, so an order with the title of this gateway and another id was placed with this gateway.
     */
    public function keepPaymentMethodWhilePaying($order): void
    {
        if (!$order instanceof WC_Order
            || $order->get_payment_method() === $this->id
            || $order->get_payment_method_title() !== $this->get_title()
        ) {
            return;
        }

        $this->logger('Payment method of the order kept while paying', 'checkout', 'info', [
            'order_id' => $order->get_id(),
            'replaced_by' => $order->get_payment_method(),
        ]);

        $order->set_payment_method($this->id);
        $order->save();
    }

    public function cancelUnpaidOrder($cancel, $order): bool
    {
        if (!$order instanceof WC_Order) {
            return (bool) $cancel;
        }

        return (new UnpaidOrderGuard($this->resultHandler(), $this->gatewayLogger, [$this, 'client'], $this->id))
            ->shouldCancel((bool) $cancel, $order);
    }

    /**
     * Refund button of the order: reverses the approved transaction in the service.
     *
     * @param int $order_id
     * @param float|string|null $amount
     * @param string $reason
     * @return bool|\WP_Error
     */
    public function process_refund($order_id, $amount = null, $reason = '')
    {
        $order = wc_get_order($order_id);

        if (!$order instanceof WC_Order) {
            return false;
        }

        return (new RefundProcessor([$this, 'client'], new TransactionRepository(), $this->gatewayLogger, $this->getClient()))
            ->refund($order, (float) ($amount ?? $order->get_remaining_refund_amount()), (string) $reason);
    }

    /**
     * Queries the payment session of the order and applies its result, as the notification does.
     *
     * @return string Status of the session.
     * @throws Exception When the order has no payment session or the query fails.
     */
    public function queryPaymentStatus(WC_Order $order): string
    {
        $requestId = (int) OrderMeta::get($order, OrderMeta::REQUEST_ID);

        if (!$requestId) {
            throw new Exception('The order has no payment session.');
        }

        try {
            $session = $this->client()->query($requestId);
        } catch (Exception $exception) {
            $this->logger('Status query failed', 'admin', 'error', [
                'event' => 'admin.status_query_failed',
                'order_id' => $order->get_id(),
                'request_id' => $requestId,
                'message' => $exception->getMessage(),
            ]);

            throw $exception;
        }

        $this->logger('Status queried from the order', 'admin', 'info', [
            'event' => 'admin.status_queried',
            'order_id' => $order->get_id(),
            'request_id' => $requestId,
            'status' => $session->status()->status(),
        ]);

        $this->resultHandler()->handle($order, $session, true);

        return $session->status()->status();
    }

    public static function processPendingOrders(): void
    {
        (new self())->pendingOrdersProcessor()->processAll();
    }

    /**
     * @param $orderId
     * @param $requestId
     */
    public static function processPendingOrder($orderId, $requestId)
    {
        $gatewayMethod = new self();
        $order = $gatewayMethod->orders->find($orderId);

        if ($order) {
            $gatewayMethod->pendingOrdersProcessor()->process($order, (string) $requestId);
        }
    }

    /**
     * Return the gateway's icon.
     * @return string
     */
    public function get_icon()
    {
        $icon = '';

        if ($this->icon) {
            $icon = sprintf(
                '<img src="%s" style="max-height: 24px; max-width: 200px;" alt="%s"/>',
                WC_HTTPS::force_https_url($this->icon),
                esc_attr($this->get_title())
            );
        }

        return apply_filters('woocommerce_gateway_icon', $icon, $this->id);
    }

    /**
     * Get pages for return page setting
     *
     * @param boolean $title Title of the page
     * @return array
     */
    public function getPages($title = false)
    {
        $pageList = [
            'default' => __('Default Page', 'woocommerce-gateway-translations'),
        ];

        if ($title) {
            $pageList[] = $title;
        }

        $pageList['my-orders'] = __('My Orders', 'woocommerce-gateway-translations');

        return $pageList;
    }

    public function getDiscounts(): array
    {
        return [
            Discount::UY_NONE => __(Discount::UY_NONE, 'woocommerce-gateway-translations'),
            Discount::UY_IVA_REFUND => __(Discount::UY_IVA_REFUND, 'woocommerce-gateway-translations'),
            Discount::UY_IMESI_REFUND => __(Discount::UY_IMESI_REFUND, 'woocommerce-gateway-translations'),
            Discount::UY_FINANCIAL_INCLUSION => __(Discount::UY_FINANCIAL_INCLUSION, 'woocommerce-gateway-translations'),
            Discount::UY_AFAM_REFUND => __(Discount::UY_AFAM_REFUND, 'woocommerce-gateway-translations'),
            Discount::UY_TAX_REFUND => __(Discount::UY_TAX_REFUND, 'woocommerce-gateway-translations'),
        ];
    }

    public function getEnvironments(): array
    {
        $options = [
            Environment::DEV => __('Development', 'woocommerce-gateway-translations'),
            Environment::TEST => __('Test', 'woocommerce-gateway-translations'),
            Environment::UAT => __('UAT', 'woocommerce-gateway-translations'),
            Environment::PROD => __('Production', 'woocommerce-gateway-translations'),
        ];

        $endpoints = CountryConfig::getEndpoints();

        foreach (array_keys($options) as $key) {
            if (!array_key_exists($key, $endpoints)) {
                unset($options[$key]);
            }
        }

        if ((defined('WP_DEBUG') && WP_DEBUG) || CountryConfig::COUNTRY_CODE === Country::CO) {
            $options[Environment::CUSTOM] = __('Custom', 'woocommerce-gateway-translations');
        }

        return $options;
    }

    public function getListOptionExpirationMinutes(): array
    {
        $options = [];
        $format = '%d %s';
        $minutes = 10;

        while ($minutes <= self::EXPIRATION_TIME_MINUTES_LIMIT) {
            if ($minutes < 60) {
                $options[$minutes] = sprintf($format, $minutes, __('Minutes', 'woocommerce-gateway-translations'));
                $minutes += 10;
            } elseif ($minutes >= 60 && $minutes < 1440) {
                $options[$minutes] = sprintf($format, $minutes / 60, __('Hour(s)', 'woocommerce-gateway-translations'));
                $minutes += 60;
            } else {
                $options[$minutes] = sprintf($format, $minutes / 1440, __('Day(s)', 'woocommerce-gateway-translations'));
                $minutes += 1440;
            }
        }

        return $options;
    }

    public function getListTaxes(): array
    {
        $formatTaxItem = '%s( %s ) - %s - %s %%';
        $taxList = [];

        $taxes = \WC_Tax::find_rates(['country' => CountryConfig::COUNTRY_CODE]);
        foreach ($taxes as $taxId => $tax) {
            $taxList[$taxId . '_'] = sprintf(
                $formatTaxItem,
                CountryConfig::COUNTRY_NAME,
                CountryConfig::COUNTRY_CODE,
                $tax['label'],
                $tax['rate']
            );
        }

        return $taxList;
    }

    public function getClient(): string
    {
        return $this->title;
    }

    public function getCountry(): string
    {
        return CountryConfig::COUNTRY_CODE;
    }

    /**
     * @param $version
     * @param string $operator
     * @return bool
     */
    public static function wooCommerceVersionCompare($version, $operator = '>=')
    {
        return defined('WC_VERSION') && version_compare(
                WC_VERSION,
                $version,
                $operator
            );
    }

    /**
     * @throws Exception When the credentials or the service url are not configured.
     */
    public function client(): PlacetoPay
    {
        if ($this->placetopay instanceof PlacetoPay) {
            return $this->placetopay;
        }

        try {
            $this->placetopay = $this->clientFor(
                $this->gatewaySettings->login(),
                $this->gatewaySettings->tranKey(),
                $this->gatewaySettings->serviceUrl()
            );
        } catch (Exception $ex) {
            $this->logger(
                'PlacetoPay initialization failed',
                'init',
                'error',
                [
                    'event' => 'placetopay.init_failed',
                    'message' => $ex->getMessage(),
                ]
            );

            throw $ex;
        }

        return $this->placetopay;
    }

    /**
     * Client with the given credentials, used by client() and to test credentials before they are saved.
     *
     * @throws Exception When the credentials or the service url are missing.
     */
    public function clientFor(?string $login, ?string $tranKey, ?string $serviceUrl): PlacetoPay
    {
        return new PlacetoPay([
            'login' => $login,
            'tranKey' => $tranKey,
            'baseUrl' => $serviceUrl,
            'headers' => $this->getHeaders(),
            'logger' => $this->gatewayLogger->sdkLogger(),
        ]);
    }

    private function getHeaders(): array
    {
        $domain = $_SERVER['HTTP_HOST'] ?? ($_SERVER['SERVER_NAME'] ?? 'localhost');
        $version = self::VERSION;
        $wooCommerceVersion = defined('WC_VERSION') ? WC_VERSION : '';

        return [
            'User-Agent' => "woocommerce-gateway-placetopay/{$version} (origin:$domain; vr:" . $wooCommerceVersion . ')',
            'X-Source-Platform' => 'woocommerce',
        ];
    }

    private function resolveServiceUrl(string $environmentMode): ?string
    {
        return $this->serviceUrlFor($environmentMode, (string) $this->get_option('custom_connection_url'));
    }

    /**
     * Service url of an environment, the custom one uses the given url.
     */
    public function serviceUrlFor(string $environmentMode, string $customUrl = ''): ?string
    {
        if ($environmentMode === Environment::CUSTOM) {
            return $customUrl === '' ? null : $customUrl;
        }

        $environments = CountryConfig::getEndpoints();

        return $environments[$environmentMode] ?? $environments[Environment::TEST] ?? null;
    }

    /**
     * Get the class name with namespaces modificated
     *
     * @param boolean $lowercase
     * @return string
     */
    private function getClassName($lowercase = false)
    {
        return str_replace("\\", "_", $lowercase ? strtolower(get_class($this)) : get_class($this));
    }

    private function findReturnOrder(array $params): ?WC_Order
    {
        $orderKey = explode('-', (string) ($params['key'] ?? ''))[0];
        $order = $this->orders->find($params['order_id'] ?? null) ?: $this->orders->findByOrderKey($orderKey);

        if ($order && ($orderKey === '' || $order->get_order_key() === $orderKey)) {
            return $order;
        }

        $this->logger(
            'Order Key does not match invoice.',
            'response',
            'error',
            [
                'event' => 'order.key_mismatch',
                'order_id' => $order ? $order->get_id() : null,
            ]
        );

        return null;
    }

    private function enqueueRedirectionScript(WC_Order $order): void
    {
        $processUrl = $this->getProcessUrl($order);

        if ($processUrl === '') {
            $this->logger(
                'Process url not available to build the web checkout script',
                'receipt',
                'error',
                [
                    'event' => 'payment.process_url_missing',
                    'order_id' => $order->get_id(),
                ]
            );

            return;
        }

        (new RedirectionScript($this->gatewaySettings))->enqueue($processUrl, $this->getPaymentReturnUrl($order));
    }

    private function getProcessUrl(WC_Order $order): string
    {
        $processUrl = urldecode((string) OrderMeta::get($order, OrderMeta::PROCESS_URL));

        if ($processUrl === '' || !filter_var($processUrl, FILTER_VALIDATE_URL)) {
            return '';
        }

        $scheme = strtolower((string) parse_url($processUrl, PHP_URL_SCHEME));

        if (!in_array($scheme, ['http', 'https'], true)) {
            return '';
        }

        return esc_url_raw($processUrl);
    }

    private function getPaymentReturnUrl(WC_Order $order): string
    {
        $redirectUrl = $this->getRedirectUrl($order);

        return add_query_arg([
            'wc-api' => $this->getClassName(),
            'order_id' => $order->get_id(),
            'key' => $order->get_order_key(),
        ], $redirectUrl);
    }

    private function checkoutValidator(): CheckoutValidator
    {
        return new CheckoutValidator($this->gatewaySettings, $this->orders, $this->id);
    }

    private function resultHandler(): PaymentResultHandler
    {
        if ($this->resultHandler === null) {
            $this->resultHandler = new PaymentResultHandler(
                $this->gatewaySettings,
                $this->gatewayLogger,
                new PaymentNoteFormatter(),
                $this->recorder()
            );
        }

        return $this->resultHandler;
    }

    public function recorder(): TransactionRecorder
    {
        if ($this->recorder === null) {
            $this->recorder = new TransactionRecorder(
                new TransactionRepository(),
                $this->gatewaySettings->environment(),
                function (string $message, array $context) {
                    $this->logger($message, 'transactions', 'error', $context);
                }
            );
        }

        return $this->recorder;
    }

    public function savedCards(): SavedCards
    {
        if ($this->savedCards === null) {
            $this->savedCards = new SavedCards(
                $this->id,
                (string) $this->gatewaySettings->environment(),
                [$this, 'client'],
                $this->gatewayLogger
            );
        }

        return $this->savedCards;
    }

    private function cardEnrollment(): CardEnrollment
    {
        return new CardEnrollment(
            [$this, 'client'],
            $this->requestFactory(),
            $this->savedCards(),
            $this->recorder(),
            new TransactionRepository(),
            $this->gatewayLogger,
            $this->getClient()
        );
    }

    private function paymentProcessor(): PaymentProcessor
    {
        return new PaymentProcessor(
            [$this, 'client'],
            $this->requestFactory(),
            $this->resultHandler(),
            $this->recorder(),
            $this->gatewayLogger,
            $this->gatewaySettings,
            $this->orders,
            new OrderLock()
        );
    }

    private function requestFactory(): PaymentRequestFactory
    {
        return new PaymentRequestFactory($this->gatewaySettings, new TaxResolver($this->gatewaySettings));
    }

    private function pendingOrdersProcessor(): PendingOrdersProcessor
    {
        return new PendingOrdersProcessor(
            $this->orders,
            $this->resultHandler(),
            $this->gatewayLogger,
            [$this, 'client'],
            $this->id
        );
    }
}
