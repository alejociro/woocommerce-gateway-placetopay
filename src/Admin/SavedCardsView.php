<?php

namespace PlacetoPay\PaymentMethod\Admin;

use PlacetoPay\PaymentMethod\SavedCards\CardIcon;
use PlacetoPay\PaymentMethod\SavedCards\SavedCards;
use WC_Payment_Token_CC;
use WC_Payment_Tokens;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

/**
 * Cards saved by the buyers with the gateway, for the admin page: only the data that does not compromise the
 * card (franchise, last digits and expiration), never the token.
 *
 * `WC_Payment_Tokens::get_tokens()` cannot search by buyer, so the page of tokens is read from the table of
 * WooCommerce and each token is loaded with its API.
 */
class SavedCardsView
{
    const PER_PAGE = 20;

    /**
     * @var string
     */
    private $gatewayId;

    /**
     * @var array<string, string>
     */
    private $environments;

    public function __construct(string $gatewayId, array $environments)
    {
        $this->gatewayId = $gatewayId;
        $this->environments = $environments;
    }

    /**
     * @param string $search Email, name or login of the buyer, or the last digits of the card.
     * @return array{items: array[], total: int, page: int, pages: int}
     */
    public function search(string $search, int $page): array
    {
        global $wpdb;

        $tokens = $wpdb->prefix . 'woocommerce_payment_tokens';
        $where = ['t.gateway_id = %s'];
        $values = [$this->gatewayId];
        $search = trim($search);

        if ($search !== '') {
            $like = '%' . $wpdb->esc_like($search) . '%';
            $where[] = "(u.user_email LIKE %s OR u.display_name LIKE %s OR u.user_login LIKE %s OR EXISTS (
                SELECT 1 FROM {$wpdb->prefix}woocommerce_payment_tokenmeta m
                WHERE m.payment_token_id = t.token_id AND m.meta_key = 'last4' AND m.meta_value = %s
            ))";
            array_push($values, $like, $like, $like, $search);
        }

        $from = "FROM {$tokens} t LEFT JOIN {$wpdb->users} u ON u.ID = t.user_id WHERE " . implode(' AND ', $where);
        $page = max(1, $page);

        $total = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) {$from}", $values));
        $ids = $wpdb->get_col($wpdb->prepare(
            "SELECT t.token_id {$from} ORDER BY t.token_id DESC LIMIT %d OFFSET %d",
            array_merge($values, [self::PER_PAGE, ($page - 1) * self::PER_PAGE])
        ));

        $items = [];

        foreach ($ids as $id) {
            $token = WC_Payment_Tokens::get((int) $id);

            if ($token instanceof WC_Payment_Token_CC) {
                $items[] = $this->present($token);
            }
        }

        return [
            'items' => $items,
            'total' => $total,
            'page' => $page,
            'pages' => (int) ceil($total / self::PER_PAGE),
        ];
    }

    public function present(WC_Payment_Token_CC $token): array
    {
        $user = get_userdata($token->get_user_id());
        $environment = (string) $token->get_meta(SavedCards::META_ENVIRONMENT);

        return [
            'id' => $token->get_id(),
            'card' => wc_get_credit_card_type_label($token->get_card_type()),
            'icon' => CardIcon::url($token->get_card_type()),
            'lastDigits' => $token->get_last4(),
            'expiration' => $token->get_expiry_month() . '/' . substr((string) $token->get_expiry_year(), -2),
            'isDefault' => $token->is_default(),
            'customer' => $user ? $user->display_name : '',
            'email' => $user ? $user->user_email : '',
            'customerUrl' => $user ? get_edit_user_link($user->ID) : '',
            'environment' => $environment,
            'environmentLabel' => $this->environments[$environment] ?? $environment,
        ];
    }
}
