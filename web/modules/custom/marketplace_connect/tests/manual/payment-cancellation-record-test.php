<?php

declare(strict_types=1);

/**
 * Tests durable cancellation records and retained reservations.
 */

$config = \Drupal::config('marketplace_connect.settings');

if (
  $config->get('payment_routing_enabled') ||
  $config->get('mode') !== 'test'
) {
  throw new \RuntimeException('Unsafe configuration.');
}

$storage = \Drupal::entityTypeManager()
  ->getStorage('commerce_order');

$order = $storage->loadUnchanged(3);

$manager = \Drupal::service(
  'marketplace_connect.payment_attempt_manager'
);

if (
  !$order ||
  $order->getState()->getId() !== 'draft' ||
  !$order->get('payment_gateway')->isEmpty() ||
  $order->getData('stripe_intent') !== NULL ||
  $manager->loadOutstanding(3)
) {
  throw new \RuntimeException('Invalid fixture.');
}

$order->set('payment_gateway', 'stripe_test');

$plan = \Drupal::service(
  'marketplace_connect.payment_routing_resolver'
)->resolve($order, 'stripe_test');

$expectRejected = static function (
  callable $operation,
  string $expected,
): void {
  try {
    $operation();
  }
  catch (\DomainException $e) {
    if ($e->getMessage() !== $expected) {
      throw $e;
    }

    echo "PASS: {$expected}\n";
    return;
  }

  throw new \RuntimeException(
    'Invalid operation was permitted.'
  );
};

$transaction = \Drupal::database()->startTransaction();

try {
  $attempt = $manager->reserve($plan);

  $id = (int) $attempt['id'];
  $intentId = 'pi_CancellationSimulation123';

  $expectRejected(
    static fn() => $manager->recordVerifiedCancellation(
      $id,
      $intentId,
    ),
    'Invalid cancellation reservation.',
  );

  $manager->bindVerifiedIntent($id, $intentId);

  $expectRejected(
    static fn() => $manager->recordVerifiedCancellation(
      $id,
      'pi_DifferentSimulation456',
    ),
    'Invalid cancellation reservation.',
  );

  $canceled = $manager->recordVerifiedCancellation(
    $id,
    $intentId,
  );

  if (
    $canceled['status'] !== 'canceled' ||
    $canceled['payment_intent_id'] !== $intentId ||
    empty($canceled['resolved'])
  ) {
    throw new \RuntimeException(
      'Incorrect cancellation record.'
    );
  }

  echo "PASS: Cancellation recorded with original identity.\n";

  if ((int) $canceled['active_order_id'] !== 3) {
    throw new \RuntimeException(
      'Reservation was released prematurely.'
    );
  }

  echo "PASS: Order reservation remains occupied.\n";

  $again = $manager->recordVerifiedCancellation(
    $id,
    $intentId,
  );

  if (
    (int) $again['id'] !== $id ||
    $again['resolved'] !== $canceled['resolved']
  ) {
    throw new \RuntimeException(
      'Repeated cancellation changed the record.'
    );
  }

  echo "PASS: Repeated cancellation recording is harmless.\n";

  $expectRejected(
    static fn() => $manager->reserve($plan),
    'Order already has an outstanding payment attempt.',
  );

  $expectRejected(
    static fn() => $manager->bindVerifiedIntent(
      $id,
      $intentId,
    ),
    'Payment reservation cannot be bound.',
  );
}
finally {
  $transaction->rollBack();
}

if ($manager->loadOutstanding(3)) {
  throw new \RuntimeException('Cleanup failed.');
}

echo "PASS: Test records rolled back.\n";
echo "\nAll 8 cancellation record checks passed.\n";
