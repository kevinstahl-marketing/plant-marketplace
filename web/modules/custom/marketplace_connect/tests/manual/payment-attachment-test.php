<?php

declare(strict_types=1);

/**
 * Tests initial payment attachment and subsequent identity protection.
 *
 * Uses simulated payment identities. Never creates a Stripe payment.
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

$managedKey = 'marketplace_payment_managed';
$fingerprintKey = 'marketplace_payment_fingerprint';

if (
  !$order ||
  $order->getState()->getId() !== 'draft' ||
  !$order->get('payment_gateway')->isEmpty() ||
  $order->getData('stripe_intent') !== NULL ||
  $order->getData($managedKey) !== NULL ||
  $order->getData($fingerprintKey) !== NULL ||
  $manager->loadOutstanding(3)
) {
  throw new \RuntimeException('Invalid fixture.');
}

$expectRejected = static function (
  callable $operation,
  string $message,
): void {
  try {
    $operation();
  }
  catch (\Exception $e) {
    $cause = $e;

    while ($cause) {
      if (
        $cause instanceof \DomainException &&
        $cause->getMessage() ===
          'Reserved payment identity cannot change.'
      ) {
        echo "PASS: {$message}\n";
        return;
      }

      $cause = $cause->getPrevious();
    }

    throw $e;
  }

  throw new \RuntimeException(
    'Unauthorized modification accepted: ' . $message
  );
};

$transaction = \Drupal::database()->startTransaction();

try {
  $order->set('payment_gateway', 'stripe_test');
  $order->save();

  $plan = \Drupal::service(
    'marketplace_connect.payment_routing_resolver'
  )->resolve($order, 'stripe_test');

  $attempt = $manager->reserve($plan);

  $intentId = 'pi_AttachmentSimulation123';

  $attach = static function (
    string $id,
  ) use (
    $storage,
    $managedKey,
    $fingerprintKey,
    $attempt,
  ): void {
    $storage->resetCache([3]);
    $order = $storage->loadUnchanged(3);

    $order->setData('stripe_intent', $id);
    $order->setData($managedKey, TRUE);
    $order->setData(
      $fingerprintKey,
      $attempt['fingerprint'],
    );

    $order->save();
  };

  $expectRejected(
    static fn() => $attach($intentId),
    'Preparing reservation cannot be attached.',
  );

  $manager->bindVerifiedIntent(
    (int) $attempt['id'],
    $intentId,
  );

  $expectRejected(
    static fn() => $attach('pi_DifferentSimulation456'),
    'Mismatched payment identity rejected.',
  );

  $attach($intentId);

  echo "PASS: Matching active reservation attached.\n";

  $storage->resetCache([3]);
  $saved = $storage->loadUnchanged(3);

  if (
    $saved->getData('stripe_intent') !== $intentId ||
    $saved->getData($managedKey) !== TRUE ||
    $saved->getData($fingerprintKey) !==
      $attempt['fingerprint']
  ) {
    throw new \RuntimeException(
      'Payment attachment was not persisted.'
    );
  }

  echo "PASS: Protected payment identity persisted.\n";

  $saved->save();

  echo "PASS: Unchanged protected order save permitted.\n";

  $expectRejected(
    static function () use ($storage): void {
      $storage->resetCache([3]);
      $order = $storage->loadUnchanged(3);
      $order->setData('stripe_intent', NULL);
      $order->save();
    },
    'Attached payment identity cannot be removed.',
  );

  $expectRejected(
    static function () use ($storage, $managedKey): void {
      $storage->resetCache([3]);
      $order = $storage->loadUnchanged(3);
      $order->setData($managedKey, FALSE);
      $order->save();
    },
    'Marketplace ownership marker cannot be removed.',
  );
}
finally {
  $transaction->rollBack();
  $storage->resetCache([3]);
}

$restored = $storage->loadUnchanged(3);

if (
  !$restored->get('payment_gateway')->isEmpty() ||
  $restored->getData('stripe_intent') !== NULL ||
  $restored->getData($managedKey) !== NULL ||
  $restored->getData($fingerprintKey) !== NULL ||
  $manager->loadOutstanding(3)
) {
  throw new \RuntimeException('Fixture cleanup failed.');
}

echo "PASS: Original fixture restored.\n";
echo "\nAll 8 attachment checks passed.\n";
