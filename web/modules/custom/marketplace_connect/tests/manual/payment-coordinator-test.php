<?php

declare(strict_types=1);

/**
 * Tests coordinated payment reservation and recovery.
 */

$config = \Drupal::config('marketplace_connect.settings');

if (
  !$config->get('enabled') ||
  $config->get('mode') !== 'test' ||
  $config->get('payment_routing_enabled')
) {
  throw new \RuntimeException('Unsafe configuration.');
}

$storage = \Drupal::entityTypeManager()
  ->getStorage('commerce_order');

$order = $storage->loadUnchanged(3);

if (
  !$order ||
  $order->getState()->getId() !== 'draft' ||
  $order->getData('stripe_intent') !== NULL ||
  !$order->get('payment_gateway')->isEmpty()
) {
  throw new \RuntimeException('Invalid test order.');
}

$manager = \Drupal::service(
  'marketplace_connect.payment_attempt_manager'
);

$coordinator = \Drupal::service(
  'marketplace_connect.payment_coordinator'
);

$lock = \Drupal::service('lock');

$lockName = 'marketplace_connect.payment_order.3';

if (
  $manager->loadOutstanding(3) ||
  $manager->hasSettledAttempt(3)
) {
  throw new \RuntimeException('Existing payment attempt.');
}

$settings = $config->getRawData();
$override = $settings;
$override['payment_routing_enabled'] = TRUE;

$transaction = \Drupal::database()->startTransaction();

try {
  // Save the temporary gateway assignment before enabling routing.
  $order->set('payment_gateway', 'stripe_test');
  $order->save();

  $config->setModuleOverride($override);

  $first = $coordinator->prepare(3);

  if (
    $first['status'] !== 'preparing' ||
    (int) $first['order_id'] !== 3 ||
    (int) $first['buyer_total'] !== 5500 ||
    (int) $first['seller_proceeds'] !== 4950 ||
    $first['payment_intent_id'] !== NULL
  ) {
    throw new \RuntimeException('Incorrect reservation.');
  }

  echo "PASS: Coordinator prepared payment reservation.\n";

  $second = $coordinator->prepare(3);

  if ((int) $first['id'] !== (int) $second['id']) {
    throw new \RuntimeException(
      'Coordinator created duplicate reservation.'
    );
  }

  echo "PASS: Existing reservation recovered.\n";

  if ($first['creation_key'] !== $second['creation_key']) {
    throw new \RuntimeException('Creation identity changed.');
  }

  echo "PASS: Original creation key preserved.\n";

  if ($first['request_json'] !== $second['request_json']) {
    throw new \RuntimeException('Stored request changed.');
  }

  echo "PASS: Original payment request preserved.\n";

  if (!$lock->lockMayBeAvailable($lockName)) {
    throw new \RuntimeException(
      'Marketplace lock was not released.'
    );
  }

  echo "PASS: Marketplace lock released.\n";

  $manager->bindVerifiedIntent(
    (int) $first['id'],
    'pi_CoordinatorSimulation123',
  );

  $rejected = FALSE;

  try {
    $coordinator->prepare(3);
  }
  catch (\DomainException $e) {
    if ($e->getMessage() !==
      'Active payment requires lifecycle inspection.') {
      throw $e;
    }

    $rejected = TRUE;
  }

  if (!$rejected) {
    throw new \RuntimeException(
      'Active attempt was incorrectly prepared again.'
    );
  }

  echo "PASS: Active payment requires inspection.\n";

  if (!$lock->lockMayBeAvailable($lockName)) {
    throw new \RuntimeException(
      'Marketplace lock leaked after exception.'
    );
  }

  echo "PASS: Lock released after rejected operation.\n";
}
finally {
  $config->setModuleOverride($settings);
  $transaction->rollBack();
  $storage->resetCache([3]);
}

$restored = $storage->loadUnchanged(3);

if (
  !$restored ||
  !$restored->get('payment_gateway')->isEmpty() ||
  $restored->getData('stripe_intent') !== NULL ||
  $manager->loadOutstanding(3)
) {
  throw new \RuntimeException('Fixture cleanup failed.');
}

echo "PASS: Original order and reservations restored.\n";

echo "\nAll 8 coordinator checks passed.\n";
