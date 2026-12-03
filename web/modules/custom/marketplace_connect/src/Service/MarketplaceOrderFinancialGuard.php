<?php

declare(strict_types=1);

namespace Drupal\marketplace_connect\Service;

use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\marketplace_finance\Service\OrderPaymentAllocationResolver;

/**
 * Protects financial terms associated with an existing marketplace payment.
 */
final class MarketplaceOrderFinancialGuard {

  public const FINGERPRINT_KEY = 'marketplace_payment_fingerprint';

  public function __construct(
    private readonly OrderPaymentAllocationResolver $resolver,
    private readonly PaymentAllocationFingerprint $fingerprint,
  ) {}

  public function calculateFingerprint(OrderInterface $order): string {
    return $this->fingerprint->generate(
      $this->resolver->resolve($order),
    );
  }

  public function assertUnchanged(
    OrderInterface $original,
    OrderInterface $current,
  ): void {
    if (
      $original->id() !== $current->id() ||
      $original->bundle() !== 'auction_order' ||
      $current->bundle() !== 'auction_order'
    ) {
      throw new \DomainException('Invalid marketplace order identity.');
    }

    if ($original->getData(
      MarketplacePaymentScope::MANAGED_KEY
    ) !== TRUE) {
      throw new \DomainException('Original payment is not managed.');
    }

    if ($current->getData(
      MarketplacePaymentScope::MANAGED_KEY
    ) !== TRUE) {
      throw new \DomainException('Payment ownership marker changed.');
    }

    $intentId = $original->getData('stripe_intent');

    if (
      !is_string($intentId) ||
      !str_starts_with($intentId, 'pi_') ||
      $current->getData('stripe_intent') !== $intentId
    ) {
      throw new \DomainException('Payment reference changed.');
    }

    if (
      $original->get('payment_gateway')->target_id !==
      $current->get('payment_gateway')->target_id
    ) {
      throw new \DomainException('Payment gateway changed.');
    }

    if (
      $original->getCustomerId() !==
      $current->getCustomerId()
    ) {
      throw new \DomainException('Payment customer changed.');
    }

    $expected = $original->getData(self::FINGERPRINT_KEY);

    if (
      !is_string($expected) ||
      !preg_match('/^[a-f0-9]{64}$/D', $expected) ||
      $current->getData(self::FINGERPRINT_KEY) !== $expected
    ) {
      throw new \DomainException('Payment fingerprint is invalid or changed.');
    }

    if (!hash_equals(
      $expected,
      $this->calculateFingerprint($current),
    )) {
      throw new \DomainException(
        'Financial terms cannot change while a marketplace payment exists.'
      );
    }
  }

}
