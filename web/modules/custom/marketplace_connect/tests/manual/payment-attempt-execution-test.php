<?php

declare(strict_types=1);

/**
 * Tests persisted request execution and idempotency against Stripe.
 *
 * Test mode only. Never confirms or charges a payment.
 */

$config = \Drupal::config('marketplace_connect.settings');

if (
  !$config->get('enabled') ||
  $config->get('mode') !== 'test' ||
  $config->get('payment_routing_enabled')
) {
  throw new \RuntimeException('Unsafe test configuration.');
}

$db = \Drupal::database();
$table = 'marketplace_connect_payment_attempt';

$count = (int) $db->select($table, 'p')
  ->condition('order_id', 3)
  ->countQuery()
  ->execute()
  ->fetchField();

if ($count !== 0) {
  throw new \RuntimeException(
    'Expected an empty development attempt table.'
  );
}

$order = \Drupal::entityTypeManager()
  ->getStorage('commerce_order')
  ->loadUnchanged(3);

if (
  !$order ||
  $order->getState()->getId() !== 'draft' ||
  $order->getData('stripe_intent') !== NULL ||
  !$order->get('payment_gateway')->isEmpty() ||
  (string) $order->getBalance() !== '55 USD'
) {
  throw new \RuntimeException('Invalid test fixture.');
}

// Modify the order in memory only.
$order->set('payment_gateway', 'stripe_test');

$plan = \Drupal::service(
  'marketplace_connect.payment_routing_resolver'
)->resolve($order, 'stripe_test');

$manager = \Drupal::service(
  'marketplace_connect.payment_attempt_manager'
);

$executor = \Drupal::service(
  'marketplace_connect.payment_attempt_executor'
);

$client = \Drupal::service(
  'marketplace_connect.stripe_client'
)->getClient();

$settings = $config->getRawData();
$override = $settings;
$override['payment_routing_enabled'] = TRUE;

$attempt = $manager->reserve($plan);
$attemptId = $attempt['id'];

echo "Reserved attempt: {$attemptId}\n";

$intentId = NULL;

try {
  $config->setModuleOverride($override);

  $first = $executor->execute($attemptId);
  $intentId = $first['intent_id'];

  echo "Created test intent: {$intentId}\n";
  echo "PASS: Persisted request executed successfully.\n";

  $second = $executor->execute($attemptId);

  if ($second['intent_id'] !== $intentId) {
    throw new \RuntimeException(
      'Repeated execution returned a different payment.'
    );
  }

  echo "PASS: Idempotent execution returned same intent.\n";

  if (
    $first['amount'] !== 5500 ||
    $first['currency'] !== 'usd' ||
    $first['status'] !== 'requires_payment_method'
  ) {
    throw new \RuntimeException(
      'Unexpected payment properties.'
    );
  }

  echo "PASS: Correct unconfirmed payment verified.\n";

  $bound = $manager->bindVerifiedIntent(
    $attemptId,
    $intentId,
  );

  if (
    $bound['status'] !== 'active' ||
    $bound['payment_intent_id'] !== $intentId
  ) {
    throw new \RuntimeException('Binding failed.');
  }

  echo "PASS: Real Stripe identity persisted.\n";

  $stored = $manager->loadOutstanding(3);

  if (
    !$stored ||
    (int) $stored['id'] !== $attemptId ||
    $stored['payment_intent_id'] !== $intentId
  ) {
    throw new \RuntimeException(
      'Outstanding reservation mismatch.'
    );
  }

  echo "PASS: Active payment reservation preserved.\n";

  $rejected = FALSE;

  try {
    $executor->execute($attemptId);
  }
  catch (\DomainException $e) {
    if ($e->getMessage() !==
      'Payment attempt is not eligible for execution.') {
      throw $e;
    }

    $rejected = TRUE;
  }

  if (!$rejected) {
    throw new \RuntimeException(
      'Bound attempt was executed again.'
    );
  }

  echo "PASS: Bound reservation cannot be re-executed.\n";
}
finally {
  $config->setModuleOverride($settings);

  // Preserve the reservation if remote identity is uncertain.
  if ($intentId === NULL) {
    echo "RECOVERY REQUIRED: Attempt {$attemptId} retained.\n";
  }
  else {
    $remote = $client->paymentIntents->retrieve(
      $intentId,
      [],
    );

    if ($remote->livemode !== FALSE) {
      throw new \RuntimeException(
        'Unexpected Stripe environment.'
      );
    }

    if ($remote->status === 'requires_payment_method') {
      $remote = $client->paymentIntents->cancel(
        $intentId,
        [],
      );
    }

    if ($remote->status !== 'canceled') {
      throw new \RuntimeException(
        'Cleanup blocked. Reservation retained.'
      );
    }

    echo "PASS: Stripe test payment canceled.\n";

    // Development fixture cleanup only.
    // Production records must retain their history.
    $db->delete($table)
      ->condition('id', $attemptId)
      ->condition('creation_key', $attempt['creation_key'])
      ->execute();

    echo "PASS: Test reservation removed.\n";
  }
}

echo "\nAll 8 execution checks passed.\n";
