<?php

declare(strict_types=1);

namespace Drupal\marketplace_connect\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_price\Calculator;
use Drupal\marketplace_connect\ValueObject\PaymentRoutingPlan;
use Drupal\marketplace_finance\Service\FinancialTransactionManager;
use Drupal\marketplace_finance\Service\OrderPaymentAllocationResolver;

/**
 * Resolves eligible auction orders into Stripe routing plans.
 */
final class PaymentRoutingResolver {

  public function __construct(
    private readonly ConfigFactoryInterface $configFactory,
    private readonly FinancialTransactionManager $transactions,
    private readonly OrderPaymentAllocationResolver $allocations,
    private readonly ConnectedAccountManager $accounts,
    private readonly PaymentReadinessPolicy $readiness,
  ) {}

  /**
   * Builds a routing plan without creating a payment or transfer.
   */
  public function resolve(
    OrderInterface $order,
    string $gatewayId,
    ?array $reservation = NULL,
  ): PaymentRoutingPlan {

    if ($order->isNew() || $order->bundle() !== 'auction_order') {
      throw new \DomainException('Unsupported marketplace order.');
    }

    if ($order->getState()->getId() !== 'draft') {
      throw new \DomainException(
        'Only draft auction orders qualify for payment routing.'
      );
    }

    $settings = $this->configFactory
      ->get('marketplace_connect.settings');

    if (!$settings->get('enabled')
      || $settings->get('mode') !== 'test') {
      throw new \DomainException(
        'Marketplace payment routing is unavailable.'
      );
    }

    if ($gatewayId === ''
      || $gatewayId !== ($reservation['gateway_id'] ?? $settings->get('gateway_id'))) {
      throw new \DomainException(
        'Payment gateway does not match marketplace configuration.'
      );
    }

    $total = $order->getTotalPrice();
    $balance = $order->getBalance();

    if (!$total || !$balance
      || $total->getCurrencyCode() !== 'USD'
      || $balance->getCurrencyCode() !== 'USD'
      || Calculator::compare($total->getNumber(), '0') <= 0
      || Calculator::compare(
        $total->getNumber(),
        $balance->getNumber(),
      ) !== 0) {
      throw new \DomainException(
        'Payment routing requires a fully unpaid USD order.'
      );
    }

    $agreement = $this->transactions->loadByOrder(
      (int) $order->id(),
    );

    if (!$agreement) {
      throw new \DomainException(
        'Order financial agreement is missing.'
      );
    }

    $allocation = $this->allocations->resolve($order);

    $sellerId = (int) $agreement['seller_id'];

    // Recovery verifies the original destination against Stripe. Current
    // onboarding readiness governs new payments, not historical allocation.
    if ($reservation !== NULL) {
      return new PaymentRoutingPlan((int) $order->id(), (int) $agreement['id'], $sellerId,
        $reservation['platform_account_id'], $reservation['destination_account_id'],
        $gatewayId, 'test', $allocation);
    }

    $record = $this->accounts->getAccountForSeller($sellerId);

    if (!$record || empty($record['stripe_account_id'])) {
      throw new \DomainException(
        'Seller payment account is unavailable.'
      );
    }

    // Refresh the account directly from Stripe before routing.
    $record = $this->accounts->synchronizeExistingAccount(
      (string) $record['stripe_account_id'],
    );

    if (!$this->readiness->isReady($record)) {
      throw new \DomainException(
        'Seller is not currently eligible to receive payments.'
      );
    }

    if ((int) $record['seller_id'] !== $sellerId
      || $record['mode'] !== 'test') {
      throw new \DomainException(
        'Connected account ownership or environment mismatch.'
      );
    }

    return new PaymentRoutingPlan(
      orderId: (int) $order->id(),
      agreementId: (int) $agreement['id'],
      sellerId: $sellerId,
      platformAccountId: (string) $record['platform_account_id'],
      destinationAccountId: (string) $record['stripe_account_id'],
      gatewayId: $gatewayId,
      mode: 'test',
      allocation: $allocation,
    );
  }

}
