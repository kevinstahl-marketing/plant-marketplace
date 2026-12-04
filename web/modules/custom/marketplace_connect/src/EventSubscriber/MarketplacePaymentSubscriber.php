<?php

declare(strict_types=1);

namespace Drupal\marketplace_connect\EventSubscriber;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\commerce_stripe\Event\PaymentIntentCreateEvent;
use Drupal\commerce_stripe\Event\StripeEvents;
use Drupal\commerce_payment\Event\FilterPaymentGatewaysEvent;
use Drupal\commerce_payment\Event\PaymentEvents;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Restricts auction checkout to the dedicated marketplace gateway.
 */
final class MarketplacePaymentSubscriber implements EventSubscriberInterface {

  public function __construct(
    private readonly ConfigFactoryInterface $configFactory,
  ) {}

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
    $config = $this->configFactory->get('marketplace_connect.settings');
    $required = $order->bundle() === 'auction_order' &&
      ($order->getData('marketplace_payment_managed') || $config->get('payment_routing_enabled'));
    $gateways = $event->getPaymentGateways();
    foreach ($gateways as $id => $gateway) {
      $dedicated = $gateway->getPluginId() === 'marketplace_stripe';
      if ($dedicated) {
        $allowed = $required && $config->get('enabled') &&
          $config->get('payment_routing_enabled') && $config->get('mode') === 'test' &&
          $id === $config->get('gateway_id') && $gateway->getPlugin()->getMode() === 'test';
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

    $config = $this->configFactory
      ->get('marketplace_connect.settings');

    if (!$config->get('payment_routing_enabled') && !$order->getData('marketplace_payment_managed')) {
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
