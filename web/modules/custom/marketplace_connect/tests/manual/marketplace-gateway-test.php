<?php

declare(strict_types=1);

/**
 * Tests the dedicated marketplace Stripe gateway.
 *
 * Development fixture only. Never confirms a payment.
 */

$factory = \Drupal::configFactory();

$settings = $factory->get(
  'marketplace_connect.settings'
);

$gatewayConfig = $factory->get(
  'commerce_payment.commerce_payment_gateway.marketplace_stripe_test'
);

$originalSettings = $settings->getRawData();
$originalGateway = $gatewayConfig->getRawData();

if (
  !$settings->get('enabled') ||
  $settings->get('mode') !== 'test' ||
  $settings->get('payment_routing_enabled') ||
  $settings->get('gateway_id') !== 'stripe_test' ||
  $gatewayConfig->get('status')
) {
  throw new \RuntimeException('Unsafe test configuration.');
}

$storage = \Drupal::entityTypeManager()
  ->getStorage('commerce_order');

$gatewayStorage = \Drupal::entityTypeManager()
  ->getStorage('commerce_payment_gateway');

$manager = \Drupal::service(
  'marketplace_connect.payment_attempt_manager'
);

$db = \Drupal::database();

$order = $storage->loadUnchanged(3);

if (
  !$order ||
  $order->getState()->getId() !== 'draft' ||
  (string) $order->getBalance() !== '55 USD' ||
  !$order->get('payment_gateway')->isEmpty() ||
  !$order->get('payment_method')->isEmpty() ||
  $order->getData('stripe_intent') !== NULL ||
  $order->getData('marketplace_payment_managed') !== NULL ||
  $order->getData('marketplace_payment_fingerprint') !== NULL ||
  $manager->loadOutstanding(3)
) {
  throw new \RuntimeException('Invalid order fixture.');
}

$gatewayId = 'marketplace_stripe_test';

$testSettings = $originalSettings;
$testSettings['gateway_id'] = $gatewayId;
$testSettings['payment_routing_enabled'] = TRUE;

$testGateway = $originalGateway;
$testGateway['status'] = TRUE;

$fixtureChanged = FALSE;

try {
  $gatewayConfig->setModuleOverride($testGateway);
  $settings->setModuleOverride($testSettings);

  $gatewayStorage->resetCache([$gatewayId]);
  $gateway = $gatewayStorage->load($gatewayId);

  if (
    !$gateway ||
    !$gateway->status() ||
    $gateway->getPluginId() !== 'marketplace_stripe' ||
    $gateway->getPlugin()->getMode() !== 'test'
  ) {
    throw new \RuntimeException(
      'Process-local gateway override was not applied.'
    );
  }

  echo "PASS: Dedicated test gateway available.\n";

  $plugin = $gateway->getPlugin();

  $order->set('payment_gateway', $gatewayId);
  $order->save();
  $fixtureChanged = TRUE;

  $intent = $plugin->createIntent($order);

  if (
    $intent->livemode !== FALSE ||
    $intent->status !== 'requires_payment_method' ||
    $intent->amount !== 5500 ||
    $intent->currency !== 'usd' ||
    $intent->transfer_data->amount !== 4950
  ) {
    throw new \RuntimeException(
      'Unexpected gateway payment instructions.'
    );
  }

  echo "PASS: Gateway created correctly routed Stripe payment.\n";

  $attempt = $manager->loadOutstanding(3);

  if (
    !$attempt ||
    $attempt['status'] !== 'active' ||
    $attempt['gateway_id'] !== $gatewayId ||
    $attempt['payment_intent_id'] !== $intent->id ||
    $attempt['destination_account_id'] !==
      $intent->transfer_data->destination
  ) {
    throw new \RuntimeException(
      'Gateway payment reservation is inconsistent.'
    );
  }

  echo "PASS: Gateway used durable payment coordinator.\n";

  $storage->resetCache([3]);
  $saved = $storage->loadUnchanged(3);

  if (
    $saved->getData('stripe_intent') !== $intent->id ||
    $saved->getData('marketplace_payment_managed') !== TRUE ||
    $saved->getData('marketplace_payment_fingerprint') !==
      $attempt['fingerprint']
  ) {
    throw new \RuntimeException(
      'Gateway payment attachment missing.'
    );
  }

  echo "PASS: Commerce order attachment verified.\n";

  $completion = \Drupal::service(
    'marketplace_connect.payment_completion'
  );

  $rejected = FALSE;

  try {
    $completion->complete(3, $intent->id);
  }
  catch (\DomainException $e) {
    if ($e->getMessage() !==
      'Payment has not been successfully completed.') {
      throw $e;
    }

    $rejected = TRUE;
  }

  if (!$rejected) {
    throw new \RuntimeException(
      'Unconfirmed payment accepted.'
    );
  }

  echo "PASS: Unconfirmed payment cannot mark order paid.\n";


  $reused = $plugin->createIntent($saved);

  if ($reused->id !== $intent->id) {
    throw new \RuntimeException(
      'Gateway created a duplicate payment.'
    );
  }

  echo "PASS: Gateway safely reused existing payment.\n";

  $rejected = FALSE;

  try {
    $plugin->createPaymentIntent($saved, [
      'confirm' => TRUE,
      'off_session' => TRUE,
    ]);
  }
  catch (
    \Drupal\commerce_payment\Exception\PaymentGatewayException $e
  ) {
    $rejected = TRUE;
  }

  if (!$rejected) {
    throw new \RuntimeException(
      'Unsupported payment overrides were accepted.'
    );
  }

  echo "PASS: Unsupported payment overrides rejected.\n";
}
finally {
  try {
    $outstanding = $manager->loadOutstanding(3);

    if ($outstanding) {
      if (
        $outstanding['gateway_id'] !== $gatewayId ||
        empty($outstanding['payment_intent_id'])
      ) {
        throw new \RuntimeException(
          'Uncertain payment identity. Reservation retained.'
        );
      }

      $resolved = \Drupal::service(
        'marketplace_connect.payment_intent_cancellation_service'
      )->cancelAndRelease(
        3,
        $outstanding['payment_intent_id'],
      );

      if (
        $resolved['status'] !== 'canceled' ||
        $resolved['active_order_id'] !== NULL
      ) {
        throw new \RuntimeException(
          'Gateway cancellation could not be resolved.'
        );
      }

      echo "PASS: Gateway payment canceled and released.\n";
    }

    if ($fixtureChanged) {
      $storage->resetCache([3]);
      $restored = $storage->loadUnchanged(3);

      if (
        $manager->loadOutstanding(3) ||
        $restored->getData('stripe_intent') !== NULL ||
        $restored->getData('marketplace_payment_managed') !== NULL ||
        $restored->getData('marketplace_payment_fingerprint') !== NULL
      ) {
        throw new \RuntimeException(
          'Unsafe fixture cleanup.'
        );
      }

      $restored->set('payment_gateway', NULL);
      $restored->save();

      if ($outstanding) {
        // Remove only this verified development test record.
        $db->delete('marketplace_connect_payment_attempt')
          ->condition('id', $outstanding['id'])
          ->condition('creation_key', $outstanding['creation_key'])
          ->condition('status', 'canceled')
          ->isNull('active_order_id')
          ->execute();
      }

      echo "PASS: Original order fixture restored.\n";
    }
  }
  finally {
    $settings->setModuleOverride($originalSettings);
    $gatewayConfig->setModuleOverride($originalGateway);

    $gatewayStorage->resetCache([$gatewayId]);
  }
}

echo "\nMarketplace gateway integration checks passed.\n";
