<?php

declare(strict_types=1);

namespace Drupal\marketplace_finance\ValueObject;

/**
 * Represents an immutable allocation of a marketplace payment.
 *
 * All monetary amounts are expressed in integer minor units.
 */
final readonly class PaymentAllocation {

  public function __construct(
    public string $currency,
    public int $merchandise,
    public int $shipping,
    public int $tax,
    public int $commission,
    public int $sellerProceeds,
    public int $buyerTotal,
  ) {
    if ($currency !== 'USD') {
      throw new \DomainException('Unsupported allocation currency.');
    }

    foreach ([
      $merchandise,
      $shipping,
      $tax,
      $commission,
      $sellerProceeds,
      $buyerTotal,
    ] as $amount) {
      if ($amount < 0) {
        throw new \DomainException('Negative allocation amount.');
      }
    }

    if ($merchandise <= 0 || $commission > $merchandise) {
      throw new \DomainException('Invalid merchandise or commission.');
    }

    if ($buyerTotal !== $merchandise + $shipping + $tax) {
      throw new \DomainException('Buyer total does not balance.');
    }

    if ($sellerProceeds !== $merchandise - $commission + $shipping) {
      throw new \DomainException('Seller proceeds do not balance.');
    }

    if ($buyerTotal !== $sellerProceeds + $commission + $tax) {
      throw new \DomainException('Payment allocation does not balance.');
    }
  }

  public function platformRetained(): int {
    return $this->commission + $this->tax;
  }

}
