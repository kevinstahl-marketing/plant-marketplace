<?php

declare(strict_types=1);

namespace Drupal\marketplace_connect\ValueObject;

use Drupal\marketplace_finance\ValueObject\PaymentAllocation;

/**
 * Represents a validated marketplace payment routing instruction.
 *
 * This object describes intended routing, not executed money movement.
 */
final readonly class PaymentRoutingPlan {

  public function __construct(
    public int $orderId,
    public int $agreementId,
    public int $sellerId,
    public string $platformAccountId,
    public string $destinationAccountId,
    public string $gatewayId,
    public string $mode,
    public PaymentAllocation $allocation,
  ) {
    if ($orderId < 1 || $agreementId < 1 || $sellerId < 1) {
      throw new \DomainException('Invalid routing identity.');
    }

    foreach ([$platformAccountId, $destinationAccountId] as $id) {
      if (!str_starts_with($id, 'acct_')) {
        throw new \DomainException('Invalid Stripe account identity.');
      }
    }

    if ($platformAccountId === $destinationAccountId) {
      throw new \DomainException(
        'Seller destination cannot be the platform account.'
      );
    }

    if ($gatewayId === '' || $mode !== 'test') {
      throw new \DomainException('Unsupported routing environment.');
    }

    if ($allocation->sellerProceeds <= 0) {
      throw new \DomainException('Invalid seller allocation.');
    }
  }

}
