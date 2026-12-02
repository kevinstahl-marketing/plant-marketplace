<?php

declare(strict_types=1);

namespace Drupal\marketplace_connect\EventSubscriber;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\commerce_stripe\Event\PaymentIntentCreateEvent;
use Drupal\commerce_stripe\Event\StripeEvents;
use Drupal\marketplace_connect\Service\PaymentRoutingResolver;
use Drupal\marketplace_connect\Service\PaymentIntentAttributesBuilder;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Supplies validated marketplace payment routing attributes.
 */
final class MarketplacePaymentSubscriber implements EventSubscriberInterface {

  public function __construct(
    private readonly ConfigFactoryInterface $configFactory,
    private readonly PaymentRoutingResolver $resolver,
    private readonly PaymentIntentAttributesBuilder $builder,
  ) {}

  public static function getSubscribedEvents(): array {
    return [
      StripeEvents::PAYMENT_INTENT_CREATE => [
        'onPaymentIntentCreate', -100,
      ],
    ];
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

    if (!$config->get('payment_routing_enabled')) {
      return;
    }

    if (!$config->get('enabled')
      || $config->get('mode') !== 'test') {
      throw new \DomainException(
        'Marketplace payment routing is unavailable.'
      );
    }

    $gatewayId = (string) $order
      ->get('payment_gateway')->target_id;

    $plan = $this->resolver->resolve($order, $gatewayId);
    $routing = $this->builder->build($plan);

    $attributes = $event->getIntentAttributes();

    if (
      (string) ($attributes['amount'] ?? '') !==
        (string) $routing['amount'] ||
      ($attributes['currency'] ?? '') !== $routing['currency']
    ) {
      throw new \DomainException(
        'Payment intent does not match the validated allocation.'
      );
    }

    foreach ([
      'transfer_data',
      'application_fee_amount',
      'on_behalf_of',
    ] as $key) {
      if (array_key_exists($key, $attributes)) {
        throw new \DomainException(
          'Conflicting Stripe routing attributes: ' . $key
        );
      }
    }

    $attributes['transfer_data'] = $routing['transfer_data'];

    $attributes['metadata'] = array_replace(
      $attributes['metadata'] ?? [],
      $routing['metadata'],
    );

    $event->setIntentAttributes($attributes);
  }

}
