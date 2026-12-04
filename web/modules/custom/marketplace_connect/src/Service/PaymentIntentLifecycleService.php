<?php

declare(strict_types=1);

namespace Drupal\marketplace_connect\Service;

use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\marketplace_connect\Enum\PaymentIntentAction;
use Drupal\marketplace_connect\ValueObject\PaymentRoutingPlan;

/**
 * Inspects existing Stripe payment intents without modifying them.
 */
final class PaymentIntentLifecycleService {

  public function __construct(
    private readonly StripeClientProvider $clientProvider,
    private readonly PaymentIntentAttributesBuilder $builder,
    private readonly PaymentIntentConsistencyChecker $checker,
    private readonly PaymentIntentLifecyclePolicy $policy,
  ) {}

  public function inspect(
    OrderInterface $order,
    PaymentRoutingPlan $plan,
    ?string $creationKey = NULL,
  ): array {
    if (
      $order->isNew() ||
      $order->bundle() !== 'auction_order' ||
      (int) $order->id() !== $plan->orderId ||
      $plan->mode !== 'test'
    ) {
      throw new \DomainException(
        'Invalid order or payment routing plan.'
      );
    }

    if (
      (string) $order->get('payment_gateway')->target_id
        !== $plan->gatewayId
    ) {
      throw new \DomainException('Payment gateway mismatch.');
    }

    $intentId = $order->getData('stripe_intent');

    if (
      !is_string($intentId) ||
      !str_starts_with($intentId, 'pi_')
    ) {
      throw new \DomainException(
        'Order has no valid existing PaymentIntent.'
      );
    }

    $client = $this->clientProvider->getClient();

    $platform = $client->accounts->retrieve();

    if ($platform->id !== $plan->platformAccountId) {
      throw new \DomainException(
        'Stripe platform account mismatch.'
      );
    }

    $intent = $client->paymentIntents->retrieve(
      $intentId,
      [],
    );

    $actual = $intent->toArray();

    if (
      $intent->id !== $intentId ||
      $intent->livemode !== FALSE ||
      ($actual['metadata']['marketplace_order_id'] ?? NULL)
        !== (string) $plan->orderId ||
      ($actual['metadata']['marketplace_agreement_id'] ?? NULL)
        !== (string) $plan->agreementId
    ) {
      throw new \DomainException(
        'Payment ownership could not be verified.'
      );
    }

    $expected = $this->builder->build($plan);

    if ($creationKey !== NULL) {
      if (
        ($actual['metadata']['marketplace_creation_key'] ?? NULL)
          !== $creationKey
      ) {
        throw new \DomainException(
          'Payment reservation identity mismatch.'
        );
      }

      $expected['metadata']['marketplace_creation_key'] =
        $creationKey;

      $expected['metadata']['order_id'] =
        (string) $plan->orderId;
    }


    $issues = $this->checker->discrepancies(
      $expected,
      $actual,
    );

    $action = $this->policy->decide(
      (string) $intent->status,
      $issues,
    );

    return [
      'intent_id' => $intentId,
      'status' => (string) $intent->status,
      'discrepancies' => $issues,
      'action' => $action->value,
    ];
  }


  /**
   * Verifies a successful payment against its durable reservation.
   *
   * Does not create payments or modify local or remote records.
   */
  public function verifySuccessfulPayment(
    OrderInterface $order,
    array $attempt,
  ): \Stripe\PaymentIntent {
    if (
      $order->isNew() ||
      $order->bundle() !== 'auction_order' ||
      (int) $order->id() !== (int) $attempt['order_id'] ||
      (int) $attempt['active_order_id'] !==
        (int) $attempt['order_id'] ||
      !in_array($attempt['status'], [
        'active',
        'settled',
      ], TRUE) ||
      $attempt['mode'] !== 'test' ||
      $order->get('payment_gateway')->target_id !==
        $attempt['gateway_id'] ||
      !is_string($attempt['payment_intent_id']) ||
      !preg_match(
        '/^pi_[a-zA-Z0-9]+$/D',
        $attempt['payment_intent_id'],
      )
    ) {
      throw new \DomainException(
        'Invalid successful payment reservation.'
      );
    }

    if (
      $order->getData('stripe_intent') !==
        $attempt['payment_intent_id'] ||
      $order->getData(
        MarketplacePaymentScope::MANAGED_KEY
      ) !== TRUE ||
      $order->getData(
        MarketplaceOrderFinancialGuard::FINGERPRINT_KEY
      ) !== $attempt['fingerprint']
    ) {
      throw new \DomainException(
        'Successful payment attachment mismatch.'
      );
    }

    $guard = \Drupal::service(
      'marketplace_connect.order_financial_guard'
    );

    if (!hash_equals(
      $attempt['fingerprint'],
      $guard->calculateFingerprint($order),
    )) {
      throw new \DomainException(
        'Successful payment financial terms mismatch.'
      );
    }

    $client = $this->clientProvider->getSettlementClient($attempt['gateway_id']);

    $platform = $client->accounts->retrieve();

    if ($platform->id !== $attempt['platform_account_id']) {
      throw new \DomainException(
        'Successful payment platform mismatch.'
      );
    }

    $intent = $client->paymentIntents->retrieve(
      $attempt['payment_intent_id'],
    );

    if (
      $intent->id !== $attempt['payment_intent_id'] ||
      $intent->livemode !== FALSE ||
      $intent->status !== 'succeeded' ||
      $intent->amount_received !==
        (int) $attempt['buyer_total'] ||
      $intent->currency !== strtolower($attempt['currency']) ||
      $intent->capture_method !== 'automatic' ||
      empty($intent->latest_charge) ||
      empty($intent->payment_method)
    ) {
      throw new \DomainException(
        'Payment has not been successfully completed.'
      );
    }

    $expected = json_decode(
      $attempt['request_json'],
      TRUE,
      512,
      JSON_THROW_ON_ERROR,
    );

    $issues = $this->checker->discrepancies(
      $expected,
      $intent->toArray(),
    );

    if ($issues !== []) {
      throw new \DomainException(
        'Successful payment instructions mismatch: ' .
        implode(', ', $issues)
      );
    }

    return $intent;
  }

}
