<?php

declare(strict_types=1);

/**
 * Tests coordinated Stripe payment creation and binding.
 *
 * Development fixture only. Never confirms payments.
 */

$config = \Drupal::config('marketplace_connect.settings');

if (
  !$config->get('enabled') ||
  $config->get('mode') !== 'test' ||
  $config->get('payment_routing_enabled')
) {
  throw new \RuntimeException('Unsafe configuration.');
}

$db = \Drupal::database();
$table = 'marketplace_connect_payment_attempt';

$storage = \Drupal::entityTypeManager()
  ->getStorage('commerce_order');

$order = $storage->loadUnchanged(3);

if (
  !$order ||
  $order->getState()->getId() !== 'draft' ||
  $order->getData('stripe_intent') !== NULL ||
  !$order->get('payment_gateway')->isEmpty() ||
  (string) $order->getBalance() !== '55 USD'
) {
  throw new \RuntimeException('Invalid order fixture.');
}

if ((int) $db->select($table, 'p')
  ->condition('order_id', 3)
  ->countQuery()
  ->execute()
  ->fetchField() !== 0) {
  throw new \RuntimeException('Test order already has payment attempts.');
}

$manager = \Drupal::service(
  'marketplace_connect.payment_attempt_manager'
);

$coordinator = \Drupal::service(
  'marketplace_connect.payment_coordinator'
);

$client = \Drupal::service(
  'marketplace_connect.stripe_client'
)->getClient();

$settings = $config->getRawData();
$override = $settings;
$override['payment_routing_enabled'] = TRUE;

try {
  $order->set('payment_gateway', 'stripe_test');
  $order->save();

  $config->setModuleOverride($override);

  $attempt = $coordinator->createPayment(3);

  if (
    $attempt['status'] !== 'active' ||
    !str_starts_with($attempt['payment_intent_id'], 'pi_') ||
    (int) $attempt['active_order_id'] !== 3
  ) {
    throw new \RuntimeException('Invalid active attempt.');
  }

  echo "PASS: Coordinator created and bound payment.\n";

  $intentId = $attempt['payment_intent_id'];

  echo "Stripe intent: {$intentId}\n";

  $remote = $client->paymentIntents->retrieve($intentId);

  if (
    $remote->livemode !== FALSE ||
    $remote->status !== 'requires_payment_method' ||
    $remote->amount !== 5500 ||
    $remote->currency !== 'usd'
  ) {
    throw new \RuntimeException('Unexpected remote payment.');
  }

  echo "PASS: Correct unconfirmed test payment verified.\n";

  if (
    $remote->transfer_data->amount !== 4950 ||
    $remote->transfer_data->destination !==
      $attempt['destination_account_id']
  ) {
    throw new \RuntimeException('Incorrect seller routing.');
  }

  echo "PASS: Seller transfer instructions verified.\n";

  $stored = $manager->loadOutstanding(3);

  if (
    !$stored ||
    (int) $stored['id'] !== (int) $attempt['id'] ||
    $stored['payment_intent_id'] !== $intentId
  ) {
    throw new \RuntimeException('Durable binding missing.');
  }

  echo "PASS: Payment identity persisted in database.\n";

  $storage->resetCache([3]);
  $attached = $storage->loadUnchanged(3);

  if (
    !$attached ||
    $attached->getData('stripe_intent') !== $intentId ||
    $attached->getData('marketplace_payment_managed') !== TRUE ||
    $attached->getData('marketplace_payment_fingerprint') !==
      $attempt['fingerprint']
  ) {
    throw new \RuntimeException(
      'Automatic Commerce attachment failed.'
    );
  }

  echo "PASS: Commerce order automatically attached and protected.\n";


  $reused = $coordinator->createPayment(3);

  if (
    (int) $reused['id'] !== (int) $attempt['id'] ||
    $reused['payment_intent_id'] !== $intentId ||
    $reused['creation_key'] !== $attempt['creation_key']
  ) {
    throw new \RuntimeException(
      'Existing payment was not safely reused.'
    );
  }

  echo "PASS: Existing Stripe payment safely reused.\n";

  if ((int) $db->select($table, 'p')
    ->condition('order_id', 3)
    ->countQuery()
    ->execute()
    ->fetchField() !== 1) {
    throw new \RuntimeException(
      'Unexpected additional payment reservation.'
    );
  }

  echo "PASS: No duplicate payment reservation created.\n";

  // Change only the seller allocation on the test PaymentIntent.
  $client->paymentIntents->update($intentId, [
    'transfer_data' => [
      'amount' => 4000,
    ],
  ]);

  try {
    $rejected = FALSE;

    try {
      $coordinator->createPayment(3);
    }
    catch (\DomainException $e) {
      if ($e->getMessage() !==
        'Active payment requires resolution: cancel_and_replace') {
        throw $e;
      }

      $rejected = TRUE;
    }

    if (!$rejected) {
      throw new \RuntimeException(
        'Inconsistent payment was reused.'
      );
    }

    echo "PASS: Incorrect seller allocation blocks reuse.\n";
  }
  finally {
    $client->paymentIntents->update($intentId, [
      'transfer_data' => [
        'amount' => 4950,
      ],
    ]);
  }

  $recovered = $coordinator->createPayment(3);

  if ($recovered['payment_intent_id'] !== $intentId) {
    throw new \RuntimeException(
      'Restored payment was not recovered.'
    );
  }

  echo "PASS: Restored payment safely recovered.\n";

  if (!\Drupal::service('lock')->lockMayBeAvailable(
    'marketplace_connect.payment_order.3'
  )) {
    throw new \RuntimeException('Marketplace lock leaked.');
  }

  echo "PASS: Marketplace lock released.\n";
}
finally {
  $config->setModuleOverride($settings);

  $stored = $manager->loadOutstanding(3);

  if ($stored) {
    if (!$stored['payment_intent_id']) {
      throw new \RuntimeException(
        'Remote identity uncertain. Reservation retained for recovery.'
      );
    }

    $intentId = $stored['payment_intent_id'];

    $remote = $client->paymentIntents->retrieve($intentId);

    if (
      $remote->livemode !== FALSE ||
      $remote->metadata->marketplace_creation_key !==
        $stored['creation_key']
    ) {
      throw new \RuntimeException('Unsafe cleanup identity.');
    }

    $resolved = \Drupal::service(
      'marketplace_connect.payment_intent_cancellation_service'
    )->cancelAndRelease(3, $intentId);

    if (
      $resolved['status'] !== 'canceled' ||
      $resolved['active_order_id'] !== NULL ||
      $resolved['payment_intent_id'] !== $intentId
    ) {
      throw new \RuntimeException(
        'Cancellation resolution failed.'
      );
    }

    $remote = $client->paymentIntents->retrieve($intentId);

    if ($remote->status !== 'canceled' ||
        $remote->livemode !== FALSE) {
      throw new \RuntimeException(
        'Remote cancellation not verified.'
      );
    }

    if ($manager->loadOutstanding(3)) {
      throw new \RuntimeException(
        'Order reservation remains occupied.'
      );
    }

    echo "PASS: Local cancellation and reservation release verified.\n";

    echo "PASS: Remote test payment canceled.\n";
  }

  $storage->resetCache([3]);
  $restored = $storage->loadUnchanged(3);

  if (
    !$restored ||
    $restored->getData('stripe_intent') !== NULL ||
    $restored->getData('marketplace_payment_managed') !== NULL ||
    $restored->getData('marketplace_payment_fingerprint') !== NULL ||
    $restored->getState()->getId() !== 'draft'
  ) {
    throw new \RuntimeException(
      'Order changed unexpectedly. Manual recovery required.'
    );
  }

  $restored->set('payment_gateway', NULL);
  $restored->save();

  if ($stored) {
    // Development fixture cleanup only.
    $db->delete($table)
      ->condition('id', $stored['id'])
      ->condition('creation_key', $stored['creation_key'])
      ->execute();
  }

  echo "PASS: Test fixture restored.\n";
}

echo "\nAll 13 coordinator execution checks passed.\n";
