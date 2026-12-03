<?php

declare(strict_types=1);

namespace Drupal\marketplace_connect\Service;

use Drupal\marketplace_connect\Enum\PaymentIntentAction;

/**
 * Determines a conservative action for an existing payment intent.
 *
 * Does not execute Stripe operations or modify orders.
 */
final class PaymentIntentLifecyclePolicy {

  public function decide(
    string $status,
    array $discrepancies,
  ): PaymentIntentAction {
    $matches = $discrepancies === [];

    return match ($status) {
      'requires_payment_method',
      'requires_confirmation' => $matches
        ? PaymentIntentAction::REUSE
        : PaymentIntentAction::CANCEL_AND_REPLACE,

      'requires_action',
      'processing' => $matches
        ? PaymentIntentAction::WAIT
        : PaymentIntentAction::BLOCK,

      'requires_capture' => $matches
        ? PaymentIntentAction::RECONCILE_AUTHORIZATION
        : PaymentIntentAction::BLOCK,

      'succeeded' => $matches
        ? PaymentIntentAction::RECONCILE_PAYMENT
        : PaymentIntentAction::BLOCK,

      'canceled' => PaymentIntentAction::REPLACE_CANCELED,

      default => PaymentIntentAction::BLOCK,
    };
  }

}
