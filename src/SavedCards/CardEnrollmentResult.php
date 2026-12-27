<?php

namespace PlacetoPay\PaymentMethod\SavedCards;

use WC_Payment_Token_CC;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

class CardEnrollmentResult
{
    /**
     * @param int|null $orderId The order to charge with the card, when it was saved from the checkout.
     * @param bool $repeated The return was already processed (a reload).
     * @param string $message Why the card was not saved.
     */
    public function __construct(
        public readonly ?WC_Payment_Token_CC $token = null,
        public readonly ?int $orderId = null,
        public readonly bool $repeated = false,
        public readonly string $message = ''
    ) {
    }
}
