<?php

declare(strict_types=1);

namespace Drupal\marketplace_connect\EventSubscriber;

use Drupal\marketplace_connect\Plugin\Commerce\PaymentGateway\MarketplaceStripeGateway;
use Drupal\commerce_stripe\Event\PaymentIntentCreateEvent;
use Drupal\commerce_stripe\Event\StripeEvents;
use Drupal\commerce_payment\Event\FilterPaymentGatewaysEvent;
use Drupal\commerce_payment\Event\PaymentEvents;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Restricts auction checkout to the dedicated marketplace gateway.
 */
final class MarketplacePaymentSubscriber implements EventSubscriberInterface {

  public static function getSubscribedEvents(): array {
    return [
      PaymentEvents::FILTER_PAYMENT_GATEWAYS => ['filterGateways', -100],
      StripeEvents::PAYMENT_INTENT_CREATE => [
        'onPaymentIntentCreate', -100,
      ],
    ];
  }

  public function filterGateways(FilterPaymentGatewaysEvent $event): void {
    $order = $event->getOrder();
    $required = $order->bundle() === 'auction_order';
    $gateways = $event->getPaymentGateways();
    foreach ($gateways as $id => $gateway) {
      $dedicated = $gateway->getPluginId() === 'marketplace_stripe';
      if ($dedicated) {
        $plugin = $required ? $gateway->getPlugin() : NULL;
        $allowed = $plugin instanceof MarketplaceStripeGateway && $plugin->isAvailableForCheckout();
      }
      else {
        $allowed = !$required;
      }
      if (!$allowed) {
        unset($gateways[$id]);
      }
    }
    $event->setPaymentGateways($gateways);
  }

  public function onPaymentIntentCreate(
    PaymentIntentCreateEvent $event,
  ): void {
    $order = $event->getOrder();

    if ($order->bundle() !== 'auction_order') {
      return;
    }

    // Managed auction payments must be created through the
    // dedicated marketplace gateway and durable coordinator.
    // The native Stripe creation event is not an authorized
    // marketplace payment creation pathway.
    throw new \DomainException(
      'Auction payments require the marketplace payment gateway.'
    );
  }

}
