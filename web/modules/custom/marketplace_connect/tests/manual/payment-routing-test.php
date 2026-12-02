<?php

declare(strict_types=1);

/**
 * Manual integration smoke test for Stripe payment routing.
 *
 * Requires an enabled Stripe test gateway and suitable
 * auction order fixtures in the local Drupal database.
 *
 * Does not create payments or transfer funds.
 */

$storage = \Drupal::entityTypeManager()
  ->getStorage('commerce_order');

$resolver = \Drupal::service(
  'marketplace_connect.payment_routing_resolver'
);

$config = \Drupal::config('marketplace_connect.settings');

if (!$config->get('enabled') || $config->get('mode') !== 'test') {
  throw new \RuntimeException(
    'This test requires Stripe Connect test mode.'
  );
}

$gateway = (string) $config->get('gateway_id');

$passed = 0;
$failed = 0;

$cases = [
  [3, $gateway, TRUE, 'Valid unpaid auction order'],
  [1, $gateway, FALSE, 'Completed order #1'],
  [2, $gateway, FALSE, 'Completed order #2'],
  [3, 'invalid_gateway', FALSE, 'Incorrect gateway'],
];

foreach ($cases as [$id, $gatewayId, $expected, $label]) {
  echo "\n=== $label ===\n";

  $order = $storage->load($id);

  if (!$order) {
    echo "FAIL: Missing order fixture.\n";
    $failed++;
    continue;
  }

  try {
    $plan = $resolver->resolve($order, $gatewayId);

    if (!$expected) {
      echo "FAIL: Invalid routing accepted.\n";
      $failed++;
      continue;
    }

    $allocation = $plan->allocation;

    if (
      $plan->orderId !== $id ||
      $plan->sellerId !== 1 ||
      $allocation->buyerTotal !== 5500 ||
      $allocation->sellerProceeds !== 4950 ||
      $allocation->commission !== 550 ||
      $allocation->shipping !== 0 ||
      $allocation->tax !== 0 ||
      $plan->mode !== 'test'
    ) {
      echo "FAIL: Unexpected routing allocation.\n";
      $failed++;
      continue;
    }

    echo "PASS: Valid routing and expected allocation.\n";
    $passed++;
  }
  catch (\DomainException $e) {
    if ($expected) {
      echo "FAIL: " . $e->getMessage() . "\n";
      $failed++;
    }
    else {
      echo "PASS: " . $e->getMessage() . "\n";
      $passed++;
    }
  }
  catch (\Throwable $e) {
    echo "ERROR: " . $e->getMessage() . "\n";
    $failed++;
  }
}

echo "\n=== RESULTS ===\n";
echo "Passed: $passed\n";
echo "Failed: $failed\n";

if ($failed > 0) {
  throw new \RuntimeException(
    'Payment routing smoke test failed.'
  );
}
