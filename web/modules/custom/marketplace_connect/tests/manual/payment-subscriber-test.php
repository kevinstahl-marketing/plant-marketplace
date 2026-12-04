<?php

declare(strict_types=1);

use Drupal\commerce_stripe\Event\PaymentIntentCreateEvent;
use Drupal\commerce_stripe\Event\StripeEvents;

/**
 * Tests marketplace payment event integration.
 *
 * Requires local auction order #3 and Stripe test mode.
 * Does not create PaymentIntents or transfer funds.
 */

$config = \Drupal::config('marketplace_connect.settings');

if (!$config->get('enabled')
  || $config->get('mode') !== 'test'
  || $config->get('payment_routing_enabled')) {
  throw new \RuntimeException(
    'Requires Stripe test mode with routing disabled.'
  );
}

$order = \Drupal::entityTypeManager()
  ->getStorage('commerce_order')
  ->load(3);

if (!$order) {
  throw new \RuntimeException('Missing test order.');
}

$order->set('payment_gateway', 'stripe_test');

$dispatcher = \Drupal::service('event_dispatcher');

$base = [
  'amount' => 5500,
  'currency' => 'usd',
  'metadata' => ['order_id' => '3'],
];

$dispatch = static function (array $attributes) use (
  $order, $dispatcher,
): array {
  $event = new PaymentIntentCreateEvent($order, $attributes);

  $dispatcher->dispatch(
    $event,
    StripeEvents::PAYMENT_INTENT_CREATE,
  );

  return $event->getIntentAttributes();
};

if ($dispatch($base) !== $base) {
  throw new \RuntimeException('Disabled routing altered payment.');
}

echo "PASS: Disabled routing\n";

$settings = $config->getRawData();
$settings['payment_routing_enabled'] = TRUE;
$config->setModuleOverride($settings);

try {
  $dispatch($base);
}
catch (\DomainException $e) {
  if ($e->getMessage() !== 'Auction payments require the marketplace payment gateway.') {
    throw $e;
  }
  echo "PASS: Native intent creation blocked for routed auction.\n";
  return;
}
throw new \RuntimeException('Native Stripe accepted a routed auction.');
