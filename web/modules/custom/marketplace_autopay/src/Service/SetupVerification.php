<?php

declare(strict_types=1);

namespace Drupal\marketplace_autopay\Service;

/**
 * Checks a Stripe-hosted setup against the enrollment started by this buyer.
 */
final class SetupVerification {

  public static function verify(array $record, array $session, array $intent, array $method, int $now): void {
    $customer = $record['customer_id'];
    $owner = (string) $record['uid'];
    if (($session['id'] ?? NULL) !== $record['session_id']
      || ($session['livemode'] ?? NULL) !== FALSE
      || ($session['mode'] ?? NULL) !== 'setup'
      || ($session['status'] ?? NULL) !== 'complete'
      || ($session['client_reference_id'] ?? NULL) !== $owner
      || ($session['customer'] ?? NULL) !== $customer
      || empty($intent['id']) || ($session['setup_intent'] ?? NULL) !== $intent['id']
      || ($intent['livemode'] ?? NULL) !== FALSE
      || ($intent['usage'] ?? NULL) !== 'off_session'
      || ($intent['status'] ?? NULL) !== 'succeeded'
      || ($intent['customer'] ?? NULL) !== $customer
      || ($intent['metadata']['marketplace_buyer_id'] ?? NULL) !== $owner
      || empty($record['site']) || ($intent['metadata']['marketplace_site'] ?? NULL) !== $record['site']
      || empty($method['id']) || ($intent['payment_method'] ?? NULL) !== $method['id']
      || (!empty($record['method_id']) && $record['method_id'] !== $method['id'])
      || (!empty($record['setup_intent_id']) && $record['setup_intent_id'] !== $intent['id'])
      || ($method['livemode'] ?? NULL) !== FALSE
      || ($method['customer'] ?? NULL) !== $customer
      || ($method['type'] ?? NULL) !== 'card') {
      throw new \DomainException('Card setup or buyer ownership could not be verified.');
    }
    $year = (int) ($method['card']['exp_year'] ?? 0);
    $month = (int) ($method['card']['exp_month'] ?? 0);
    if ($month < 1 || $month > 12 || $year * 100 + $month < (int) gmdate('Ym', $now)) {
      throw new \DomainException('The saved card is expired or unavailable.');
    }
  }

}
