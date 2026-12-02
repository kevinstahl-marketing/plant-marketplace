<?php

declare(strict_types=1);

namespace Drupal\marketplace_connect\Service;

use Drupal\marketplace_connect\ValueObject\PaymentRoutingPlan;

/**
 * Translates validated routing plans into Stripe intent attributes.
 *
 * Does not communicate with Stripe or execute payments.
 */
final class PaymentIntentAttributesBuilder {

  public function build(PaymentRoutingPlan $plan): array {
    $allocation = $plan->allocation;

    if ($plan->mode !== 'test') {
      throw new \DomainException(
        'Only test-mode payment routing is supported.'
      );
    }

    return [
      'amount' => $allocation->buyerTotal,
      'currency' => strtolower($allocation->currency),
      'transfer_data' => [
        'destination' => $plan->destinationAccountId,
        'amount' => $allocation->sellerProceeds,
      ],
      'metadata' => [
        'marketplace_order_id' => (string) $plan->orderId,
        'marketplace_agreement_id' => (string) $plan->agreementId,
        'marketplace_seller_id' => (string) $plan->sellerId,
        'marketplace_commission' => (string) $allocation->commission,
        'marketplace_shipping' => (string) $allocation->shipping,
        'marketplace_tax' => (string) $allocation->tax,
        'marketplace_seller_proceeds' => (string) $allocation->sellerProceeds,
      ],
    ];
  }

}
