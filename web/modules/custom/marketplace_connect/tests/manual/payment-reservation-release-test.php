<?php

declare(strict_types=1);

/**
 * Tests attachment and validated cancellation detachment.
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

  $manager->recordVerifiedCancellation(
    (int) $attempt['id'],
    $intentId,
  );

  echo "PASS: Cancellation recorded.\n";

  $rejected = FALSE;

  try {
    $manager->releaseCanceledReservation(
      (int) $attempt['id'],
      $saved,
    );
  }
  catch (\DomainException $e) {
    if ($e->getMessage() !==
      'Payment attachment must be cleared before release.') {
      throw $e;
    }

    $rejected = TRUE;
  }

  if (!$rejected) {
    throw new \RuntimeException(
      'Attached reservation was released prematurely.'
    );
  }

  echo "PASS: Premature reservation release rejected.\n";


  $saved->setData('stripe_intent', NULL);
  $saved->setData($managedKey, NULL);
  $saved->setData($fingerprintKey, NULL);

  $saved->save();

  echo "PASS: Canceled payment detached from order.\n";

  $storage->resetCache([3]);
  $detached = $storage->loadUnchanged(3);

  if (
    $detached->getData('stripe_intent') !== NULL ||
    $detached->getData($managedKey) !== NULL ||
    $detached->getData($fingerprintKey) !== NULL
  ) {
    throw new \RuntimeException(
      'Payment detachment was not persisted.'
    );
  }

  echo "PASS: Detached order identity verified.\n";

  $reserved = $manager->loadOutstanding(3);

  if (
    !$reserved ||
    $reserved['status'] !== 'canceled' ||
    $reserved['payment_intent_id'] !== $intentId ||
    (int) $reserved['active_order_id'] !== 3
  ) {
    throw new \RuntimeException(
      'Canceled reservation was lost.'
    );
  }

  echo "PASS: Cancellation history and reservation retained.\n";

  $released = $manager->releaseCanceledReservation(
    (int) $attempt['id'],
    $detached,
  );

  if (
    $released['status'] !== 'canceled' ||
    $released['active_order_id'] !== NULL ||
    $released['payment_intent_id'] !== $intentId ||
    $released['resolved'] !== $reserved['resolved']
  ) {
    throw new \RuntimeException(
      'Incorrect released reservation.'
    );
  }

  echo "PASS: Canceled reservation released.\n";

  if ($manager->loadOutstanding(3)) {
    throw new \RuntimeException(
      'Order remains reserved.'
    );
  }

  echo "PASS: Order reservation is available.\n";

  $again = $manager->releaseCanceledReservation(
    (int) $attempt['id'],
    $detached,
  );

  if ($again !== $released) {
    throw new \RuntimeException(
      'Repeated release changed cancellation history.'
    );
  }

  echo "PASS: Repeated release is harmless.\n";

  $replacement = $manager->reserve($plan);

  if (
    (int) $replacement['id'] === (int) $attempt['id'] ||
    $replacement['creation_key'] ===
      $attempt['creation_key'] ||
    $replacement['status'] !== 'preparing'
  ) {
    throw new \RuntimeException(
      'Incorrect replacement reservation.'
    );
  }

  echo "PASS: Replacement reservation created.\n";

  $historical = $manager->load((int) $attempt['id']);

  if (
    !$historical ||
    $historical['status'] !== 'canceled' ||
    $historical['payment_intent_id'] !== $intentId ||
    $historical['active_order_id'] !== NULL
  ) {
    throw new \RuntimeException(
      'Original cancellation history lost.'
    );
  }

  echo "PASS: Original payment history preserved.\n";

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
echo "\nAll 15 cancellation release checks passed.\n";
