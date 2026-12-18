<?php

declare(strict_types=1);

namespace Drupal\marketplace_connect\Service;

use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\marketplace_connect\Enum\PaymentIntentAction;
use Drupal\marketplace_connect\ValueObject\PaymentRoutingPlan;

/**
 * Coordinates marketplace payment preparation and recovery.
 *
 * Does not confirm payments or expose payment client secrets.
 */
final class MarketplacePaymentCoordinator {

  public function __construct(
    private readonly ConfigFactoryInterface $configFactory,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly LockBackendInterface $lock,
    private readonly PaymentRoutingResolver $resolver,
    private readonly PaymentAttemptManager $attempts,
    private readonly PaymentAllocationFingerprint $fingerprint,
    private readonly PaymentAttemptExecutor $executor,
    private readonly PaymentIntentLifecycleService $lifecycle,
  ) {}

  /**
   * Retrieves or reserves a payment attempt for the latest order.
   */
  public function prepare(int $orderId): array {
    return $this->coordinate($orderId, FALSE);
  }

  /**
   * Creates and binds an unconfirmed marketplace payment.
   *
   * Does not expose client secrets or authorize buyer confirmation.
   */
  public function createPayment(int $orderId): array {
    if (\Drupal::database()->inTransaction()) {
      throw new \DomainException(
        'Remote payment creation requires a durable reservation.'
      );
    }

    return $this->coordinate($orderId, TRUE);
  }

  /**
   * Binds an independently identified intent without replaying creation.
   */
  public function recoverPreparing(int $orderId, string $intentId): array {
    if (!preg_match('/^pi_[a-zA-Z0-9]+$/D', $intentId) || \Drupal::database()->inTransaction()) {
      throw new \DomainException('Invalid recovery request.');
    }
    return $this->coordinate($orderId, FALSE, $intentId);
  }

  /**
   * Coordinates preparation and optional execution under shared locks.
   */
  private function coordinate(
    int $orderId,
    bool $execute,
    ?string $knownIntentId = NULL,
  ): array {
    $config = $this->configFactory
      ->get('marketplace_connect.settings');

    if (
      !$config->get('enabled') ||
      ($knownIntentId === NULL && !$config->get('payment_routing_enabled')) ||
      $config->get('mode') !== 'test'
    ) {
      throw new \DomainException(
        'Marketplace payment coordination is unavailable.'
      );
    }

    if ($orderId <= 0) {
      throw new \DomainException('Invalid order identity.');
    }

    $lockName = 'marketplace_connect.payment_order.' . $orderId;

    if (!$this->lock->acquire($lockName, 300.0)) {
      throw new \RuntimeException(
        'Another payment operation is underway.'
      );
    }

    $storage = NULL;
    $orderLocked = FALSE;

    try {
      $storage = $this->entityTypeManager
        ->getStorage('commerce_order');

      $order = $storage->loadForUpdate($orderId);
      $orderLocked = TRUE;

      if (!$order) {
        throw new \DomainException('Order does not exist.');
      }

      if ($this->attempts->hasSettledAttempt($orderId)) {
        throw new \DomainException(
          'Order already has a settled payment attempt.'
        );
      }

      $gatewayId = (string) $order
        ->get('payment_gateway')->target_id;

      if ($knownIntentId === NULL) {
        $plugin = $order->get('payment_gateway')->entity?->getPlugin();
        if (!$plugin instanceof \Drupal\marketplace_connect\Plugin\Commerce\PaymentGateway\MarketplaceStripeGateway ||
          !$plugin->isAvailableForCheckout()) {
          throw new \DomainException('Marketplace payment coordination is unavailable.');
        }
      }
      $existing = $this->attempts->loadOutstanding($orderId);
      $intentId = $order->getData('stripe_intent');
      if ($knownIntentId !== NULL && (($existing['status'] ?? NULL) !== 'preparing' ||
        $order->getData(MarketplacePaymentScope::MANAGED_KEY) !== NULL ||
        $order->getData(MarketplaceOrderFinancialGuard::FINGERPRINT_KEY) !== NULL)) {
        throw new \DomainException('Recovery requires an unattached preparing reservation.');
      }
      if ($knownIntentId === NULL) {
        \Drupal::moduleHandler()->invokeAll('marketplace_validate_payment_order', [$order]);
      }
      $plan = $this->resolver->resolve($order, $gatewayId, $knownIntentId !== NULL ? $existing : NULL);
      if ($existing) {
        $this->assertAttemptMatchesPlan($existing, $plan);

        if ($existing['status'] === 'preparing') {
          if (
            $intentId !== NULL ||
            $existing['payment_intent_id'] !== NULL
          ) {
            throw new \DomainException(
              'Preparing attempt has unexpected payment identity.'
            );
          }

          return ($execute || $knownIntentId !== NULL)
            ? $this->executeAndBind($order, $existing, $knownIntentId)
            : $existing;
        }

        if ($existing['status'] === 'active') {
          if (!$execute) {
            throw new \DomainException(
              'Active payment requires lifecycle inspection.'
            );
          }

          return $this->recoverActivePayment(
            $order,
            $plan,
            $existing,
          );
        }

        throw new \DomainException(
          'Outstanding payment has unsupported state.'
        );
      }

      if (
        $intentId !== NULL ||
        $order->getData(
          MarketplacePaymentScope::MANAGED_KEY
        ) === TRUE
      ) {
        throw new \DomainException(
          'Existing payment requires reconciliation.'
        );
      }

      $attempt = $this->attempts->reserve($plan);

      return $execute
        ? $this->executeAndBind($order, $attempt)
        : $attempt;
    }
    finally {
      try {
        if ($orderLocked) {
          $storage->releaseLock($orderId);
        }
      }
      finally {
        $this->lock->release($lockName);
      }
    }
  }

  /**
   * Executes and binds a reservation while order locks remain held.
   */
  private function executeAndBind(
    OrderInterface $order,
    array $attempt,
    ?string $knownIntentId = NULL,
  ): array {
    $attemptId = (int) $attempt['id'];

    $result = $this->executor->execute($attemptId, $knownIntentId);

    if (
      (int) $result['attempt_id'] !== $attemptId ||
      ($knownIntentId === NULL && $result['status'] !== 'requires_payment_method')
    ) {
      throw new \RuntimeException(
        'Unexpected payment execution result.'
      );
    }

    $bound = $this->attempts->bindVerifiedIntent(
      $attemptId,
      $result['intent_id'],
    );

    $this->attachPayment($order, $bound);

    return $bound;
  }

  /**
   * Recovers a reusable active payment without creating another.
   */
  private function recoverActivePayment(
    OrderInterface $order,
    PaymentRoutingPlan $plan,
    array $attempt,
  ): array {
    $intentId = $attempt['payment_intent_id'];

    if (
      !is_string($intentId) ||
      !preg_match('/^pi_[a-zA-Z0-9]+$/D', $intentId)
    ) {
      throw new \DomainException(
        'Invalid active payment identity.'
      );
    }

    $reference = $order->getData('stripe_intent');

    $managed = $order->getData(
      MarketplacePaymentScope::MANAGED_KEY,
    );

    $fingerprint = $order->getData(
      MarketplaceOrderFinancialGuard::FINGERPRINT_KEY,
    );

    $unattached =
      $reference === NULL &&
      $managed === NULL &&
      $fingerprint === NULL;

    if (!$unattached && (
      $reference !== $intentId ||
      $managed !== TRUE ||
      $fingerprint !== $attempt['fingerprint']
    )) {
      throw new \DomainException(
        'Active payment attachment is inconsistent.'
      );
    }

    // Inspect a copy before allowing any persisted attachment.
    $inspectionOrder = clone $order;
    $inspectionOrder->setData('stripe_intent', $intentId);

    $inspection = $this->lifecycle->inspect(
      $inspectionOrder,
      $plan,
      $attempt['creation_key'],
    );

    if (
      $inspection['action'] !==
        PaymentIntentAction::REUSE->value
    ) {
      throw new \DomainException(
        'Active payment requires resolution: ' .
          $inspection['action']
      );
    }

    if ($unattached) {
      $this->attachPayment($order, $attempt);
    }

    return $attempt;
  }

  /**
   * Persists the verified payment identity on the Commerce order.
   */
  private function attachPayment(
    OrderInterface $order,
    array $attempt,
  ): void {
    if (
      $attempt['status'] !== 'active' ||
      (int) $attempt['order_id'] !== (int) $order->id() ||
      !is_string($attempt['payment_intent_id']) ||
      !str_starts_with($attempt['payment_intent_id'], 'pi_')
    ) {
      throw new \DomainException(
        'Invalid payment attachment reservation.'
      );
    }

    $order->setData(
      'stripe_intent',
      $attempt['payment_intent_id'],
    );

    $order->setData(
      MarketplacePaymentScope::MANAGED_KEY,
      TRUE,
    );

    $order->setData(
      MarketplaceOrderFinancialGuard::FINGERPRINT_KEY,
      $attempt['fingerprint'],
    );

    $order->save();
  }

  /**
   * Ensures a persisted attempt still matches the current routing plan.
   */
  private function assertAttemptMatchesPlan(
    array $attempt,
    PaymentRoutingPlan $plan,
  ): void {
    $expected = [
      'order_id' => $plan->orderId,
      'active_order_id' => $plan->orderId,
      'agreement_id' => $plan->agreementId,
      'seller_id' => $plan->sellerId,
      'platform_account_id' => $plan->platformAccountId,
      'destination_account_id' => $plan->destinationAccountId,
      'gateway_id' => $plan->gatewayId,
      'mode' => $plan->mode,
      'currency' => $plan->allocation->currency,
      'buyer_total' => $plan->allocation->buyerTotal,
      'seller_proceeds' => $plan->allocation->sellerProceeds,
      'fingerprint' => $this->fingerprint->generate(
        $plan->allocation,
      ),
    ];

    foreach ($expected as $key => $value) {
      if (
        !isset($attempt[$key]) ||
        (string) $attempt[$key] !== (string) $value
      ) {
        throw new \DomainException(
          'Existing payment attempt differs from current order: '
          . $key
        );
      }
    }
  }

}
