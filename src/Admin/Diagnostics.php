<?php

namespace PlacetoPay\PaymentMethod\Admin;

use Automattic\WooCommerce\Utilities\OrderUtil;
use PlacetoPay\PaymentMethod\Constants\Environment;
use PlacetoPay\PaymentMethod\CountryConfig;
use PlacetoPay\PaymentMethod\GatewayMethod;
use PlacetoPay\PaymentMethod\Order\OrderRepository;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

/**
 * State of the server, the store and the integration, so support can check a store without access to the server.
 */
class Diagnostics
{
    const OK = 'ok';

    const WARNING = 'warning';

    const ERROR = 'error';

    const INFO = 'info';

    const MIN_PHP = '8.1';

    const MIN_WORDPRESS = '6.5';

    const MIN_WOOCOMMERCE = '9.3';

    /**
     * Pending orders are checked by the scheduled task; older than this the task is probably not running.
     */
    const PENDING_ORDERS_CHECK_MAX_AGE = DAY_IN_SECONDS;

    /**
     * @var GatewayMethod
     */
    private $gateway;

    /**
     * @var ConnectionTester
     */
    private $connection;

    public function __construct(GatewayMethod $gateway, ConnectionTester $connection)
    {
        $this->gateway = $gateway;
        $this->connection = $connection;
    }

    public static function recordNotification(): void
    {
        update_option(self::lastNotificationOption(), time(), false);
    }

    public static function recordPendingOrdersCheck(): void
    {
        update_option(self::lastPendingOrdersCheckOption(), time(), false);
    }

    public function groups(): array
    {
        return [
            [
                'id' => 'server',
                'title' => __('Server', 'woocommerce-gateway-translations'),
                'items' => $this->server(),
            ],
            [
                'id' => 'store',
                'title' => __('Store', 'woocommerce-gateway-translations'),
                'items' => $this->store(),
            ],
            [
                'id' => 'integration',
                'title' => $this->gateway->getClient(),
                'items' => $this->integration(),
            ],
        ];
    }

    private function server(): array
    {
        $items = [
            $this->minimumVersion(__('PHP version', 'woocommerce-gateway-translations'), PHP_VERSION, self::MIN_PHP),
        ];

        $extensions = [
            'curl' => [self::WARNING, __('Recommended to connect with the payment service.', 'woocommerce-gateway-translations')],
            'json' => [self::ERROR, __('Required.', 'woocommerce-gateway-translations')],
            'openssl' => [self::ERROR, __('Required for secure connections.', 'woocommerce-gateway-translations')],
        ];

        foreach ($extensions as $extension => [$missingStatus, $help]) {
            $loaded = extension_loaded($extension);

            $items[] = $this->item(
                sprintf(__('PHP extension %s', 'woocommerce-gateway-translations'), $extension),
                $loaded ? __('Installed', 'woocommerce-gateway-translations') : __('Missing', 'woocommerce-gateway-translations'),
                $loaded ? self::OK : $missingStatus,
                $loaded ? '' : $help
            );
        }

        return $items;
    }

    private function store(): array
    {
        $isProduction = $this->gateway->get_option('enviroment_mode') === Environment::PROD;
        $usesHttps = wc_site_is_https();

        return [
            $this->minimumVersion(__('WordPress version', 'woocommerce-gateway-translations'), get_bloginfo('version'), self::MIN_WORDPRESS),
            $this->minimumVersion(__('WooCommerce version', 'woocommerce-gateway-translations'), defined('WC_VERSION') ? WC_VERSION : '', self::MIN_WOOCOMMERCE),
            $this->item(
                __('Order storage', 'woocommerce-gateway-translations'),
                class_exists(OrderUtil::class) && OrderUtil::custom_orders_table_usage_is_enabled()
                    ? __('High-performance order storage (HPOS)', 'woocommerce-gateway-translations')
                    : __('WordPress posts storage', 'woocommerce-gateway-translations'),
                self::INFO
            ),
            $this->item(
                __('Checkout', 'woocommerce-gateway-translations'),
                function_exists('has_block') && has_block('woocommerce/checkout', wc_get_page_id('checkout'))
                    ? __('Checkout block', 'woocommerce-gateway-translations')
                    : __('Classic checkout (shortcode)', 'woocommerce-gateway-translations'),
                self::INFO
            ),
            $this->item(
                __('Currency', 'woocommerce-gateway-translations'),
                get_woocommerce_currency(),
                self::INFO
            ),
            $this->item(
                __('Secure connection (HTTPS)', 'woocommerce-gateway-translations'),
                $usesHttps ? __('Yes', 'woocommerce-gateway-translations') : __('No', 'woocommerce-gateway-translations'),
                $usesHttps ? self::OK : ($isProduction ? self::ERROR : self::WARNING),
                $usesHttps ? '' : __('The store must use HTTPS to receive payments in production.', 'woocommerce-gateway-translations')
            ),
        ];
    }

    private function integration(): array
    {
        $environments = $this->gateway->getEnvironments();
        $environment = (string) $this->gateway->get_option('enviroment_mode');
        $connection = $this->connection->testSaved();

        $items = [
            $this->item(
                __('Payment method', 'woocommerce-gateway-translations'),
                $this->gateway->enabled === 'yes' ? __('Enabled', 'woocommerce-gateway-translations') : __('Disabled', 'woocommerce-gateway-translations'),
                $this->gateway->enabled === 'yes' ? self::OK : self::WARNING
            ),
            $this->item(
                __('Environment', 'woocommerce-gateway-translations'),
                trim(($environments[$environment] ?? $environment) . ' ' . ($connection['url'] ? '(' . $connection['url'] . ')' : '')),
                self::INFO
            ),
            $this->item(
                __('Connection and credentials', 'woocommerce-gateway-translations'),
                $connection['message'],
                $connection['status'] === ConnectionTester::OK ? self::OK : self::ERROR
            ),
            $this->item(
                __('Notification URL', 'woocommerce-gateway-translations'),
                AdminPage::notificationUrl(),
                self::INFO
            ),
            $this->lastTime(
                __('Last notification received', 'woocommerce-gateway-translations'),
                (int) get_option(self::lastNotificationOption(), 0),
                null,
                sprintf(
                    __('%s notifies each payment result to the notification URL. If none arrive, check that the URL is reachable from the internet.', 'woocommerce-gateway-translations'),
                    $this->gateway->getClient()
                )
            ),
        ];

        $pendingOrders = count((new OrderRepository())->findPendingWithPaymentSession($this->gateway->id));

        $items[] = $this->item(
            __('Orders waiting for the payment result', 'woocommerce-gateway-translations'),
            (string) $pendingOrders,
            self::INFO
        );

        $items[] = $this->lastTime(
            __('Last check of pending orders', 'woocommerce-gateway-translations'),
            (int) get_option(self::lastPendingOrdersCheckOption(), 0),
            $pendingOrders > 0 ? self::PENDING_ORDERS_CHECK_MAX_AGE : null,
            __('Pending orders are checked by the scheduled task, configure it in the server cron with the path of the configuration page.', 'woocommerce-gateway-translations')
        );

        return $items;
    }

    /**
     * @param int|null $maxAge Seconds after which the time is a warning, null when it is only information.
     */
    private function lastTime(string $label, int $timestamp, ?int $maxAge, string $help): array
    {
        if (!$timestamp) {
            return $this->item($label, __('Never', 'woocommerce-gateway-translations'), $maxAge ? self::WARNING : self::INFO, $help);
        }

        $old = $maxAge && time() - $timestamp > $maxAge;

        return $this->item(
            $label,
            sprintf(
                __('%s ago (%s)', 'woocommerce-gateway-translations'),
                human_time_diff($timestamp),
                wp_date(get_option('date_format') . ' ' . get_option('time_format'), $timestamp)
            ),
            $old ? self::WARNING : ($maxAge ? self::OK : self::INFO),
            $old ? $help : ''
        );
    }

    private function minimumVersion(string $label, string $version, string $minimum): array
    {
        $supported = $version !== '' && version_compare($version, $minimum, '>=');

        return $this->item(
            $label,
            $version,
            $supported ? self::OK : self::ERROR,
            $supported ? '' : sprintf(__('Version %s or higher is required.', 'woocommerce-gateway-translations'), $minimum)
        );
    }

    private function item(string $label, string $value, string $status, string $help = ''): array
    {
        return [
            'label' => $label,
            'value' => $value,
            'status' => $status,
            'help' => $help,
        ];
    }

    private static function lastNotificationOption(): string
    {
        return str_replace('-', '_', CountryConfig::CLIENT_ID) . '_last_notification_at';
    }

    private static function lastPendingOrdersCheckOption(): string
    {
        return str_replace('-', '_', CountryConfig::CLIENT_ID) . '_last_pending_orders_check_at';
    }
}
