<?php

declare(strict_types=1);

use Drupal\Core\Database\IntegrityConstraintViolationException;

/**
 * Verifies payment attempt uniqueness and historical storage.
 */

$db = \Drupal::database();
$table = 'marketplace_connect_payment_attempt';

$config = \Drupal::config('marketplace_connect.settings');

if ($config->get('payment_routing_enabled')) {
  throw new \RuntimeException('Routing must remain disabled.');
}

$count = static function () use ($db, $table): int {
  return (int) $db->select($table, 'p')
    ->condition('order_id', 3)
    ->countQuery()
    ->execute()
    ->fetchField();
};

if ($count() !== 0) {
  throw new \RuntimeException('Expected empty development table.');
}

$transaction = $db->startTransaction();

try {
  $now = \Drupal::time()->getCurrentTime();

  $fields = [
    'order_id' => 3,
    'active_order_id' => 3,
    'agreement_id' => 4,
    'seller_id' => 1,
    'platform_account_id' => 'acct_simulated_platform',
    'destination_account_id' => 'acct_simulated_seller',
    'gateway_id' => 'stripe_test',
    'mode' => 'test',
    'creation_key' => 'simulated-attempt-one',
    'status' => 'preparing',
    'currency' => 'USD',
    'buyer_total' => 5500,
    'seller_proceeds' => 4950,
    'fingerprint' => str_repeat('a', 64),
    'allocation_json' => '{}',
    'created' => $now,
    'changed' => $now,
  ];

  $firstId = $db->insert($table)
    ->fields($fields)
    ->execute();

  echo "PASS: First payment reservation accepted.\n";

  $second = $fields;
  $second['creation_key'] = 'simulated-attempt-two';

  $rejected = FALSE;

  try {
    $db->insert($table)
      ->fields($second)
      ->execute();
  }
  catch (IntegrityConstraintViolationException $e) {
    $rejected = TRUE;
  }

  if (!$rejected) {
    throw new \RuntimeException(
      'Duplicate active reservation was accepted.'
    );
  }

  echo "PASS: Duplicate active reservation rejected.\n";

  // Simulate cancellation for storage testing only.
  $db->update($table)
    ->fields([
      'active_order_id' => NULL,
      'status' => 'canceled',
      'resolved' => $now,
      'changed' => $now,
    ])
    ->condition('id', $firstId)
    ->execute();

  $secondId = $db->insert($table)
    ->fields($second)
    ->execute();

  echo "PASS: Replacement reservation accepted.\n";

  $db->update($table)
    ->fields([
      'active_order_id' => NULL,
      'status' => 'canceled',
      'resolved' => $now,
    ])
    ->condition('id', $secondId)
    ->execute();

  if ($count() !== 2) {
    throw new \RuntimeException('Historical records missing.');
  }

  echo "PASS: Multiple historical attempts preserved.\n";

  $duplicate = $fields;
  $duplicate['active_order_id'] = NULL;
  $duplicate['status'] = 'canceled';

  $rejected = FALSE;

  try {
    $db->insert($table)
      ->fields($duplicate)
      ->execute();
  }
  catch (IntegrityConstraintViolationException $e) {
    $rejected = TRUE;
  }

  if (!$rejected) {
    throw new \RuntimeException('Duplicate creation key accepted.');
  }

  echo "PASS: Duplicate creation key rejected.\n";
}
finally {
  $transaction->rollBack();
}

if ($count() !== 0) {
  throw new \RuntimeException('Test cleanup failed.');
}

echo "PASS: Test records rolled back.\n";
echo "\nAll 6 storage checks passed.\n";
