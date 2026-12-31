<?php

namespace PlacetoPay\PaymentMethod\SavedCards;

use PlacetoPay\PaymentMethod\Logger\GatewayLogger;
use PlacetoPay\PlacetoPaySdk\Entities\Instrument;
use PlacetoPay\PlacetoPaySdk\Entities\Token;
use PlacetoPay\PlacetoPaySdk\Enums\StatusType;
use PlacetoPay\PlacetoPaySdk\Message\InstrumentRequest;
use PlacetoPay\PlacetoPaySdk\Message\RedirectInformation;
use PlacetoPay\PlacetoPaySdk\PlacetoPay;
use Throwable;
use WC_Payment_Token;
use WC_Payment_Token_CC;
use WC_Payment_Tokens;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

/**
 * Cards of the buyers saved with the payment methods of WooCommerce (`WC_Payment_Token_CC`): the token of the
 * service is the value of the WooCommerce token, with the franchise, the last digits, the expiration and the
 * environment where it was created. Only the cards of the current environment are offered: a token of the test
 * environment does not exist in production.
 */
class SavedCards
{
    const META_ENVIRONMENT = 'environment';

    const META_FRANCHISE = 'franchise';

    /**
     * @var string
     */
    private $gatewayId;

    /**
     * @var string
     */
    private $environment;

    /**
     * @var callable(): PlacetoPay
     */
    private $client;

    /**
     * @var GatewayLogger
     */
    private $logger;

    /**
     * Ids of the tokens already invalidated in the service while they are deleted.
     *
     * @var int[]
     */
    private static $invalidated = [];

    public function __construct(string $gatewayId, string $environment, callable $client, GatewayLogger $logger)
    {
        $this->gatewayId = $gatewayId;
        $this->environment = $environment;
        $this->client = $client;
        $this->logger = $logger;
    }

    public function register(): void
    {
        add_filter('woocommerce_get_customer_payment_tokens', [$this, 'onlyCurrentEnvironment'], 10, 3);
        add_action('woocommerce_payment_token_deleted', [$this, 'invalidateDeleted'], 10, 2);
        add_filter('woocommerce_payment_token_class', [$this, 'cardTokenClass'], 20, 2);
        add_filter('woocommerce_payment_gateway_get_saved_payment_method_option_html', [$this, 'checkoutOptionIcon'], 10, 3);

        // The column replaces the one of the template for every gateway: only one callback can print it, the
        // first one wins (another plugin or another white label of this one).
        if (!has_action('woocommerce_account_payment_methods_column_method')) {
            add_action('woocommerce_account_payment_methods_column_method', [$this, 'accountMethodColumn']);
        }
    }

    /**
     * Logo of the franchise next to the saved card in the classic checkout. The checkout of blocks shows only the
     * text of WooCommerce: "Visa ending in 1111 (expires 12/29)".
     *
     * @param string $html
     * @param WC_Payment_Token $token
     * @param \WC_Payment_Gateway $gateway
     */
    public function checkoutOptionIcon($html, $token, $gateway = null): string
    {
        if (!$token instanceof WC_Payment_Token_CC || $token->get_gateway_id() !== $this->gatewayId) {
            return (string) $html;
        }

        $icon = CardIcon::html($token->get_card_type());

        return $icon === '' ? (string) $html : preg_replace('/(<label[^>]*>)/', '$1' . $icon, (string) $html, 1);
    }

    /**
     * Column "Method" of My account → Payment methods: the same text of the WooCommerce template, with the logo of
     * the franchise for the cards of this gateway.
     *
     * @param array $method Item of wc_get_customer_saved_methods_list().
     */
    public function accountMethodColumn($method): void
    {
        $brand = (string) ($method['method']['brand'] ?? '');
        $last4 = (string) ($method['method']['last4'] ?? '');

        if (($method['method']['gateway'] ?? '') === $this->gatewayId) {
            echo CardIcon::html($brand); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in CardIcon.
        }

        if ($last4 !== '') {
            /* translators: 1: credit card type 2: last 4 digits */
            echo sprintf(esc_html__('%1$s ending in %2$s', 'woocommerce'), esc_html(wc_get_credit_card_type_label($brand)), esc_html($last4));
        } else {
            echo esc_html(wc_get_credit_card_type_label($brand));
        }
    }

    /**
     * Some plugins answer their own class for every type of token (Transbank Oneclick), the cards would lose
     * their franchise, last digits and expiration. The cards are of the type CC of WooCommerce.
     *
     * @param string $class
     * @param string $type
     */
    public function cardTokenClass($class, $type = ''): string
    {
        return strtoupper((string) $type) === 'CC' ? WC_Payment_Token_CC::class : (string) $class;
    }

    /**
     * @param WC_Payment_Token[] $tokens
     */
    public function onlyCurrentEnvironment($tokens, $customerId, $gatewayId): array
    {
        return array_filter((array) $tokens, function ($token) {
            return !$token instanceof WC_Payment_Token
                || $token->get_gateway_id() !== $this->gatewayId
                || $this->isCurrentEnvironment($token);
        });
    }

    /**
     * The saved card of the user that can be charged, null when it is of another user, gateway or environment.
     */
    public function find(int $tokenId, int $userId): ?WC_Payment_Token_CC
    {
        $token = WC_Payment_Tokens::get($tokenId);

        if (!$token instanceof WC_Payment_Token_CC
            || $userId <= 0
            || $token->get_user_id() !== $userId
            || $token->get_gateway_id() !== $this->gatewayId
            || !$this->isCurrentEnvironment($token)
        ) {
            return null;
        }

        return $token;
    }

    /**
     * Saves the card tokenized in the session (enrollment, or payment where the buyer asked to save it).
     * A card already saved is not saved again.
     */
    public function saveFromSession(int $userId, RedirectInformation $session): ?WC_Payment_Token_CC
    {
        $card = $this->tokenizedCard($session);

        if ($userId <= 0 || !$card) {
            return null;
        }

        foreach (WC_Payment_Tokens::get_tokens(['user_id' => $userId, 'gateway_id' => $this->gatewayId, 'limit' => -1]) as $saved) {
            if ($saved instanceof WC_Payment_Token_CC && hash_equals($saved->get_token(), $card->token())) {
                return $saved;
            }
        }

        $expiration = strtotime($card->validUntil());

        $token = new WC_Payment_Token_CC();
        $token->set_token($card->token());
        $token->set_gateway_id($this->gatewayId);
        $token->set_user_id($userId);
        $token->set_card_type(strtolower($card->franchiseName() ?: $card->franchise()));
        $token->set_last4(substr(preg_replace('/\D/', '', $card->lastDigits()), -4));
        $token->set_expiry_month($expiration ? date('m', $expiration) : '');
        $token->set_expiry_year($expiration ? date('Y', $expiration) : '');
        $token->add_meta_data(self::META_ENVIRONMENT, $this->environment, true);
        $token->add_meta_data(self::META_FRANCHISE, $card->franchise(), true);

        if (!$token->save()) {
            $this->logger->log('Card could not be saved', 'cards', 'error', [
                'event' => 'card.save_failed',
                'user_id' => $userId,
                'request_id' => $session->requestId(),
            ]);

            return null;
        }

        if (!WC_Payment_Tokens::get_customer_default_token($userId)) {
            WC_Payment_Tokens::set_users_default($userId, $token->get_id());
        }

        $this->logger->log('Card saved', 'cards', 'info', [
            'event' => 'card.saved',
            'user_id' => $userId,
            'token_id' => $token->get_id(),
            'request_id' => $session->requestId(),
        ]);

        return $token;
    }

    public function tokenizedCard(RedirectInformation $session): ?Token
    {
        $subscription = $session->subscription();

        if (!$subscription || !in_array($subscription->status()->status(), [StatusType::OK->value, StatusType::APPROVED->value], true)) {
            return null;
        }

        $card = $subscription->parseInstrument();

        return $card instanceof Token && $card->token() !== '' ? $card : null;
    }

    /**
     * @return bool Whether the service invalidated the token. The card is deleted from the store anyway.
     */
    public function delete(WC_Payment_Token $token): bool
    {
        $invalidated = $this->invalidate($token);
        self::$invalidated[] = $token->get_id();

        WC_Payment_Tokens::delete($token->get_id());

        return $invalidated;
    }

    /**
     * The buyer deleted the card in My account → Payment methods: the token is invalidated in the service too.
     */
    public function invalidateDeleted($tokenId, $token): void
    {
        if (!$token instanceof WC_Payment_Token
            || $token->get_gateway_id() !== $this->gatewayId
            || in_array((int) $tokenId, self::$invalidated, true)
        ) {
            return;
        }

        $this->invalidate($token);
    }

    public function isCurrentEnvironment(WC_Payment_Token $token): bool
    {
        return (string) $token->get_meta(self::META_ENVIRONMENT) === $this->environment;
    }

    private function invalidate(WC_Payment_Token $token): bool
    {
        // A token of another environment does not exist in the service of the current one.
        if (!$this->isCurrentEnvironment($token)) {
            return false;
        }

        try {
            $response = ($this->client)()->invalidateToken(new InstrumentRequest(
                new Instrument(token: new Token(token: $token->get_token()))
            ));
            $invalidated = $response->status()->isSuccessful() || $response->status()->isApproved();
            $message = $response->status()->message();
        } catch (Throwable $exception) {
            $invalidated = false;
            $message = $exception->getMessage();
        }

        $this->logger->log(
            $invalidated ? 'Card invalidated' : 'Card could not be invalidated',
            'cards',
            $invalidated ? 'info' : 'error',
            [
                'event' => $invalidated ? 'card.invalidated' : 'card.invalidate_failed',
                'user_id' => $token->get_user_id(),
                'token_id' => $token->get_id(),
                'message' => $message,
            ]
        );

        return $invalidated;
    }
}
