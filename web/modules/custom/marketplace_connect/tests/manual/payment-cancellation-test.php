<?php

declare(strict_types=1);

/**
 * Tests cancellation against an actual Stripe test PaymentIntent.
 *
 * Temporarily modifies local order #3.
 * Never confirms a payment or creates a replacement.
 */

$config = \Drupal::config('marketplace_connect.settings');

if (
  !$config->get('enabled') ||
  $config->get('mode') !== 'test' ||
  $config->get('payment_routing_enabled')
) {
  throw new \RuntimeException('Unsafe test configuration.');
}

$storage = \Drupal::entityTypeManager()
  ->getStorage('commerce_order');

$order = $storage->loadUnchanged(3);

if (
  !$order ||
  $order->bundle() !== 'auction_order' ||
  $order->getState()->getId() !== 'draft' ||
  $order->getData('stripe_intent') !== NULL ||
  !$order->get('payment_gateway')->isEmpty() ||
  !$order->get('payment_method')->isEmpty()
) {
  throw new \RuntimeException('Invalid test fixture.');
}

$order->set('payment_gateway', 'stripe_test');

$plan = \Drupal::service(
  'marketplace_connect.payment_routing_resolver'
)->resolve($order, 'stripe_test');

$attributes = \Drupal::service(
  'marketplace_connect.payment_intent_attributes_builder'
)->build($plan);

$client = \Drupal::service(
  'marketplace_connect.stripe_client'
)->getClient();

$service = \Drupal::service(
  'marketplace_connect.payment_intent_cancellation_service'
);

$attributes['payment_method_types'] = ['card'];
$attributes['confirm'] = FALSE;
$attributes['metadata']['marketplace_test'] = 'cancellation_smoke';

$settings = $config->getRawData();

$override = $settings;
$override['payment_routing_enabled'] = TRUE;

$intent = $client->paymentIntents->create(
  $attributes,
  [
    'idempotency_key' =>
      'cancel-test-' . bin2hex(random_bytes(16)),
  ],
);

echo 'Created test intent: ' . $intent->id . PHP_EOL;

try {
  $order->setData('stripe_intent', $intent->id);
  $order->save();

  $config->setModuleOverride($override);

  // A correct payment must not be canceled.
  $rejected = FALSE;

  try {
    $service->cancelOutdated(3, $intent->id);
  }
  catch (\DomainException $e) {
    if ($e->getMessage() !==
      'Payment is not eligible for automatic cancellation.') {
      throw $e;
    }

    $rejected = TRUE;
  }

  if (!$rejected) {
    throw new \RuntimeException(
      'Correct payment was not protected.'
    );
  }

  echo "PASS: Correct payment protected.\n";

  // Deliberately introduce incorrect seller proceeds.
  $client->paymentIntents->update(
    $intent->id,
    ['transfer_data' => ['amount' => 4000]],
  );

  $result = $service->cancelOutdated(3, $intent->id);

  if (
    $result['status'] !== 'canceled' ||
    $result['already_canceled'] !== FALSE
  ) {
    throw new \RuntimeException(
      'Unexpected cancellation result.'
    );
  }

  echo "PASS: Outdated payment canceled.\n";

  // Repeat the same cancellation request.
  $result = $service->cancelOutdated(3, $intent->id);

  if (
    $result['status'] !== 'canceled' ||
    $result['already_canceled'] !== TRUE
  ) {
    throw new \RuntimeException(
      'Repeated cancellation was not recognized.'
    );
  }

  echo "PASS: Repeated cancellation handled.\n";

  $remote = $client->paymentIntents->retrieve(
    $intent->id,
    [],
  );

  if ($remote->status !== 'canceled') {
    throw new \RuntimeException(
      'Remote cancellation was not confirmed.'
    );
  }

  echo "PASS: Stripe confirms cancellation.\n";
}
finally {
  $config->setModuleOverride($settings);

  $remote = $client->paymentIntents->retrieve(
    $intent->id,
    [],
  );

  if (in_array($remote->status, [
    'requires_payment_method',
    'requires_confirmation',
  ], TRUE)) {
    $remote = $client->paymentIntents->cancel(
      $intent->id,
      [],
    );
  }

  if ($remote->status !== 'canceled') {
    throw new \RuntimeException(
      'Cleanup blocked. Inspect test intent manually: '
      . $intent->id
    );
  }

  $fresh = $storage->loadUnchanged(3);

  if (
    $fresh &&
    $fresh->getState()->getId() === 'draft' &&
    $fresh->getData('stripe_intent') === $intent->id
  ) {
    $fresh->unsetData('stripe_intent');
    $fresh->set('payment_gateway', NULL);
    $fresh->save();

    echo "Cleanup: Order payment reference restored.\n";
  }
  else {
    throw new \RuntimeException(
      'Order changed unexpectedly; inspect manually.'
    );
  }
}

echo "\nAll 4 cancellation checks passed.\n";
