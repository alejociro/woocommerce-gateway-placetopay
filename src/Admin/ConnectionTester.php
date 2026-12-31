<?php

namespace PlacetoPay\PaymentMethod\Admin;

use PlacetoPay\PaymentMethod\GatewayMethod;
use Throwable;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

/**
 * Checks the credentials against the payment service before they are saved.
 *
 * It queries a session that does not exist: with valid credentials the service answers that the session
 * does not exist, with invalid credentials it answers the authentication error (reason 401).
 */
class ConnectionTester
{
    const OK = 'ok';

    const INVALID_CREDENTIALS = 'invalid_credentials';

    const ERROR = 'error';

    const AUTHENTICATION_FAILED_REASON = '401';

    /**
     * @var GatewayMethod
     */
    private $gateway;

    public function __construct(GatewayMethod $gateway)
    {
        $this->gateway = $gateway;
    }

    /**
     * Tests the saved settings.
     */
    public function testSaved(): array
    {
        return $this->test(
            (string) $this->gateway->get_option('enviroment_mode'),
            (string) $this->gateway->get_option('login'),
            '',
            (string) $this->gateway->get_option('custom_connection_url')
        );
    }

    /**
     * @param string $tranKey Empty to use the saved one.
     */
    public function test(string $environment, string $login, string $tranKey, string $customUrl = ''): array
    {
        $tranKey = $tranKey !== '' ? $tranKey : (string) $this->gateway->get_option('tran_key');
        $url = $this->gateway->serviceUrlFor($environment, $customUrl);

        if (!$url) {
            return $this->result(self::ERROR, __('The connection URL of the environment is missing.', 'woocommerce-gateway-translations'));
        }

        if ($login === '' || $tranKey === '') {
            return $this->result(self::ERROR, __('Enter the login and the transactional key.', 'woocommerce-gateway-translations'), $url);
        }

        try {
            $status = $this->gateway->clientFor($login, $tranKey, $url)->query(1)->status();
        } catch (Throwable $exception) {
            $cause = $exception->getPrevious() ? $exception->getPrevious()->getMessage() : $exception->getMessage();

            return $this->result(
                self::ERROR,
                sprintf(__('Could not connect to %s: %s', 'woocommerce-gateway-translations'), $url, $cause),
                $url
            );
        }

        if ($status->reason() === self::AUTHENTICATION_FAILED_REASON) {
            return $this->result(
                self::INVALID_CREDENTIALS,
                sprintf(__('The credentials were rejected: %s', 'woocommerce-gateway-translations'), $status->message()),
                $url
            );
        }

        return $this->result(self::OK, __('The credentials are valid.', 'woocommerce-gateway-translations'), $url);
    }

    private function result(string $status, string $message, ?string $url = null): array
    {
        return [
            'status' => $status,
            'message' => $message,
            'url' => $url,
        ];
    }
}
