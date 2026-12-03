<?php

declare(strict_types=1);

/**
 * Executes and records a successful Stripe Connect test payment.
 *
 * Dedicated development order only.
 * Preserves successful payment and transfer records.
 */

$orderId = 4;
$gatewayId = 'marketplace_stripe_test';

$factory = \Drupal::configFactory();

$settings = $factory->get(
  'marketplace_connect.settings'
);

$gatewayConfig = $factory->get(
  'commerce_payment.commerce_payment_gateway.' . $gatewayId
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
  throw new \RuntimeException(
    'Unsafe development configuration.'
  );
}

$entities = \Drupal::entityTypeManager();

$orders = $entities->getStorage('commerce_order');
$gateways = $entities->getStorage('commerce_payment_gateway');
$payments = $entities->getStorage('commerce_payment');

$manager = \Drupal::service(
  'marketplace_connect.payment_attempt_manager'
);

$order = $orders->loadUnchanged($orderId);

if (
  !$order ||
  $order->bundle() !== 'auction_order' ||
  $order->getState()->getId() !== 'draft' ||
  (string) $order->getTotalPrice() !== '15 USD' ||
  (string) $order->getBalance() !== '15 USD' ||
  !$order->get('payment_gateway')->isEmpty() ||
  !$order->get('payment_method')->isEmpty() ||
  $order->getData('stripe_intent') !== NULL ||
  $order->getData('marketplace_payment_managed') !== NULL ||
  $order->getData('marketplace_payment_fingerprint') !== NULL ||
  $manager->loadOutstanding($orderId) ||
  $payments->loadMultipleByOrder($order)
) {
  throw new \RuntimeException(
    'Invalid or previously used test order.'
  );
}

$agreement = \Drupal::service(
  'marketplace_finance.transaction_manager'
)->loadByOrder($orderId);

if (
  !$agreement ||
  (int) $agreement['id'] !== 5 ||
  (int) $agreement['seller_id'] !== 1 ||
  (int) $agreement['commission_amount'] !== 150 ||
  (int) $agreement['seller_proceeds'] !== 1350
) {
  throw new \RuntimeException(
    'Unexpected financial agreement.'
  );
}

$testSettings = $originalSettings;
$testSettings['gateway_id'] = $gatewayId;
$testSettings['payment_routing_enabled'] = TRUE;

$testGateway = $originalGateway;
$testGateway['status'] = TRUE;

try {
  $settings->setModuleOverride($testSettings);
  $gatewayConfig->setModuleOverride($testGateway);

  $gateways->resetCache([$gatewayId]);

  $gateway = $gateways->load($gatewayId);

  if (
    !$gateway ||
    !$gateway->status() ||
    $gateway->getPluginId() !== 'marketplace_stripe' ||
    $gateway->getPlugin()->getMode() !== 'test'
  ) {
    throw new \RuntimeException(
      'Invalid marketplace test gateway.'
    );
  }

  $client = \Drupal::service(
    'marketplace_connect.stripe_client'
  )->getClient();

  $order->set('payment_gateway', $gatewayId);
  $order->save();

  $intent = $gateway->getPlugin()->createIntent($order);

  $attempt = $manager->loadOutstanding($orderId);

  if (
    !$attempt ||
    $attempt['payment_intent_id'] !== $intent->id ||
    $intent->livemode !== FALSE ||
    $intent->status !== 'requires_payment_method' ||
    $intent->amount !== 1500 ||
    $intent->currency !== 'usd' ||
    $intent->transfer_data->amount !== 1350 ||
    $intent->transfer_data->destination !==
      $attempt['destination_account_id']
  ) {
    throw new \RuntimeException(
      'Incorrect test payment instructions.'
    );
  }

  echo "PASS: Marketplace payment created.\n";
  echo "PaymentIntent: {$intent->id}\n";
  echo "PASS: Buyer amount is 1500 cents.\n";
  echo "PASS: Seller allocation is 1350 cents.\n";

  // Stripe's test payment method. No real card or funds.
  $confirmed = $client->paymentIntents->confirm(
    $intent->id,
    ['payment_method' => 'pm_card_visa'],
    [
      'idempotency_key' =>
        'marketplace-test-confirm-' . $intent->id,
    ],
  );

  if (
    $confirmed->livemode !== FALSE ||
    $confirmed->status !== 'succeeded' ||
    $confirmed->amount_received !== 1500
  ) {
    throw new \RuntimeException(
      'Stripe test payment did not succeed.'
    );
  }

  echo "PASS: Stripe successfully received test payment.\n";

  $completion = \Drupal::service(
    'marketplace_connect.payment_completion'
  );

  $payment = $completion->complete(
    $orderId,
    $confirmed->id,
  );

  echo "PASS: Commerce payment recorded.\n";
  echo "Commerce payment ID: {$payment->id()}\n";

  $orders->resetCache([$orderId]);

  $paid = $orders->loadUnchanged($orderId);

  $settled = $manager->loadOutstanding($orderId);

  if (
    !$paid->getBalance()->isZero() ||
    $payment->getState()->getId() !== 'completed' ||
    !$settled ||
    $settled['status'] !== 'settled'
  ) {
    throw new \RuntimeException(
      'Local payment settlement is incomplete.'
    );
  }

  echo "PASS: Order balance is zero.\n";
  echo "PASS: Payment reservation settled.\n";

  $repeated = $completion->complete(
    $orderId,
    $confirmed->id,
  );

  if (
    $repeated->id() !== $payment->id() ||
    count($payments->loadMultipleByOrder($paid)) !== 1
  ) {
    throw new \RuntimeException(
      'Duplicate local payment detected.'
    );
  }

  echo "PASS: Repeated completion is idempotent.\n";

  $charge = $client->charges->retrieve(
    (string) $confirmed->latest_charge,
  );

  if (empty($charge->transfer)) {
    throw new \RuntimeException(
      'Seller transfer reference is unavailable.'
    );
  }

  $transfer = $client->transfers->retrieve(
    (string) $charge->transfer,
  );

  if (
    $transfer->livemode !== FALSE ||
    $transfer->amount !== 1350 ||
    $transfer->currency !== 'usd' ||
    $transfer->destination !==
      $attempt['destination_account_id'] ||
    $transfer->source_transaction !== $charge->id ||
    $transfer->amount_reversed !== 0
  ) {
    throw new \RuntimeException(
      'Seller transfer verification failed.'
    );
  }

  echo "PASS: Actual Stripe test seller transfer verified.\n";

  echo json_encode([
    'order_id' => $orderId,
    'payment_id' => $payment->id(),
    'payment_intent' => $confirmed->id,
    'transfer_id' => $transfer->id,
    'buyer_paid_cents' => $confirmed->amount_received,
    'seller_transfer_cents' => $transfer->amount,
    'gross_commission_cents' =>
      $confirmed->amount_received - $transfer->amount,
    'order_balance' => (string) $paid->getBalance(),
    'reservation_status' => $settled['status'],
  ], JSON_PRETTY_PRINT) . PHP_EOL;

  echo "\nSUCCESS: Marketplace test payment completed.\n";
}
finally {
  // Always restore process-local settings.
  // Preserve all payment records, including failed attempts.
  $settings->setModuleOverride($originalSettings);
  $gatewayConfig->setModuleOverride($originalGateway);

  $gateways->resetCache([$gatewayId]);
}
