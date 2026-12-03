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


  /**
   * Protects financial terms from the moment payment is reserved.
   */
  public function assertReservationUnchanged(
    OrderInterface $original,
    OrderInterface $current,
    array $attempt,
  ): void {
    if (
      $original->id() !== $current->id() ||
      $current->bundle() !== 'auction_order' ||
      (int) $current->id() !== (int) $attempt['order_id'] ||
      (int) $attempt['active_order_id'] !==
        (int) $attempt['order_id'] ||
      !in_array($attempt['status'], [
        'preparing',
        'active',
      ], TRUE)
    ) {
      throw new \DomainException(
        'Invalid protected payment reservation.'
      );
    }

    if (
      $current->get('payment_gateway')->target_id !==
        $attempt['gateway_id']
    ) {
      throw new \DomainException(
        'Reserved payment gateway cannot change.'
      );
    }

    if (
      $original->getCustomerId() !==
        $current->getCustomerId()
    ) {
      throw new \DomainException(
        'Reserved payment customer cannot change.'
      );
    }

    if (
      $original->getState()->getId() !==
        $current->getState()->getId()
    ) {
      throw new \DomainException(
        'Reserved order state cannot change.'
      );
    }

    $keys = [
      'stripe_intent',
      MarketplacePaymentScope::MANAGED_KEY,
      self::FINGERPRINT_KEY,
    ];

    $identityChanged = FALSE;

    foreach ($keys as $key) {
      if ($original->getData($key) !== $current->getData($key)) {
        $identityChanged = TRUE;
      }
    }

    if ($identityChanged) {
      $this->assertInitialAttachment(
        $original,
        $current,
        $attempt,
      );
    }

    if (!hash_equals(
      $attempt['fingerprint'],
      $this->calculateFingerprint($current),
    )) {
      throw new \DomainException(
        'Reserved financial terms cannot change.'
      );
    }
  }


  /**
   * Allows only the initial attachment of a bound payment reservation.
   */
  private function assertInitialAttachment(
    OrderInterface $original,
    OrderInterface $current,
    array $attempt,
  ): void {
    $intentId = $attempt['payment_intent_id'] ?? NULL;

    if (
      $attempt['status'] !== 'active' ||
      $attempt['mode'] !== 'test' ||
      !is_string($intentId) ||
      !preg_match('/^pi_[a-zA-Z0-9]+$/D', $intentId) ||
      $original->getState()->getId() !== 'draft' ||
      $original->getData('stripe_intent') !== NULL ||
      $original->getData(MarketplacePaymentScope::MANAGED_KEY) !== NULL ||
      $original->getData(self::FINGERPRINT_KEY) !== NULL ||
      $current->getData('stripe_intent') !== $intentId ||
      $current->getData(MarketplacePaymentScope::MANAGED_KEY) !== TRUE ||
      $current->getData(self::FINGERPRINT_KEY) !==
        $attempt['fingerprint']
    ) {
      throw new \DomainException(
        'Reserved payment identity cannot change.'
      );
    }
  }


  /**
   * Validates detachment of a recorded canceled payment.
   */
  public function assertCanceledDetachment(
    OrderInterface $original,
    OrderInterface $current,
    array $attempt,
  ): void {
    if (
      $attempt['status'] !== 'canceled' ||
      $attempt['mode'] !== 'test' ||
      empty($attempt['resolved']) ||
      $original->id() !== $current->id() ||
      $original->bundle() !== 'auction_order' ||
      $current->bundle() !== 'auction_order' ||
      (int) $current->id() !== (int) $attempt['order_id'] ||
      (int) $attempt['active_order_id'] !==
        (int) $attempt['order_id'] ||
      $original->getState()->getId() !== 'draft' ||
      $current->getState()->getId() !== 'draft'
    ) {
      throw new \DomainException(
        'Invalid canceled payment detachment.'
      );
    }

    if (
      $original->get('payment_gateway')->target_id !==
        $attempt['gateway_id'] ||
      $current->get('payment_gateway')->target_id !==
        $attempt['gateway_id'] ||
      $original->getCustomerId() !==
        $current->getCustomerId()
    ) {
      throw new \DomainException(
        'Canceled payment order identity changed.'
      );
    }

    if (
      $original->getData('stripe_intent') !==
        $attempt['payment_intent_id'] ||
      $original->getData(
        MarketplacePaymentScope::MANAGED_KEY
      ) !== TRUE ||
      $original->getData(self::FINGERPRINT_KEY) !==
        $attempt['fingerprint']
    ) {
      throw new \DomainException(
        'Canceled payment attachment does not match.'
      );
    }

    foreach ([
      'stripe_intent',
      MarketplacePaymentScope::MANAGED_KEY,
      self::FINGERPRINT_KEY,
    ] as $key) {
      if ($current->getData($key) !== NULL) {
        throw new \DomainException(
          'Canceled payment attachment must be fully cleared.'
        );
      }
    }

    if (
      !hash_equals(
        $attempt['fingerprint'],
        $this->calculateFingerprint($original),
      ) ||
      !hash_equals(
        $attempt['fingerprint'],
        $this->calculateFingerprint($current),
      )
    ) {
      throw new \DomainException(
        'Financial terms cannot change during detachment.'
      );
    }
  }

}
