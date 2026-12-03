<?php

declare(strict_types=1);

namespace Drupal\marketplace_connect\EventSubscriber;

use Drupal\commerce_stripe\EventSubscriber\OrderPaymentIntentSubscriber;

/**
 * Extension point for marketplace-specific payment lifecycle management.
 *
 * Inherits standard Commerce Stripe behavior until marketplace
 * lifecycle safeguards are implemented.
 */
final class MarketplaceOrderPaymentIntentSubscriber extends OrderPaymentIntentSubscriber {

}
