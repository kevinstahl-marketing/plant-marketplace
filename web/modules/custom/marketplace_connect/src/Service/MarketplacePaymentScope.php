<?php

declare(strict_types=1);

namespace Drupal\marketplace_connect\Service;

use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_payment\Exception\PaymentGatewayException;
use Drupal\commerce_stripe\IntentHelper;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Stripe\PaymentIntent;

/**
 * Determines which orders require marketplace payment management.
 */
final class MarketplacePaymentScope {

  public const MANAGED_KEY = 'marketplace_payment_managed';

  public function __construct(
    private readonly EntityTypeManagerInterface $entities,
    private readonly PaymentAttemptManager $attempts,
  ) {}

  public function isManaged(OrderInterface $order): bool {
    return $order->getData(self::MANAGED_KEY) === TRUE;
  }

  public function requiresProtection(OrderInterface $order): bool {
    return $order->bundle() === 'auction_order' || $this->isManaged($order);
  }

  /**
   * Permits native settlement only for an already attached native intent.
   */
  public function ownsNativeIntent(OrderInterface $order, string $gatewayId, ?string $intentId): bool {
    if (!$intentId || !str_starts_with($intentId, 'pi_') || $order->isNew() ||
      $order->getData('stripe_intent') !== $intentId || $order->get('payment_gateway')->target_id !== $gatewayId) {
      return FALSE;
    }
    $stored = $this->entities->getStorage('commerce_order')->loadUnchanged($order->id());
    return $stored && $stored->bundle() === 'auction_order' && !$this->isManaged($stored)
      && $stored->get('payment_gateway')->target_id === $gatewayId
      && $stored->getData('stripe_intent') === $intentId
      && $stored->getState()->getId() === 'draft' && $stored->getBalance()?->isPositive()
      && $stored->getBalance()->equals($order->getBalance())
      && !$this->entities->getStorage('commerce_payment')->loadByRemoteId($intentId)
      && !$this->attempts->loadOutstanding((int) $order->id());
  }

  public function assertNativeSettlement(OrderInterface $order, PaymentIntent $intent, string $mode): void {
    $amount = IntentHelper::getPrice($intent);
    if ($mode !== 'test' || $intent->livemode !== FALSE ||
      (string) ($intent->metadata['order_id'] ?? '') !== (string) $order->id() ||
      isset($intent->metadata['marketplace_order_id']) ||
      !$amount || !$order->getBalance()?->equals($amount) ||
      !in_array($intent->status, ['succeeded', 'processing', 'requires_capture'], TRUE)) {
      throw new PaymentGatewayException('Existing auction payment is not ready for native settlement.');
    }
  }

}
