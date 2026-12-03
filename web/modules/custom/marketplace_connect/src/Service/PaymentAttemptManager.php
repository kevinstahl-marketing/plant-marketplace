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

}
