<?php

declare(strict_types=1);

namespace Drupal\marketplace_finance\Service;

use Drupal\marketplace_finance\ValueObject\PaymentAllocation;

/**
 * Allocates a payment using its locked commercial agreement.
 */
final class PaymentAllocationCalculator {

  public function calculate(
    array $agreement,
    int $shipping,
    int $tax,
    int $buyerTotal,
  ): PaymentAllocation {

    foreach ([
      'currency',
      'merchandise_amount',
      'commission_amount',
      'seller_proceeds',
    ] as $field) {
      if (!isset($agreement[$field])) {
        throw new \DomainException(
          'Incomplete financial agreement: ' . $field
        );
      }
    }

    foreach ([
      'merchandise_amount',
      'commission_amount',
      'seller_proceeds',
    ] as $field) {
      if (!preg_match('/^[0-9]+$/D', (string) $agreement[$field])) {
        throw new \DomainException(
          'Invalid monetary agreement field: ' . $field
        );
      }
    }

    $merchandise = (int) $agreement['merchandise_amount'];
    $commission = (int) $agreement['commission_amount'];
    $sellerMerchandise = (int) $agreement['seller_proceeds'];

    if ($merchandise !== $commission + $sellerMerchandise) {
      throw new \DomainException(
        'Locked financial agreement does not balance.'
      );
    }

    return new PaymentAllocation(
      currency: (string) $agreement['currency'],
      merchandise: $merchandise,
      shipping: $shipping,
      tax: $tax,
      commission: $commission,
      sellerProceeds: $sellerMerchandise + $shipping,
      buyerTotal: $buyerTotal,
    );
  }

}
