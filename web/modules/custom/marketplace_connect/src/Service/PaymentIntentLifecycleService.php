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

}
