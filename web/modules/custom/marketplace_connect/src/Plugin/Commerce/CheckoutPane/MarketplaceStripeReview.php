<?php

declare(strict_types=1);

namespace Drupal\marketplace_connect\Plugin\Commerce\CheckoutPane;

use Drupal\commerce_stripe\Plugin\Commerce\CheckoutPane\StripeReview;

/**
 * Extension point for marketplace payment review safeguards.
 *
 * Preserves the original Stripe checkout behavior until marketplace
 * lifecycle coordination is implemented.
 */
final class MarketplaceStripeReview extends StripeReview {

}
