<?php

declare(strict_types=1);

namespace Drupal\marketplace_connect\Service;

/**
 * Compares existing Stripe instructions with validated routing attributes.
 *
 * Does not modify or confirm payments.
 */
final class PaymentIntentConsistencyChecker {

  public function discrepancies(
    array $expected,
    array $actual,
  ): array {
    $issues = [];

    foreach (['amount', 'currency'] as $key) {
      if (($expected[$key] ?? NULL) !== ($actual[$key] ?? NULL)) {
        $issues[] = $key . ' mismatch';
      }
    }

    foreach (['destination', 'amount'] as $key) {
      if (
        ($expected['transfer_data'][$key] ?? NULL) !==
        ($actual['transfer_data'][$key] ?? NULL)
      ) {
        $issues[] = 'transfer_data.' . $key . ' mismatch';
      }
    }

    foreach ($expected['metadata'] ?? [] as $key => $value) {
      if (($actual['metadata'][$key] ?? NULL) !== $value) {
        $issues[] = 'metadata.' . $key . ' mismatch';
      }
    }

    foreach (['application_fee_amount', 'on_behalf_of'] as $key) {
      if (($actual[$key] ?? NULL) !== NULL) {
        $issues[] = 'Unexpected ' . $key;
      }
    }

    return $issues;
  }

}
