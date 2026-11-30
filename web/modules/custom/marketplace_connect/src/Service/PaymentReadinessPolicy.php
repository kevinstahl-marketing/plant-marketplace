<?php

declare(strict_types=1);

namespace Drupal\marketplace_connect\Service;

/**
 * Determines whether a connected account can receive seller earnings.
 */
final class PaymentReadinessPolicy {

  /**
   * Evaluates an observed connected account.
   */
  public function isReady(?array $record): bool {
    return $record !== NULL
      && str_starts_with(
        (string) ($record['stripe_account_id'] ?? ''),
        'acct_',
      )
      && !empty($record['details_submitted'])
      && !empty($record['payouts_enabled'])
      && ($record['transfers_status'] ?? '') === 'active'
      && empty($record['disabled_reason']);
  }

  /**
   * Rejects commercial operations for unready payment accounts.
   */
  public function assertReady(?array $record): void {
    if (!$this->isReady($record)) {
      throw new \DomainException(
        'Complete your payment account setup and refresh your Stripe status before publishing an auction.'
      );
    }
  }

}
