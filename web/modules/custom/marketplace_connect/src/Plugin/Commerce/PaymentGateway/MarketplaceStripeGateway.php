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
use Drupal\commerce\Response\NeedsRedirectException;
use Drupal\Core\Url;
use Stripe\Webhook;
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

  private ?PaymentIntent $reviewIntent = NULL;

  public function prepareReview(OrderInterface $order): void {
    $this->reviewIntent = $this->createPaymentIntent($order);
  }

  public function getIntent(?string $intent_id): PaymentIntent|\Stripe\SetupIntent|null {
    // Give the native review renderer the exact verified Stripe response.
    if ($this->reviewIntent && $this->reviewIntent->id === $intent_id) {
      $intent = $this->reviewIntent;
      $this->reviewIntent = NULL;
      return $intent;
    }
    throw new PaymentGatewayException('Marketplace intent requires order verification.');
  }

  public function isAvailableForCheckout(): bool {
    $settings = \Drupal::config('marketplace_connect.settings');
    return $settings->get('enabled') && $settings->get('payment_routing_enabled') &&
      $settings->get('mode') === 'test' && $this->getMode() === 'test' &&
      $this->parentEntity->status() && $this->parentEntity->id() === $settings->get('gateway_id') &&
      str_starts_with($this->getPublishableKey(), 'pk_test_') &&
      preg_match('/^(?:sk|rk)_test_/', $this->getSecretKey()) &&
      $this->getWebhookSigningSecret() !== '' && $this->getCaptureMethod() === 'automatic'
      && $this->getPaymentMethodUsage() === 'single_use' && empty($this->getExpressCheckout()['enable_on_cart']);
  }

  public function createPaymentIntent(
    OrderInterface $order,
    $intent_attributes = [],
    ?PaymentInterface $payment = NULL,
  ): PaymentIntent {
    if (
      !$this->isAvailableForCheckout() ||
      $order->isNew() ||
      $order->bundle() !== 'auction_order' ||
      $order->get('payment_gateway')->target_id !==
        $this->parentEntity->id()
    ) {
      throw new PaymentGatewayException(
        'Marketplace payment creation is unavailable.'
      );
    }

    // This entry point is exclusively for buyer-initiated checkout.
    if (
      $intent_attributes !== [] ||
      $payment !== NULL ||
      !$order->get('payment_method')->isEmpty()
    ) {
      throw new PaymentGatewayException(
        'Unsupported marketplace payment request.'
      );
    }

    try {
      \Drupal::moduleHandler()->invokeAll('marketplace_manual_payment_start', [(int) $order->id()]);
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
      'Marketplace payments must be verified through checkout completion.'
    );
  }

  public function onReturn(
    OrderInterface $order,
    Request $request,
  ): void {
    $intentId = $request->query->getString('payment_intent');
    $step = $this->finishCheckout($order, $intentId);
    throw new NeedsRedirectException(Url::fromRoute('commerce_checkout.form', [
      'commerce_order' => $order->id(),
      'step' => $step,
    ])->toString());
  }

  /**
   * Completes checkout while the caller owns the Commerce order lock.
   */
  private function finishCheckout(OrderInterface $order, string $intentId): string {
    \Drupal::service('marketplace_connect.payment_completion')
      ->complete((int) $order->id(), $intentId, $order);

    // A previous worker may have recorded the payment and then stopped
    // before advancing checkout. Re-read under a row lock before placement.
    $db = \Drupal::database();
    // Commerce releases its update lock when saving the paid balance. Acquire
    // it again before taking the SQL row lock, following the return route's
    // lock order even if the notification is now completing checkout.
    $orders = $this->entityTypeManager->getStorage('commerce_order');
    $orders->loadForUpdate((int) $order->id());
    try {
      $tx = $db->startTransaction();
      $db->select('commerce_order', 'o')->fields('o', ['order_id'])
        ->condition('order_id', $order->id())->forUpdate()->execute()->fetchField();
      $fresh = $orders->loadUnchanged($order->id());
      if (!$fresh || !$fresh->isPaid()) {
        throw new PaymentGatewayException('Settled checkout requires a fully paid order.');
      }
      $inCheckout = $fresh->getState()->getId() === 'draft' ||
        in_array($fresh->get('checkout_step')->value, ['review', 'payment'], TRUE);
      $step = $inCheckout ? $this->placeOrder($fresh) : 'complete';
      if ($step === 'complete' && $fresh->getState()->getId() !== 'draft') {
        \Drupal::moduleHandler()->invokeAll('marketplace_checkout_completed', [(int) $fresh->id(), $intentId]);
      }
      return $step;
    }
    catch (\Throwable $e) {
      if (isset($tx)) {
        $tx->rollBack();
      }
      throw $e;
    }
    finally {
      unset($tx);
      $orders->releaseLock((int) $order->id());
    }
  }

  /**
   * Re-loads the order under the same lock used by Commerce's return route.
   */
  public function completeOwnedIntent(int $orderId, string $intentId): ?string {
    $orders = $this->entityTypeManager->getStorage('commerce_order');
    $order = $orders->loadForUpdate($orderId);
    try {
      if (!$order || $order->get('payment_gateway')->target_id !== $this->parentEntity->id()) {
        return NULL;
      }
      return $this->finishCheckout($order, $intentId);
    }
    finally {
      $orders->releaseLock($orderId);
    }
  }

  public function onNotify(Request $request): ?Response {
    // Stripe retries non-2xx responses. Deduplicate at verified settlement,
    // so an earlier delivery to another gateway cannot consume this event.
    $secret = $this->getWebhookSigningSecret();
    if (!$secret) {
      return new Response('', 503);
    }
    try {
      $event = Webhook::constructEvent($request->getContent(),
        $request->headers->get('Stripe-Signature', ''), $secret);
    }
    catch (\UnexpectedValueException | \Stripe\Exception\SignatureVerificationException $e) {
      return new Response('', 400);
    }
    return $this->processWebHook(NULL, $event);
  }

  public function processWebHook(?int $webhook_event_id, Event $webhook_event): ?Response {
    $intent = $webhook_event->data->object;
    $orderId = $intent->metadata['marketplace_order_id'] ?? NULL;
    if ($webhook_event->type !== Event::PAYMENT_INTENT_SUCCEEDED ||
      $webhook_event->livemode !== FALSE || !is_string($orderId) || !ctype_digit($orderId) ||
      $this->getMode() !== 'test') {
      return new Response('', 200);
    }

    try {
      $attempt = \Drupal::service('marketplace_connect.payment_attempt_manager')->loadOutstanding((int) $orderId);
      // Multiple platforms can deliver to the same listener. The order ID
      // alone cannot attribute a different intent to our bound reservation.
      if (!empty($attempt['payment_intent_id']) && $attempt['payment_intent_id'] !== $intent->id &&
        ($intent->metadata['marketplace_creation_key'] ?? NULL) !== $attempt['creation_key']) {
        return new Response('', 200);
      }
      $this->completeOwnedIntent((int) $orderId, $intent->id);
    }
    catch (\Exception $e) {
      $this->logger->warning('Marketplace webhook pending for order @order (@type).', [
        '@order' => $orderId, '@type' => get_class($e),
      ]);
      return new Response('', 503);
    }
    return new Response('', 200);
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

  public function canRefundPayment(PaymentInterface $payment): bool {
    return FALSE;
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
