<?php

declare(strict_types=1);

namespace Drupal\marketplace_connect\Plugin\Commerce\PaymentGateway;

use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_payment\Attribute\CommercePaymentGateway;
use Drupal\commerce_payment\Entity\PaymentInterface;
use Drupal\commerce_payment\Exception\PaymentGatewayException;
use Drupal\commerce_price\Price;
use Drupal\commerce_stripe\Plugin\Commerce\PaymentGateway\StripePaymentElement;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Stripe\Event;
use Stripe\PaymentIntent;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Provides dedicated Stripe payments for marketplace orders.
 */
#[CommercePaymentGateway(
  id: 'marketplace_stripe',
  label: new TranslatableMarkup('Marketplace Stripe'),
  display_label: new TranslatableMarkup('Credit card'),
  payment_method_types: ['stripe_default'],
  forms: [
    'offsite-payment' => 'Drupal\commerce_stripe\PluginForm\OffsiteRedirect\PaymentOffsiteForm',
  ],
  credit_card_types: [
    'amex',
    'dinersclub',
    'discover',
    'jcb',
    'maestro',
    'mastercard',
    'visa',
    'unionpay',
  ],
  requires_billing_information: FALSE,
)]
final class MarketplaceStripeGateway extends StripePaymentElement {

  public function createPaymentIntent(
    OrderInterface $order,
    $intent_attributes = [],
    ?PaymentInterface $payment = NULL,
  ): PaymentIntent {
    $settings = \Drupal::config(
      'marketplace_connect.settings'
    );

    if (
      !$settings->get('enabled') ||
      !$settings->get('payment_routing_enabled') ||
      $settings->get('mode') !== 'test' ||
      $this->getMode() !== 'test' ||
      !$this->parentEntity ||
      !$this->parentEntity->status() ||
      $this->parentEntity->id() !==
        $settings->get('gateway_id') ||
      $order->isNew() ||
      $order->bundle() !== 'auction_order' ||
      $order->get('payment_gateway')->target_id !==
        $this->parentEntity->id()
    ) {
      throw new PaymentGatewayException(
        'Marketplace payment creation is unavailable.'
      );
    }

    // Marketplace checkout currently supports buyer-initiated
    // payments only. Never accept arbitrary intent overrides.
    if (
      $intent_attributes !== [] ||
      $payment !== NULL ||
      !$order->get('payment_method')->isEmpty() ||
      $this->getCaptureMethod() !== 'automatic' ||
      $this->getPaymentMethodUsage() !== 'single_use' ||
      !empty($this->getExpressCheckout()['enable_on_cart'])
    ) {
      throw new PaymentGatewayException(
        'Unsupported marketplace payment request.'
      );
    }

    try {
      $attempt = \Drupal::service(
        'marketplace_connect.payment_coordinator'
      )->createPayment((int) $order->id());

      $client = \Drupal::service(
        'marketplace_connect.stripe_client'
      )->getClient();

      $intent = $client->paymentIntents->retrieve(
        $attempt['payment_intent_id'],
      );

      $expected = json_decode(
        $attempt['request_json'],
        TRUE,
        512,
        JSON_THROW_ON_ERROR,
      );

      $issues = \Drupal::service(
        'marketplace_connect.payment_intent_consistency_checker'
      )->discrepancies($expected, $intent->toArray());

      if (
        $intent->id !== $attempt['payment_intent_id'] ||
        $intent->livemode !== FALSE ||
        !in_array($intent->status, [
          'requires_payment_method',
          'requires_confirmation',
        ], TRUE) ||
        $issues !== []
      ) {
        throw new \DomainException(
          'Marketplace payment is not reusable.'
        );
      }

      // Synchronize the checkout's in-memory order with the
      // persisted attachment established by the coordinator.
      $order->setData('stripe_intent', $intent->id);

      $order->setData(
        'marketplace_payment_managed',
        TRUE,
      );

      $order->setData(
        'marketplace_payment_fingerprint',
        $attempt['fingerprint'],
      );

      return $intent;
    }
    catch (\Exception $e) {
      $this->logger->error(
        'Marketplace payment preparation failed for order @id (@type).',
        [
          '@id' => $order->id(),
          '@type' => get_class($e),
        ],
      );

      throw new PaymentGatewayException(
        'Marketplace payment could not be prepared.',
        0,
        $e,
      );
    }
  }

  public function createPayment(
    PaymentInterface $payment,
    $capture = TRUE,
  ): void {
    throw new PaymentGatewayException(
      'Marketplace payment completion is not enabled.'
    );
  }

  public function onReturn(
    OrderInterface $order,
    Request $request,
  ): void {
    throw new PaymentGatewayException(
      'Marketplace payment return is not enabled.'
    );
  }

  public function processWebHook(
    ?int $webhook_event_id,
    Event $webhook_event,
  ): ?Response {
    return new Response(
      'Marketplace webhook processing is not enabled.',
      503,
    );
  }

  public function capturePayment(
    PaymentInterface $payment,
    ?Price $amount = NULL,
  ): void {
    throw new PaymentGatewayException(
      'Marketplace manual capture is not supported.'
    );
  }

  public function voidPayment(
    PaymentInterface $payment,
  ): void {
    throw new PaymentGatewayException(
      'Marketplace payment void is not enabled.'
    );
  }

  public function refundPayment(
    PaymentInterface $payment,
    ?Price $amount = NULL,
  ): void {
    throw new PaymentGatewayException(
      'Marketplace refunds are not enabled.'
    );
  }

}
