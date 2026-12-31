<?php

namespace PlacetoPay\PaymentMethod\Payment;

use PlacetoPay\PlacetoPaySdk\Entities\PaymentModifier;
use PlacetoPay\PaymentMethod\Constants\Country;
use PlacetoPay\PaymentMethod\Constants\Discount;
use PlacetoPay\PaymentMethod\GatewaySettings;
use PlacetoPay\PaymentMethod\RemoteAddress;
use WC_Customer;
use WC_Order;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

class PaymentRequestFactory
{
    /**
     * @var GatewaySettings
     */
    private $settings;

    /**
     * @var TaxResolver
     */
    private $taxes;

    public function __construct(GatewaySettings $settings, TaxResolver $taxes)
    {
        $this->settings = $settings;
        $this->taxes = $taxes;
    }

    public function create(WC_Order $order, string $returnUrl): array
    {
        $request = array_merge($this->context(), $this->redirection($returnUrl), [
            'buyer' => $this->buyer($order),
            'payment' => $this->payment($order),
            'fields' => $this->fields($order),
        ]);

        $request['payment']['allowPartial'] = $this->settings->allowPartialPayments();

        return $request;
    }

    /**
     * Charge of a saved card, without redirection: the payer is the buyer of the order.
     */
    public function collect(WC_Order $order, string $token): array
    {
        $buyer = $this->buyer($order);

        return array_merge($this->context(), [
            'payer' => $buyer,
            'buyer' => $buyer,
            'payment' => $this->payment($order),
            'fields' => $this->fields($order),
            'instrument' => ['token' => ['token' => $token]],
        ]);
    }

    /**
     * Session to save a card, without a payment: the service does not allow a payment and a subscription in the
     * same session.
     */
    public function enrollment(WC_Customer $customer, string $reference, string $returnUrl): array
    {
        return array_merge($this->context(), $this->redirection($returnUrl), [
            'payer' => [
                'name' => $customer->get_billing_first_name() ?: $customer->get_first_name(),
                'surname' => $customer->get_billing_last_name() ?: $customer->get_last_name(),
                'email' => $customer->get_billing_email() ?: $customer->get_email(),
                'mobile' => $customer->get_billing_phone(),
            ],
            'subscription' => [
                'reference' => $reference,
                'description' => sprintf(__('Card saved on %s', 'woocommerce-gateway-translations'), $this->settings->client()),
            ],
        ]);
    }

    private function context(): array
    {
        return [
            'locale' => get_locale(),
            'ipAddress' => (new RemoteAddress())->getIpAddress(),
            'userAgent' => $_SERVER['HTTP_USER_AGENT'] ?? '',
        ];
    }

    private function redirection(string $returnUrl): array
    {
        return [
            'expiration' => date('c', strtotime($this->settings->expirationMinutes() . ' minutes')),
            'returnUrl' => $returnUrl,
            'noBuyerFill' => !$this->settings->fillBuyerInformation(),
            'skipResult' => $this->settings->skipResult(),
        ];
    }

    private function buyer(WC_Order $order): array
    {
        return [
            'name' => $order->get_billing_first_name(),
            'surname' => $order->get_billing_last_name(),
            'email' => $order->get_billing_email(),
            'company' => $order->get_billing_company(),
            'mobile' => $order->get_billing_phone(),
            'address' => [
                'street' => $order->get_billing_address_1() . ' ' . $order->get_billing_address_2(),
                'city' => $order->get_billing_city(),
                'state' => $order->get_billing_state(),
                'country' => $order->get_billing_country(),
                'postalCode' => $order->get_billing_postcode(),
            ],
        ];
    }

    private function payment(WC_Order $order): array
    {
        $orderNumber = $order->get_order_number();
        $payment = [
            'reference' => $orderNumber,
            'description' => sprintf(__('Payment on %s No: %s', 'woocommerce-gateway-translations'), $this->settings->client(), $orderNumber),
            'amount' => [
                'currency' => $this->settings->currency(),
                'total' => $order->get_total(),
            ],
        ];

        $modifiers = $this->modifiers();

        if ($modifiers !== []) {
            $payment['modifiers'] = $modifiers;
        }

        $taxes = count($order->get_taxes()) > 0 ? $this->taxes->resolve($order) : [];

        if (!empty($taxes)) {
            $payment['amount']['taxes'] = $taxes;
        }

        return $payment;
    }

    private function fields(WC_Order $order): array
    {
        return [
            [
                'keyword' => 'orderKey',
                'value' => $order->get_order_key(),
                'displayOn' => 'none',
            ],
        ];
    }

    /**
     * @return PaymentModifier[]
     */
    private function modifiers(): array
    {
        if ($this->settings->countryCode() !== Country::UY) {
            return [];
        }

        $discountCode = $this->settings->discountCode();

        if ($discountCode === Discount::UY_NONE) {
            return [];
        }

        return [
            new PaymentModifier(
                type: PaymentModifier::TYPE_FEDERAL_GOVERNMENT,
                code: $discountCode,
                additional: ['invoice' => $this->settings->invoice()],
            )
        ];
    }
}
