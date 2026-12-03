<?php

declare(strict_types=1);

namespace Drupal\marketplace_connect;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\DependencyInjection\ServiceProviderBase;
use Drupal\marketplace_connect\EventSubscriber\MarketplaceOrderPaymentIntentSubscriber;

/**
 * Customizes Commerce Stripe services for the marketplace.
 */
final class MarketplaceConnectServiceProvider extends ServiceProviderBase {

  public function alter(ContainerBuilder $container): void {
    $serviceId = 'commerce_stripe.order_events_subscriber';

    if (!$container->hasDefinition($serviceId)) {
      throw new \LogicException(
        'Expected Commerce Stripe order subscriber is unavailable.'
      );
    }

    $container->getDefinition($serviceId)
      ->setClass(MarketplaceOrderPaymentIntentSubscriber::class);
  }

}
