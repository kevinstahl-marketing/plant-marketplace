<?php

declare(strict_types=1);

namespace Drupal\marketplace_connect\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\marketplace_connect\ValueObject\PaymentRoutingPlan;

/**
 * Manages durable marketplace payment attempt reservations.
 *
 * Does not create, confirm, cancel, or settle Stripe payments.
 */
final class PaymentAttemptManager {

  private const TABLE = 'marketplace_connect_payment_attempt';

  public function __construct(
    private readonly Connection $database,
    private readonly TimeInterface $time,
    private readonly PaymentAllocationFingerprint $fingerprint,
    private readonly PaymentIntentAttributesBuilder $builder,
  ) {}

  public function load(int $attemptId): ?array {
    $record = $this->database
      ->select(self::TABLE, 'p')
      ->fields('p')
      ->condition('id', $attemptId)
      ->execute()
      ->fetchAssoc();

    return $record ?: NULL;
  }

  public function loadOutstanding(int $orderId): ?array {
    $record = $this->database
      ->select(self::TABLE, 'p')
      ->fields('p')
      ->condition('active_order_id', $orderId)
      ->execute()
      ->fetchAssoc();

    return $record ?: NULL;
  }

  public function hasSettledAttempt(int $orderId): bool {
    return (bool) $this->database
      ->select(self::TABLE, 'p')
      ->condition('order_id', $orderId)
      ->condition('status', 'settled')
      ->countQuery()
      ->execute()
      ->fetchField();
  }

  /**
   * Reserves a new payment attempt from a validated routing plan.
   */
  public function reserve(PaymentRoutingPlan $plan): array {
    if ($plan->mode !== 'test') {
      throw new \DomainException(
        'Only test payment attempts are supported.'
      );
    }

    if ($this->hasSettledAttempt($plan->orderId)) {
      throw new \DomainException(
        'Order already has a settled payment attempt.'
      );
    }

    if ($this->loadOutstanding($plan->orderId)) {
      throw new \DomainException(
        'Order already has an outstanding payment attempt.'
      );
    }

    $allocation = $plan->allocation;
    $now = $this->time->getCurrentTime();

    $creationKey =
      'marketplace-payment-' . bin2hex(random_bytes(24));

    $request = $this->builder->build($plan);

    $request['payment_method_types'] = ['card'];
    $request['capture_method'] = 'automatic';
    $request['confirm'] = FALSE;

    $request['metadata']['order_id'] =
      (string) $plan->orderId;

    $request['metadata']['marketplace_creation_key'] =
      $creationKey;

    $fields = [
      'order_id' => $plan->orderId,
      'active_order_id' => $plan->orderId,
      'agreement_id' => $plan->agreementId,
      'seller_id' => $plan->sellerId,
      'platform_account_id' => $plan->platformAccountId,
      'destination_account_id' => $plan->destinationAccountId,
      'gateway_id' => $plan->gatewayId,
      'mode' => $plan->mode,
      'creation_key' => $creationKey,
      'request_json' => json_encode(
        $request,
        JSON_THROW_ON_ERROR,
      ),
      'payment_intent_id' => NULL,
      'status' => 'preparing',
      'currency' => $allocation->currency,
      'buyer_total' => $allocation->buyerTotal,
      'seller_proceeds' => $allocation->sellerProceeds,
      'fingerprint' => $this->fingerprint->generate($allocation),
      'allocation_json' => json_encode([
        'currency' => $allocation->currency,
        'merchandise' => $allocation->merchandise,
        'shipping' => $allocation->shipping,
        'tax' => $allocation->tax,
        'commission' => $allocation->commission,
        'seller_proceeds' => $allocation->sellerProceeds,
        'buyer_total' => $allocation->buyerTotal,
      ], JSON_THROW_ON_ERROR),
      'created' => $now,
      'changed' => $now,
      'resolved' => NULL,
    ];

    $id = $this->database
      ->insert(self::TABLE)
      ->fields($fields)
      ->execute();

    return ['id' => (int) $id] + $fields;
  }


  /**
   * Records a remotely verified payment identity.
   *
   * Caller must verify Stripe identity and financial instructions first.
   * This operation does not authorize payment confirmation.
   */
  public function bindVerifiedIntent(
    int $attemptId,
    string $intentId,
  ): array {
    if ($attemptId <= 0 ||
        !preg_match('/^pi_[a-zA-Z0-9]+$/D', $intentId)) {
      throw new \DomainException('Invalid payment identity.');
    }

    $attempt = $this->load($attemptId);

    if (
      !$attempt ||
      $attempt['mode'] !== 'test' ||
      (int) $attempt['order_id'] <= 0 ||
      (int) $attempt['active_order_id'] !==
        (int) $attempt['order_id']
    ) {
      throw new \DomainException(
        'Invalid payment reservation.'
      );
    }

    // Repeated binding of the same payment is harmless.
    if (
      $attempt['status'] === 'active' &&
      $attempt['payment_intent_id'] === $intentId
    ) {
      return $attempt;
    }

    if (
      $attempt['status'] !== 'preparing' ||
      $attempt['payment_intent_id'] !== NULL
    ) {
      throw new \DomainException(
        'Payment reservation cannot be bound.'
      );
    }

    $updated = $this->database
      ->update(self::TABLE)
      ->fields([
        'payment_intent_id' => $intentId,
        'status' => 'active',
        'changed' => $this->time->getCurrentTime(),
      ])
      ->condition('id', $attemptId)
      ->condition('mode', 'test')
      ->condition('status', 'preparing')
      ->condition('active_order_id', $attempt['order_id'])
      ->isNull('payment_intent_id')
      ->execute();

    $stored = $this->load($attemptId);

    if (
      !$stored ||
      $stored['status'] !== 'active' ||
      $stored['payment_intent_id'] !== $intentId ||
      (int) $stored['active_order_id'] !==
        (int) $stored['order_id']
    ) {
      throw new \RuntimeException(
        'Payment binding could not be verified.'
      );
    }

    return $stored;
  }

}
