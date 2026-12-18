<?php

declare(strict_types=1);

namespace Drupal\marketplace_connect\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\marketplace_connect\Enum\PaymentIntentAction;

/**
 * Cancels outdated marketplace payment intents in test mode.
 *
 * Does not remove order references or create replacement payments.
 */
final class PaymentIntentCancellationService {

  public function __construct(
    private readonly ConfigFactoryInterface $configFactory,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly LockBackendInterface $lock,
    private readonly StripeClientProvider $clientProvider,
    private readonly PaymentRoutingResolver $resolver,
    private readonly PaymentIntentLifecycleService $lifecycle,
    private readonly Connection $database,
    private readonly PaymentAttemptManager $attempts,
  ) {}

  public function cancelOutdated(
    int $orderId,
    string $expectedIntentId,
  ): array {
    $config = $this->configFactory
      ->get('marketplace_connect.settings');

    if (
      !$config->get('enabled') ||
      !$config->get('payment_routing_enabled') ||
      $config->get('mode') !== 'test'
    ) {
      throw new \DomainException(
        'Marketplace cancellation is unavailable.'
      );
    }

    if (
      $orderId <= 0 ||
      !str_starts_with($expectedIntentId, 'pi_')
    ) {
      throw new \DomainException(
        'Invalid cancellation request.'
      );
    }

    $lockName = 'marketplace_connect.payment_order.' . $orderId;

    if (!$this->lock->acquire($lockName, 300.0)) {
      throw new \RuntimeException(
        'Another payment operation is underway.'
      );
    }

    $storage = NULL;
    $orderLockAcquired = FALSE;

    try {
      $storage = $this->entityTypeManager
        ->getStorage('commerce_order');

      $order = $storage->loadForUpdate($orderId);
      $orderLockAcquired = TRUE;

      if (
        !$order ||
        $order->bundle() !== 'auction_order' ||
        $order->getState()->getId() !== 'draft'
      ) {
        throw new \DomainException(
          'Order is not eligible for cancellation.'
        );
      }

      if (
        $order->getData('stripe_intent') !== $expectedIntentId
      ) {
        throw new \DomainException(
          'Existing payment reference has changed.'
        );
      }

      $gatewayId = (string) $order
        ->get('payment_gateway')->target_id;

      $plan = $this->resolver->resolve($order, $gatewayId);

      $result = $this->lifecycle->inspect($order, $plan);

      if (
        $result['action'] ===
          PaymentIntentAction::REPLACE_CANCELED->value
      ) {
        return [
          'intent_id' => $expectedIntentId,
          'status' => 'canceled',
          'already_canceled' => TRUE,
        ];
      }

      if (
        $result['action'] !==
          PaymentIntentAction::CANCEL_AND_REPLACE->value
      ) {
        throw new \DomainException(
          'Payment is not eligible for automatic cancellation.'
        );
      }

      $client = $this->clientProvider->getClient();

      $canceled = $client->paymentIntents->cancel(
        $expectedIntentId,
        [],
        [
          'idempotency_key' =>
            'marketplace-cancel-' . $expectedIntentId,
        ],
      );

      if (
        $canceled->id !== $expectedIntentId ||
        $canceled->status !== 'canceled' ||
        $canceled->livemode !== FALSE
      ) {
        throw new \RuntimeException(
          'Stripe cancellation could not be verified.'
        );
      }

      return [
        'intent_id' => $expectedIntentId,
        'status' => 'canceled',
        'already_canceled' => FALSE,
      ];
    }
    finally {
      try {
        if ($orderLockAcquired) {
          $storage->releaseLock($orderId);
        }
      }
      finally {
        $this->lock->release($lockName);
      }
    }
  }


  /**
   * Cancels and resolves an outstanding marketplace payment.
   *
   * Remote cancellation precedes atomic local resolution.
   */
  public function cancelAndRelease(
    int $orderId,
    string $expectedIntentId,
    bool $alreadyCanceledOnly = FALSE,
  ): array {
    $config = $this->configFactory
      ->get('marketplace_connect.settings');

    if (
      !$config->get('enabled') ||
      $config->get('mode') !== 'test' ||
      $orderId <= 0 ||
      !preg_match('/^pi_[a-zA-Z0-9]+$/D', $expectedIntentId)
    ) {
      throw new \DomainException(
        'Invalid marketplace cancellation request.'
      );
    }

    if ($this->database->inTransaction()) {
      throw new \DomainException(
        'Remote cancellation requires an independent transaction.'
      );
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

      $attempt = $this->attempts->loadOutstanding($orderId);

      if (
        !$order ||
        $order->bundle() !== 'auction_order' ||
        $order->getState()->getId() !== 'draft' ||
        !$attempt ||
        $attempt['mode'] !== 'test' ||
        !in_array($attempt['status'], [
          'active',
          'canceled',
        ], TRUE) ||
        $attempt['payment_intent_id'] !== $expectedIntentId ||
        (!$alreadyCanceledOnly && $attempt['gateway_id'] !== $config->get('gateway_id')) ||
        $order->get('payment_gateway')->target_id !==
          $attempt['gateway_id']
      ) {
        throw new \DomainException(
          'Payment is not eligible for cancellation resolution.'
        );
      }

      $keys = [
        'stripe_intent',
        MarketplacePaymentScope::MANAGED_KEY,
        MarketplaceOrderFinancialGuard::FINGERPRINT_KEY,
      ];

      $detached =
        $order->getData($keys[0]) === NULL &&
        $order->getData($keys[1]) === NULL &&
        $order->getData($keys[2]) === NULL;

      if (!$detached && (
        $order->getData($keys[0]) !== $expectedIntentId ||
        $order->getData($keys[1]) !== TRUE ||
        $order->getData($keys[2]) !== $attempt['fingerprint']
      )) {
        throw new \DomainException(
          'Order payment attachment is inconsistent.'
        );
      }

      $client = $alreadyCanceledOnly
        ? $this->clientProvider->getSettlementClient($attempt['gateway_id'])
        : $this->clientProvider->getClient();

      $platform = $client->accounts->retrieve();

      if ($platform->id !== $attempt['platform_account_id']) {
        throw new \DomainException(
          'Cancellation platform account mismatch.'
        );
      }

      $verify = static function ($intent) use (
        $attempt,
        $expectedIntentId,
      ): void {
        if (
          $intent->id !== $expectedIntentId ||
          $intent->livemode !== FALSE ||
          (int) $intent->amount_received !== 0 ||
          $intent->metadata->marketplace_creation_key !==
            $attempt['creation_key'] ||
          (string) $intent->metadata->marketplace_order_id !==
            (string) $attempt['order_id'] ||
          (string) $intent->metadata->marketplace_agreement_id !==
            (string) $attempt['agreement_id'] ||
          (string) $intent->metadata->marketplace_seller_id !==
            (string) $attempt['seller_id']
        ) {
          throw new \DomainException(
            'Remote cancellation identity mismatch.'
          );
        }
      };

      $intent = $client->paymentIntents
        ->retrieve($expectedIntentId);

      $verify($intent);

      if ($intent->status !== 'canceled') {
        if ($alreadyCanceledOnly || !in_array($intent->status, [
          'requires_payment_method',
          'requires_confirmation',
        ], TRUE)) {
          throw new \DomainException(
            'Remote payment requires manual resolution.'
          );
        }

        $client->paymentIntents->cancel(
          $expectedIntentId,
          [],
          [
            'idempotency_key' =>
              'marketplace-cancel-' . $expectedIntentId,
          ],
        );
      }

      $intent = $client->paymentIntents
        ->retrieve($expectedIntentId);

      $verify($intent);

      if ($intent->status !== 'canceled') {
        throw new \RuntimeException(
          'Remote cancellation could not be verified.'
        );
      }

      $transaction = $this->database->startTransaction();

      try {
        $this->attempts->recordVerifiedCancellation(
          (int) $attempt['id'],
          $expectedIntentId,
        );

        if (!$detached) {
          foreach ($keys as $key) {
            $order->setData($key, NULL);
          }

          $order->save();
        }

        $result = $this->attempts->releaseCanceledReservation(
          (int) $attempt['id'],
          $order,
        );
        \Drupal::moduleHandler()->invokeAll('marketplace_payment_released', [$orderId, $expectedIntentId]);
      }
      catch (\Throwable $e) {
        $transaction->rollBack();
        $storage->resetCache([$orderId]);
        throw $e;
      }

      unset($transaction);

      return $result;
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

}
