<?php

declare(strict_types=1);

namespace Drupal\marketplace_connect\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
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

}
