<?php

namespace PlacetoPay\PaymentMethod\SavedCards;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

/**
 * Small logo of the franchise of a saved card, from the icons of the cards included in WooCommerce. The franchises
 * without an icon there are shown only with their name.
 */
class CardIcon
{
    /**
     * Part of the card type => icon of WooCommerce. Maestro before Master: the name does not contain the other.
     */
    const ICONS = [
        'maestro' => 'maestro',
        'master' => 'mastercard',
        'visa' => 'visa',
        'american' => 'amex',
        'amex' => 'amex',
        'diners' => 'diners',
        'discover' => 'discover',
        'jcb' => 'jcb',
    ];

    /**
     * @param string $cardType Card type of the token (the name of the franchise), in any case.
     */
    public static function url(string $cardType): ?string
    {
        $cardType = strtolower($cardType);

        foreach (self::ICONS as $part => $icon) {
            if ($cardType !== '' && strpos($cardType, $part) !== false) {
                return WC()->plugin_url() . '/assets/images/icons/credit-cards/' . $icon . '.svg';
            }
        }

        return null;
    }

    public static function html(string $cardType): string
    {
        $url = self::url($cardType);

        if (!$url) {
            return '';
        }

        return sprintf(
            '<img src="%s" alt="" class="p2p-card-icon" style="display:inline-block;height:1.4em;width:auto;margin:0 .4em 0 0;vertical-align:middle;" /> ',
            esc_url($url)
        );
    }
}
