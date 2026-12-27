<?php

namespace PlacetoPay\PaymentMethod\Admin;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

/**
 * Texts of the admin page. They are translated here with the translations of the plugin (languages/*.po) and
 * sent to the page, so the page needs no JavaScript translation files.
 */
class AdminStrings
{
    public static function all(string $client): array
    {

        return [
            'tabSettings' => __('Settings', 'woocommerce-gateway-translations'),
            'tabTransactions' => __('Transactions', 'woocommerce-gateway-translations'),
            'tabCards' => __('Saved cards', 'woocommerce-gateway-translations'),
            'tabLogs' => __('Logs', 'woocommerce-gateway-translations'),
            'tabDiagnostics' => __('Diagnostics', 'woocommerce-gateway-translations'),

            'enabled' => __('Enabled', 'woocommerce-gateway-translations'),
            'disabled' => __('Disabled', 'woocommerce-gateway-translations'),
            'enabledHelp' => sprintf(__('Offer %s as a payment method in the checkout.', 'woocommerce-gateway-translations'), $client),
            'environment' => __('Environment', 'woocommerce-gateway-translations'),

            'sectionConnection' => __('Connection', 'woocommerce-gateway-translations'),
            'sectionConnectionHelp' => sprintf(__('Environment and credentials given by %s.', 'woocommerce-gateway-translations'), $client),
            'sectionCheckout' => __('Checkout', 'woocommerce-gateway-translations'),
            'sectionCheckoutHelp' => __('How the buyer pays and where they return.', 'woocommerce-gateway-translations'),
            'sectionAmounts' => __('Amounts and taxes', 'woocommerce-gateway-translations'),
            'sectionAmountsHelp' => __('Limits of each payment and the taxes sent with it.', 'woocommerce-gateway-translations'),
            'sectionSavedCards' => __('Card tokenization', 'woocommerce-gateway-translations'),
            'sectionSavedCardsHelp' => __('Enable the registration of cards (subscription) so the buyers can use them in later payments.', 'woocommerce-gateway-translations'),
            'sectionOther' => __('Other options', 'woocommerce-gateway-translations'),
            'sectionOtherHelp' => '',
            'sectionIntegration' => __('Integration', 'woocommerce-gateway-translations'),
            'sectionIntegrationHelp' => sprintf(__('Data to configure the notifications of %s and the scheduled task of the server.', 'woocommerce-gateway-translations'), $client),

            'notificationUrl' => __('Notification URL', 'woocommerce-gateway-translations'),
            'notificationUrlHelp' => sprintf(__('%s sends the result of each payment to this URL.', 'woocommerce-gateway-translations'), $client),
            'scheduleTaskPath' => __('Scheduled task', 'woocommerce-gateway-translations'),
            'scheduleTaskPathHelp' => __('Run this file with PHP from the server cron to check the orders waiting for the payment result.', 'woocommerce-gateway-translations'),
            'copy' => __('Copy', 'woocommerce-gateway-translations'),
            'copied' => __('Copied', 'woocommerce-gateway-translations'),

            'testConnection' => __('Test connection', 'woocommerce-gateway-translations'),
            'testingConnection' => __('Testing…', 'woocommerce-gateway-translations'),
            'secretSaved' => __('A key is already saved. Type a new one only if you want to change it.', 'woocommerce-gateway-translations'),

            'save' => __('Save changes', 'woocommerce-gateway-translations'),
            'saving' => __('Saving…', 'woocommerce-gateway-translations'),
            'discard' => __('Discard', 'woocommerce-gateway-translations'),
            'unsavedChanges' => __('You have unsaved changes.', 'woocommerce-gateway-translations'),
            'saved' => __('Settings saved.', 'woocommerce-gateway-translations'),
            'saveFailed' => __('The settings could not be saved.', 'woocommerce-gateway-translations'),
            'requestFailed' => __('The request failed, try again.', 'woocommerce-gateway-translations'),
            'wooCommerceSettings' => __('Open the WooCommerce settings page of the payment method', 'woocommerce-gateway-translations'),

            'logFile' => __('Day', 'woocommerce-gateway-translations'),
            'logLevel' => __('Level', 'woocommerce-gateway-translations'),
            'allLevels' => __('All levels', 'woocommerce-gateway-translations'),
            'levelError' => __('Errors', 'woocommerce-gateway-translations'),
            'levelWarning' => __('Warnings', 'woocommerce-gateway-translations'),
            'levelInfo' => __('Information', 'woocommerce-gateway-translations'),
            'levelDebug' => __('Debug', 'woocommerce-gateway-translations'),
            'search' => __('Search', 'woocommerce-gateway-translations'),
            'searchPlaceholder' => __('Order, request id, message…', 'woocommerce-gateway-translations'),
            'refresh' => __('Refresh', 'woocommerce-gateway-translations'),
            'download' => __('Download', 'woocommerce-gateway-translations'),
            'loading' => __('Loading…', 'woocommerce-gateway-translations'),
            'noLogs' => __('There are no log files of the payment method.', 'woocommerce-gateway-translations'),
            'noLogsHelp' => __('Logs are written as files only when the store logs to files. In test environments every event is logged, in production only warnings and errors.', 'woocommerce-gateway-translations'),
            'wooCommerceLogs' => __('Open the WooCommerce logs', 'woocommerce-gateway-translations'),
            'noEntries' => __('No entries match the filters.', 'woocommerce-gateway-translations'),
            'truncated' => __('The file is large, only its newest entries are shown. Download it to see everything.', 'woocommerce-gateway-translations'),
            'entries' => __('%d entries', 'woocommerce-gateway-translations'),
            'showMore' => __('Show more', 'woocommerce-gateway-translations'),
            'showAll' => __('Show all', 'woocommerce-gateway-translations'),
            'showLess' => __('Show less', 'woocommerce-gateway-translations'),

            'status' => __('Status', 'woocommerce-gateway-translations'),
            'allStatuses' => __('All statuses', 'woocommerce-gateway-translations'),
            'allEnvironments' => __('All environments', 'woocommerce-gateway-translations'),
            'transactionsSearchPlaceholder' => __('Order, reference, request id, authorization…', 'woocommerce-gateway-translations'),
            'noTransactions' => __('There are no transactions.', 'woocommerce-gateway-translations'),
            'noTransactionsHelp' => __('Each payment attempt is listed here from this version on, with its status, amount and the reason when it fails.', 'woocommerce-gateway-translations'),
            'date' => __('Date', 'woocommerce-gateway-translations'),
            'order' => __('Order', 'woocommerce-gateway-translations'),
            'amount' => __('Amount', 'woocommerce-gateway-translations'),
            'payment' => __('Payment', 'woocommerce-gateway-translations'),
            'authorization' => __('Authorization', 'woocommerce-gateway-translations'),
            'installments' => __('%d installments', 'woocommerce-gateway-translations'),
            'requestId' => __('Request id', 'woocommerce-gateway-translations'),
            'internalReference' => __('Internal reference', 'woocommerce-gateway-translations'),
            'reference' => __('Reference', 'woocommerce-gateway-translations'),
            'message' => __('Message', 'woocommerce-gateway-translations'),
            'updated' => __('Last update', 'woocommerce-gateway-translations'),
            'response' => __('Response of the service', 'woocommerce-gateway-translations'),
            'transactionsCount' => __('%d transactions', 'woocommerce-gateway-translations'),
            'pageOf' => __('Page %1$d of %2$d', 'woocommerce-gateway-translations'),
            'previous' => __('Previous', 'woocommerce-gateway-translations'),
            'next' => __('Next', 'woocommerce-gateway-translations'),
            'type' => __('Type', 'woocommerce-gateway-translations'),
            'allTypes' => __('All types', 'woocommerce-gateway-translations'),
            'customer' => __('Customer', 'woocommerce-gateway-translations'),

            'card' => __('Card', 'woocommerce-gateway-translations'),
            'expiration' => __('Expiration', 'woocommerce-gateway-translations'),
            'defaultCard' => __('Default', 'woocommerce-gateway-translations'),
            'deleteCard' => __('Delete', 'woocommerce-gateway-translations'),
            'deleteCardConfirm' => str_replace('%4$s', $client, __('Delete the card %1$s ending in %2$s of %3$s? It is also deleted in %4$s and the buyer can no longer pay with it.', 'woocommerce-gateway-translations')),
            'cardsSearchPlaceholder' => __('Customer email or name, last digits…', 'woocommerce-gateway-translations'),
            'cardsCount' => __('%d cards', 'woocommerce-gateway-translations'),
            'noCards' => __('There are no saved cards.', 'woocommerce-gateway-translations'),
            'noCardsHelp' => __('The buyers save their cards in the checkout or in My account → Payment methods, when the saved cards are enabled in the settings.', 'woocommerce-gateway-translations'),
            'savedCardsDisabled' => __('Card tokenization is disabled in the settings: the buyers cannot save new cards nor pay with the saved ones.', 'woocommerce-gateway-translations'),

            'copyReport' => __('Copy report', 'woocommerce-gateway-translations'),
            'reportCopied' => __('Report copied, paste it in your message to support.', 'woocommerce-gateway-translations'),
            'statusOk' => __('Correct', 'woocommerce-gateway-translations'),
            'statusWarning' => __('Review', 'woocommerce-gateway-translations'),
            'statusError' => __('Error', 'woocommerce-gateway-translations'),
            'statusInfo' => __('Information', 'woocommerce-gateway-translations'),
        ];
    }
}
