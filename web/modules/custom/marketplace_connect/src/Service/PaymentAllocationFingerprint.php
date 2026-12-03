<?php

declare(strict_types=1);

namespace Drupal\marketplace_connect\Service;

use Drupal\marketplace_finance\ValueObject\PaymentAllocation;

/**
 * Produces a deterministic fingerprint of financial allocation terms.
 *
 * Does not authorize or execute payment operations.
 */
final class PaymentAllocationFingerprint {

  public function generate(PaymentAllocation $allocation): string {
    return hash('sha256', json_encode([
      'version' => 1,
      'currency' => $allocation->currency,
      'merchandise' => $allocation->merchandise,
      'shipping' => $allocation->shipping,
      'tax' => $allocation->tax,
      'commission' => $allocation->commission,
      'seller_proceeds' => $allocation->sellerProceeds,
      'buyer_total' => $allocation->buyerTotal,
    ], JSON_THROW_ON_ERROR));
  }

}
