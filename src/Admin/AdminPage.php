<?php

namespace PlacetoPay\PaymentMethod\Admin;

use PlacetoPay\PaymentMethod\Constants\Environment;
use PlacetoPay\PaymentMethod\CountryConfig;
use PlacetoPay\PaymentMethod\GatewayMethod;
use PlacetoPay\PaymentMethod\Transactions\TransactionRepository;
use WP_REST_Request;
use WP_REST_Response;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

/**
 * Admin page of the gateway (WooCommerce > {client}): settings, logs and diagnostics.
 *
 * The page is a React app built with the WordPress components (`admin/src`, built to `assets/build`), React and
 * the components are the ones of WordPress. The data is read and saved with the REST routes of this class.
 */
class AdminPage
{
    const CAPABILITY = 'manage_woocommerce';

    const SCRIPT_FILE = 'assets/build/admin.js';

    const STYLE_FILE = 'assets/build/style-admin.css';

    const TABS = ['settings', 'transactions', 'cards', 'logs', 'diagnostics'];

    /**
     * @var GatewayMethod
     */
    private $gateway;

    /**
     * @var string
     */
    private $pluginFile;

    public function __construct(GatewayMethod $gateway, string $pluginFile)
    {
        $this->gateway = $gateway;
        $this->pluginFile = $pluginFile;
    }

    public static function slug(): string
    {
        return CountryConfig::CLIENT_ID;
    }

    public static function url(string $tab = ''): string
    {
        $args = ['page' => self::slug()];

        if ($tab !== '') {
            $args['tab'] = $tab;
        }

        return add_query_arg($args, admin_url('admin.php'));
    }

    public static function notificationUrl(): string
    {
        return rest_url(GatewayMethod::getPaymentEndpoint());
    }

    public static function restNamespace(): string
    {
        return GatewayMethod::PAYMENT_ENDPOINT_NAMESPACE;
    }

    public function register(): void
    {
        add_action('admin_menu', [$this, 'addMenu']);
        add_action('admin_enqueue_scripts', [$this, 'enqueueAssets']);
        add_action('rest_api_init', [$this, 'registerRoutes']);
        add_action('admin_notices', [$this, 'showPageOnWooCommerceSettings']);
    }

    public function addMenu(): void
    {
        add_submenu_page(
            'woocommerce',
            $this->gateway->getClient(),
            $this->gateway->getClient(),
            self::CAPABILITY,
            self::slug(),
            [$this, 'render']
        );
    }

    public function render(): void
    {
        printf(
            // WordPress shows the admin notices after .wp-header-end, above the page.
            '<div class="wrap p2p-admin-wrap"><hr class="wp-header-end"><div id="p2p-admin" data-config="%s"></div></div>',
            esc_attr(wp_json_encode($this->config()))
        );
    }

    public function enqueueAssets(string $hook): void
    {
        if ($hook !== get_plugin_page_hookname(self::slug(), 'woocommerce')) {
            return;
        }

        $directory = plugin_dir_path($this->pluginFile);
        $assetFile = $directory . 'assets/build/admin.asset.php';

        // Built by `npm run build`, the white label build runs it.

        if (!file_exists($assetFile)) {
            return;
        }

        $asset = include $assetFile;
        $handle = self::slug() . '-admin';

        wp_enqueue_script(
            $handle,
            plugins_url(self::SCRIPT_FILE, $this->pluginFile),
            array_merge($asset['dependencies'], ['wp-api-fetch']),
            $asset['version'],
            true
        );

        wp_enqueue_style('wp-components');

        if (file_exists($directory . self::STYLE_FILE)) {
            wp_enqueue_style($handle, plugins_url(self::STYLE_FILE, $this->pluginFile), ['wp-components'], $asset['version']);
            wp_style_add_data($handle, 'rtl', 'replace');
        }
    }

    /**
     * The WooCommerce payments settings of the gateway still work, they show where the new page is.
     */
    public function showPageOnWooCommerceSettings(): void
    {
        if (($_GET['page'] ?? '') !== 'wc-settings' || ($_GET['section'] ?? '') !== $this->gateway->id) {
            return;
        }

        printf(
            '<div class="notice notice-info"><p>%s <a href="%s">%s</a></p></div>',
            esc_html(sprintf(__('%s has its own page with the settings by section, the logs and the diagnostics.', 'woocommerce-gateway-translations'), $this->gateway->getClient())),
            esc_url(self::url()),
            esc_html__('Go to the page', 'woocommerce-gateway-translations')
        );
    }

    public function registerRoutes(): void
    {
        $permission = function () {
            return current_user_can(self::CAPABILITY);
        };

        register_rest_route(self::restNamespace(), '/admin/settings', [
            'methods' => 'POST',
            'callback' => [$this, 'saveSettings'],
            'permission_callback' => $permission,
        ]);

        register_rest_route(self::restNamespace(), '/admin/connection', [
            'methods' => 'POST',
            'callback' => [$this, 'testConnection'],
            'permission_callback' => $permission,
        ]);

        register_rest_route(self::restNamespace(), '/admin/transactions', [
            'methods' => 'GET',
            'callback' => [$this, 'transactions'],
            'permission_callback' => $permission,
        ]);

        register_rest_route(self::restNamespace(), '/admin/cards', [
            'methods' => 'GET',
            'callback' => [$this, 'cards'],
            'permission_callback' => $permission,
        ]);

        register_rest_route(self::restNamespace(), '/admin/cards/(?P<id>\d+)', [
            'methods' => 'DELETE',
            'callback' => [$this, 'deleteCard'],
            'permission_callback' => $permission,
        ]);

        register_rest_route(self::restNamespace(), '/admin/logs', [
            'methods' => 'GET',
            'callback' => [$this, 'logs'],
            'permission_callback' => $permission,
        ]);

        register_rest_route(self::restNamespace(), '/admin/logs/(?P<name>[a-z0-9_.-]+)', [
            'methods' => 'GET',
            'callback' => [$this, 'logFile'],
            'permission_callback' => $permission,
        ]);

        register_rest_route(self::restNamespace(), '/admin/diagnostics', [
            'methods' => 'GET',
            'callback' => [$this, 'diagnostics'],
            'permission_callback' => $permission,
        ]);
    }

    public function saveSettings(WP_REST_Request $request): WP_REST_Response
    {
        $schema = new SettingsSchema($this->gateway);
        $errors = $schema->save((array) $request->get_param('values'));

        return new WP_REST_Response([
            'errors' => array_values(array_map('wp_strip_all_tags', $errors)),
            'values' => $schema->values(),
            'secrets' => $schema->toArray()['secrets'],
        ], $errors ? 422 : 200);
    }

    public function testConnection(WP_REST_Request $request): WP_REST_Response
    {
        return new WP_REST_Response((new ConnectionTester($this->gateway))->test(
            (string) $request->get_param('environment'),
            trim((string) $request->get_param('login')),
            trim((string) $request->get_param('tranKey')),
            trim((string) $request->get_param('customUrl'))
        ));
    }

    public function transactions(WP_REST_Request $request): WP_REST_Response
    {
        $filters = [];

        foreach (['search', 'status', 'environment', 'type', 'from', 'to'] as $filter) {
            $filters[$filter] = sanitize_text_field((string) $request->get_param($filter));
        }

        foreach (['from', 'to'] as $date) {
            if ($filters[$date] !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $filters[$date])) {
                $filters[$date] = '';
            }
        }

        return new WP_REST_Response($this->transactionsView()->search($filters, (int) $request->get_param('page') ?: 1));
    }

    public function cards(WP_REST_Request $request): WP_REST_Response
    {
        return new WP_REST_Response($this->savedCardsView()->search(
            sanitize_text_field((string) $request->get_param('search')),
            (int) $request->get_param('page') ?: 1
        ));
    }

    public function deleteCard(WP_REST_Request $request): WP_REST_Response
    {
        $token = \WC_Payment_Tokens::get((int) $request->get_param('id'));

        if (!$token || $token->get_gateway_id() !== $this->gateway->id) {
            return new WP_REST_Response(['message' => __('The card does not exist.', 'woocommerce-gateway-translations')], 404);
        }

        $invalidated = $this->gateway->savedCards()->delete($token);

        return new WP_REST_Response([
            'message' => $invalidated
                ? __('Card deleted.', 'woocommerce-gateway-translations')
                : sprintf(__('Card deleted from the store, %s could not invalidate it. Check the logs.', 'woocommerce-gateway-translations'), $this->gateway->getClient()),
            'invalidated' => $invalidated,
        ]);
    }

    public function logs(): WP_REST_Response
    {
        return new WP_REST_Response(['files' => (new LogReader())->files()]);
    }

    public function logFile(WP_REST_Request $request): WP_REST_Response
    {
        $log = (new LogReader())->read((string) $request->get_param('name'));

        if (!$log) {
            return new WP_REST_Response(['message' => __('The log file does not exist.', 'woocommerce-gateway-translations')], 404);
        }

        return new WP_REST_Response($log);
    }

    public function diagnostics(): WP_REST_Response
    {
        return new WP_REST_Response([
            'groups' => (new Diagnostics($this->gateway, new ConnectionTester($this->gateway)))->groups(),
        ]);
    }

    private function savedCardsView(): SavedCardsView
    {
        return new SavedCardsView($this->gateway->id, $this->gateway->getEnvironments());
    }

    private function transactionsView(): TransactionsView
    {
        return new TransactionsView(new TransactionRepository(), $this->gateway->getEnvironments());
    }

    private function config(): array
    {
        $tab = sanitize_key($_GET['tab'] ?? '');

        return [
            'client' => $this->gateway->getClient(),
            'logo' => $this->gateway->getImageUrl(),
            'tab' => in_array($tab, self::TABS, true) ? $tab : self::TABS[0],
            'restNamespace' => self::restNamespace(),
            'productionEnvironment' => Environment::PROD,
            'customEnvironment' => Environment::CUSTOM,
            'settings' => (new SettingsSchema($this->gateway))->toArray(),
            'savedCardsEnabled' => $this->gateway->supports('tokenization'),
            'transactions' => [
                'statuses' => self::options(TransactionsView::statusLabels()),
                'environments' => self::options($this->gateway->getEnvironments()),
                'types' => self::options(TransactionsView::typeLabels()),
            ],
            'integration' => [
                'notificationUrl' => self::notificationUrl(),
                'scheduleTaskPath' => $this->gateway->getScheduleTaskPath(),
            ],
            'links' => [
                'wooCommerceSettings' => admin_url('admin.php?page=wc-settings&tab=checkout&section=' . $this->gateway->id),
                'wooCommerceLogs' => admin_url('admin.php?page=wc-status&tab=logs&source=' . LogReader::source()),
            ],
            'i18n' => AdminStrings::all($this->gateway->getClient()),
        ];
    }

    private static function options(array $labels): array
    {
        $options = [];

        foreach ($labels as $value => $label) {
            $options[] = ['value' => (string) $value, 'label' => $label];
        }

        return $options;
    }
}
