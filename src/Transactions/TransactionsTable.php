<?php

namespace PlacetoPay\PaymentMethod\Transactions;

use PlacetoPay\PaymentMethod\CountryConfig;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

/**
 * Table with every payment attempt of the gateway, one table per white label (`{prefix}{client}_transactions`),
 * so the attempts of a client are kept when the buyer retries and can be listed without reading the orders.
 *
 * The version of the schema is kept in an option and compared when the plugin loads: updating the plugin from
 * the admin does not run the activation hook.
 */
class TransactionsTable
{
    /**
     * Increase it when the schema changes. dbDelta adds tables, columns and keys; a column that is renamed or
     * removed needs an explicit ALTER in upgrade().
     */
    const VERSION = '1';

    public static function name(): string
    {
        global $wpdb;

        // In a multisite each site has its own table, as the orders.
        return $wpdb->prefix . str_replace('-', '_', CountryConfig::CLIENT_ID) . '_transactions';
    }

    public static function versionOption(): string
    {
        return str_replace('-', '_', CountryConfig::CLIENT_ID) . '_transactions_db_version';
    }

    public static function maybeUpgrade(): void
    {
        if (get_option(self::versionOption()) === self::VERSION) {
            return;
        }

        self::upgrade();
    }

    public static function upgrade(): void
    {
        global $wpdb;

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $table = self::name();
        $collate = $wpdb->get_charset_collate();

        // dbDelta rules: one field per line, KEY instead of INDEX, two spaces after PRIMARY KEY.
        dbDelta("CREATE TABLE {$table} (
id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
type varchar(20) NOT NULL DEFAULT 'payment',
request_id bigint(20) unsigned DEFAULT NULL,
internal_reference bigint(20) unsigned DEFAULT NULL,
order_id bigint(20) unsigned DEFAULT NULL,
user_id bigint(20) unsigned DEFAULT NULL,
reference varchar(60) NOT NULL DEFAULT '',
amount decimal(15,2) NOT NULL DEFAULT 0,
currency char(3) NOT NULL DEFAULT '',
status varchar(30) NOT NULL DEFAULT '',
message varchar(255) NOT NULL DEFAULT '',
authorization_code varchar(60) NOT NULL DEFAULT '',
payment_method varchar(60) NOT NULL DEFAULT '',
franchise varchar(30) NOT NULL DEFAULT '',
last_digits varchar(4) NOT NULL DEFAULT '',
installments int(10) unsigned DEFAULT NULL,
environment varchar(20) NOT NULL DEFAULT '',
token_id bigint(20) unsigned DEFAULT NULL,
response longtext,
created_at datetime NOT NULL,
updated_at datetime NOT NULL,
PRIMARY KEY  (id),
UNIQUE KEY request_id (request_id),
KEY order_id (order_id),
KEY reference (reference),
KEY status_environment (status,environment),
KEY created_at (created_at)
) {$collate};");

        update_option(self::versionOption(), self::VERSION);
    }
}
