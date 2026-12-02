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

$result = $dispatch($base);

if (
  ($result['transfer_data']['amount'] ?? NULL) !== 4950 ||
  ($result['metadata']['order_id'] ?? NULL) !== '3' ||
  ($result['metadata']['marketplace_commission'] ?? NULL) !== '550' ||
  ($result['metadata']['marketplace_seller_id'] ?? NULL) !== '1'
) {
  throw new \RuntimeException('Invalid routed payment.');
}

echo "PASS: Enabled routing\n";

$cases = [
  'Incorrect amount' => [
    ['amount' => 5600],
    'Payment intent does not match the validated allocation.',
  ],
  'Incorrect currency' => [
    ['currency' => 'eur'],
    'Payment intent does not match the validated allocation.',
  ],
  'Conflicting destination' => [
    ['transfer_data' => ['destination' => 'acct_invalid']],
    'Conflicting Stripe routing attributes: transfer_data',
  ],
  'Conflicting application fee' => [
    ['application_fee_amount' => 100],
    'Conflicting Stripe routing attributes: application_fee_amount',
  ],
  'Conflicting settlement account' => [
    ['on_behalf_of' => 'acct_invalid'],
    'Conflicting Stripe routing attributes: on_behalf_of',
  ],
];

foreach ($cases as $label => [$changes, $expected]) {
  try {
    $dispatch(array_replace($base, $changes));
  }
  catch (\DomainException $e) {
    if ($e->getMessage() !== $expected) {
      throw $e;
    }

    echo "PASS: $label\n";
    continue;
  }

  throw new \RuntimeException("FAIL: $label");
}

echo "\nAll 7 subscriber checks passed.\n";
