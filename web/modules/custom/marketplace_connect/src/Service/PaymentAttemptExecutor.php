<?php

declare(strict_types=1);

namespace Drupal\marketplace_connect\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;

/**
 * Executes persisted marketplace payment creation requests.
 *
 * Does not expose client secrets, confirm payments, or release reservations.
 */
final class PaymentAttemptExecutor {

  private const MAX_ATTEMPT_AGE = 3600;

  public function __construct(
    private readonly ConfigFactoryInterface $configFactory,
    private readonly TimeInterface $time,
    private readonly PaymentAttemptManager $attempts,
    private readonly StripeClientProvider $clientProvider,
    private readonly PaymentIntentConsistencyChecker $checker,
  ) {}

  public function execute(int $attemptId): array {
    $config = $this->configFactory
      ->get('marketplace_connect.settings');

    if (
      !$config->get('enabled') ||
      !$config->get('payment_routing_enabled') ||
      $config->get('mode') !== 'test'
    ) {
      throw new \DomainException(
        'Marketplace payment execution is unavailable.'
      );
    }

    $attempt = $this->attempts->load($attemptId);

    if (
      !$attempt ||
      $attempt['status'] !== 'preparing' ||
      $attempt['mode'] !== 'test' ||
      $attempt['payment_intent_id'] !== NULL ||
      (int) $attempt['active_order_id'] !==
        (int) $attempt['order_id']
    ) {
      throw new \DomainException(
        'Payment attempt is not eligible for execution.'
      );
    }

    if ($attempt['gateway_id'] !== $config->get('gateway_id')) {
      throw new \DomainException('Payment gateway mismatch.');
    }

    $age = $this->time->getCurrentTime()
      - (int) $attempt['created'];

    if ($age < 0 || $age >= self::MAX_ATTEMPT_AGE) {
      throw new \DomainException(
        'Payment attempt requires manual recovery.'
      );
    }

    $request = json_decode(
      $attempt['request_json'],
      TRUE,
      512,
      JSON_THROW_ON_ERROR,
    );

    if (
      ($request['confirm'] ?? NULL) !== FALSE ||
      ($request['payment_method_types'] ?? NULL) !== ['card'] ||
      ($request['capture_method'] ?? NULL) !== 'automatic' ||
      isset($request['payment_method']) ||
      !empty($request['off_session'])
    ) {
      throw new \DomainException('Unsafe payment request.');
    }

    if (
      ($request['amount'] ?? NULL) !==
        (int) $attempt['buyer_total'] ||
      ($request['currency'] ?? NULL) !==
        strtolower($attempt['currency']) ||
      ($request['transfer_data']['amount'] ?? NULL) !==
        (int) $attempt['seller_proceeds'] ||
      ($request['transfer_data']['destination'] ?? NULL) !==
        $attempt['destination_account_id'] ||
      ($request['metadata']['marketplace_creation_key'] ?? NULL) !==
        $attempt['creation_key']
    ) {
      throw new \DomainException(
        'Persisted payment instructions do not match reservation.'
      );
    }

    $client = $this->clientProvider->getClient();

    $account = $client->accounts->retrieve();

    if ($account->id !== $attempt['platform_account_id']) {
      throw new \DomainException('Stripe platform mismatch.');
    }

    $intent = $client->paymentIntents->create(
      $request,
      ['idempotency_key' => $attempt['creation_key']],
    );

    // Retrieve current state rather than trusting a cached create response.
    $intent = $client->paymentIntents->retrieve($intent->id);

    if (
      $intent->livemode !== FALSE ||
      $intent->status !== 'requires_payment_method'
    ) {
      throw new \RuntimeException(
        'Unexpected payment state. Manual inspection required.'
      );
    }

    $discrepancies = $this->checker->discrepancies(
      $request,
      $intent->toArray(),
    );

    if ($discrepancies) {
      throw new \RuntimeException(
        'Created payment failed consistency verification.'
      );
    }

    return [
      'attempt_id' => $attemptId,
      'intent_id' => $intent->id,
      'status' => $intent->status,
      'amount' => $intent->amount,
      'currency' => $intent->currency,
    ];
  }

}
