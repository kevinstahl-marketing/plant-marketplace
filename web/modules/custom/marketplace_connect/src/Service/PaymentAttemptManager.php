<?php

declare(strict_types=1);

namespace Drupal\marketplace_connect\Service;

use Drupal\commerce_order\Entity\OrderInterface;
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


  /**
   * Records a verified remote cancellation without releasing the order.
   *
   * Caller must independently verify cancellation with Stripe.
   */
  public function recordVerifiedCancellation(
    int $attemptId,
    string $intentId,
  ): array {
    $attempt = $this->load($attemptId);

    if (
      !$attempt ||
      $attempt['mode'] !== 'test' ||
      $attempt['payment_intent_id'] !== $intentId ||
      !preg_match('/^pi_[a-zA-Z0-9]+$/D', $intentId) ||
      (int) $attempt['order_id'] <= 0 ||
      (int) $attempt['active_order_id'] !==
        (int) $attempt['order_id']
    ) {
      throw new \DomainException(
        'Invalid cancellation reservation.'
      );
    }

    if ($attempt['status'] === 'canceled') {
      return $attempt;
    }

    if ($attempt['status'] !== 'active') {
      throw new \DomainException(
        'Payment reservation cannot be canceled.'
      );
    }

    $now = $this->time->getCurrentTime();

    $this->database
      ->update(self::TABLE)
      ->fields([
        'status' => 'canceled',
        'changed' => $now,
        'resolved' => $now,
      ])
      ->condition('id', $attemptId)
      ->condition('status', 'active')
      ->condition('mode', 'test')
      ->condition('payment_intent_id', $intentId)
      ->condition('active_order_id', $attempt['order_id'])
      ->execute();

    $stored = $this->load($attemptId);

    if (
      !$stored ||
      $stored['status'] !== 'canceled' ||
      $stored['payment_intent_id'] !== $intentId ||
      (int) $stored['active_order_id'] !==
        (int) $stored['order_id']
    ) {
      throw new \RuntimeException(
        'Cancellation record could not be verified.'
      );
    }

    return $stored;
  }


  /**
   * Releases a canceled reservation after persisted order detachment.
   *
   * Caller must hold the marketplace and applicable order locks.
   */
  public function releaseCanceledReservation(
    int $attemptId,
    OrderInterface $order,
  ): array {
    $attempt = $this->load($attemptId);

    if (
      !$attempt ||
      $attempt['status'] !== 'canceled' ||
      $attempt['mode'] !== 'test' ||
      empty($attempt['resolved']) ||
      !is_string($attempt['payment_intent_id']) ||
      !preg_match(
        '/^pi_[a-zA-Z0-9]+$/D',
        $attempt['payment_intent_id'],
      ) ||
      $order->isNew() ||
      $order->bundle() !== 'auction_order' ||
      (int) $order->id() !== (int) $attempt['order_id'] ||
      $order->getState()->getId() !== 'draft'
    ) {
      throw new \DomainException(
        'Invalid canceled reservation release.'
      );
    }

    // Verify persisted state, not merely the caller's in-memory order.
    $persisted = \Drupal::entityTypeManager()
      ->getStorage('commerce_order')
      ->loadUnchanged($order->id());

    if (
      !$persisted ||
      $persisted->bundle() !== 'auction_order' ||
      $persisted->getState()->getId() !== 'draft'
    ) {
      throw new \DomainException(
        'Persisted order is unavailable for release.'
      );
    }

    foreach ([
      'stripe_intent',
      MarketplacePaymentScope::MANAGED_KEY,
      MarketplaceOrderFinancialGuard::FINGERPRINT_KEY,
    ] as $key) {
      if (
        $order->getData($key) !== NULL ||
        $persisted->getData($key) !== NULL
      ) {
        throw new \DomainException(
          'Payment attachment must be cleared before release.'
        );
      }
    }

    if ($attempt['active_order_id'] === NULL) {
      return $attempt;
    }

    if (
      (int) $attempt['active_order_id'] !==
        (int) $attempt['order_id']
    ) {
      throw new \DomainException(
        'Invalid active order reservation.'
      );
    }

    $this->database
      ->update(self::TABLE)
      ->fields([
        'active_order_id' => NULL,
        'changed' => $this->time->getCurrentTime(),
      ])
      ->condition('id', $attemptId)
      ->condition('mode', 'test')
      ->condition('status', 'canceled')
      ->condition(
        'payment_intent_id',
        $attempt['payment_intent_id'],
      )
      ->condition('active_order_id', $attempt['order_id'])
      ->execute();

    $stored = $this->load($attemptId);

    if (
      !$stored ||
      $stored['status'] !== 'canceled' ||
      $stored['active_order_id'] !== NULL ||
      $stored['payment_intent_id'] !==
        $attempt['payment_intent_id']
    ) {
      throw new \RuntimeException(
        'Reservation release could not be verified.'
      );
    }

    return $stored;
  }


  /**
   * Records a verified successful marketplace payment.
   *
   * Caller must hold the order lock and verify the remote payment
   * and corresponding completed Commerce payment.
   */
  public function recordVerifiedSettlement(
    int $attemptId,
    string $intentId,
  ): array {
    $attempt = $this->load($attemptId);

    if (
      !$attempt ||
      $attempt['mode'] !== 'test' ||
      $attempt['payment_intent_id'] !== $intentId ||
      !preg_match('/^pi_[a-zA-Z0-9]+$/D', $intentId) ||
      (int) $attempt['order_id'] <= 0 ||
      (int) $attempt['active_order_id'] !==
        (int) $attempt['order_id']
    ) {
      throw new \DomainException(
        'Invalid settlement reservation.'
      );
    }

    if ($attempt['status'] === 'settled') {
      return $attempt;
    }

    if ($attempt['status'] !== 'active') {
      throw new \DomainException(
        'Payment reservation cannot be settled.'
      );
    }

    $now = $this->time->getCurrentTime();

    $this->database
      ->update(self::TABLE)
      ->fields([
        'status' => 'settled',
        'changed' => $now,
        'resolved' => $now,
      ])
      ->condition('id', $attemptId)
      ->condition('status', 'active')
      ->condition('mode', 'test')
      ->condition('payment_intent_id', $intentId)
      ->condition('active_order_id', $attempt['order_id'])
      ->execute();

    $stored = $this->load($attemptId);

    if (
      !$stored ||
      $stored['status'] !== 'settled' ||
      $stored['payment_intent_id'] !== $intentId ||
      (int) $stored['active_order_id'] !==
        (int) $attempt['order_id']
    ) {
      throw new \RuntimeException(
        'Payment settlement could not be verified.'
      );
    }

    return $stored;
  }

}
