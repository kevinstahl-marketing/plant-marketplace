<?php

declare(strict_types=1);

/**
 * Inspects temporary Stripe test PaymentIntents.
 *
 * Requires local auction order #3.
 * Does not confirm payments or save changes to orders.
 */

$config = \Drupal::config('marketplace_connect.settings');

if (
  $config->get('mode') !== 'test' ||
  $config->get('payment_routing_enabled')
) {
  throw new \RuntimeException('Unsafe test configuration.');
}

$order = \Drupal::entityTypeManager()
  ->getStorage('commerce_order')
  ->load(3);

if (
  !$order ||
  $order->getData('stripe_intent') ||
  $order->getState()->getId() !== 'draft'
) {
  throw new \RuntimeException('Invalid test fixture.');
}

$order->set('payment_gateway', 'stripe_test');

$plan = \Drupal::service(
  'marketplace_connect.payment_routing_resolver'
)->resolve($order, 'stripe_test');

$base = \Drupal::service(
  'marketplace_connect.payment_intent_attributes_builder'
)->build($plan);

$client = \Drupal::service(
  'marketplace_connect.stripe_client'
)->getClient();

$lifecycle = \Drupal::service(
  'marketplace_connect.payment_intent_lifecycle_service'
);

$base['payment_method_types'] = ['card'];
$base['confirm'] = FALSE;
$base['metadata']['marketplace_test'] = 'lifecycle_smoke';

$cases = [
  'Correct payment' => [
    [],
    'reuse',
    [],
  ],
  'Incorrect seller proceeds' => [
    ['transfer_data' => ['amount' => 4000]],
    'cancel_and_replace',
    ['transfer_data.amount mismatch'],
  ],
  'Incorrect payment total' => [
    ['amount' => 6500],
    'cancel_and_replace',
    ['amount mismatch'],
  ],
  'Incorrect order ownership' => [
    ['metadata' => ['marketplace_order_id' => '999']],
    'reject_ownership',
    [],
  ],
];

foreach ($cases as $label => [$changes, $expected, $issues]) {
  echo "\n=== $label ===\n";

  $attributes = array_replace_recursive($base, $changes);

  $intent = $client->paymentIntents->create(
    $attributes,
    [
      'idempotency_key' =>
        'lifecycle-test-' . bin2hex(random_bytes(16)),
    ],
  );

  echo 'Test intent: ' . $intent->id . PHP_EOL;

  try {
    $order->setData('stripe_intent', $intent->id);

    try {
      $result = $lifecycle->inspect($order, $plan);
    }
    catch (\DomainException $e) {
      if (
        $expected !== 'reject_ownership' ||
        $e->getMessage() !==
          'Payment ownership could not be verified.'
      ) {
        throw $e;
      }

      echo "PASS: Ownership rejected\n";
      continue;
    }

    if (
      $result['action'] !== $expected ||
      $result['discrepancies'] !== $issues
    ) {
      throw new \RuntimeException(
        'Unexpected lifecycle result: ' .
        json_encode($result)
      );
    }

    echo 'Decision: ' . $result['action'] . PHP_EOL;
    echo "PASS: $label\n";
  }
  finally {
    $canceled = $client->paymentIntents->cancel(
      $intent->id,
      [],
    );

    if ($canceled->status !== 'canceled') {
      throw new \RuntimeException('Test cleanup failed.');
    }

    echo "Cleanup: canceled\n";
  }
}

echo "\nAll 4 lifecycle integration checks passed.\n";
