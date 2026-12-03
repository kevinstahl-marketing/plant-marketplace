<?php

declare(strict_types=1);

namespace Drupal\marketplace_connect\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Lock\LockBackendInterface;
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
  ) {}

  /**
   * Retrieves or reserves a payment attempt for the latest order.
   */
  public function prepare(int $orderId): array {
    $config = $this->configFactory
      ->get('marketplace_connect.settings');

    if (
      !$config->get('enabled') ||
      !$config->get('payment_routing_enabled') ||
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

      $plan = $this->resolver->resolve(
        $order,
        $gatewayId,
      );

      $existing = $this->attempts->loadOutstanding(
        $orderId,
      );

      $intentId = $order->getData('stripe_intent');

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

          return $existing;
        }

        if ($existing['status'] === 'active') {
          throw new \DomainException(
            'Active payment requires lifecycle inspection.'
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

      return $this->attempts->reserve($plan);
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
