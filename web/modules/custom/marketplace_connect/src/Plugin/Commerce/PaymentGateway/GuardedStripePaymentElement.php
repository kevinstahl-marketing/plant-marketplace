<?php

declare(strict_types=1);

namespace Drupal\marketplace_connect\Plugin\Commerce\PaymentGateway;

use Drupal\commerce_payment\Entity\PaymentInterface;
use Drupal\commerce_payment\Exception\PaymentGatewayException;
use Drupal\commerce_stripe\Plugin\Commerce\PaymentGateway\StripePaymentElement;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_stripe\WebhookEventState;
use Stripe\Event;
use Stripe\PaymentIntent;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class GuardedStripePaymentElement extends StripePaymentElement {

  public function createPayment(PaymentInterface $payment, $capture = TRUE): void {
    if (\Drupal::service('marketplace_connect.payment_scope')->requiresProtection($payment->getOrder())) {
      throw new PaymentGatewayException('Auction payments require the marketplace payment gateway.');
    }
    parent::createPayment($payment, $capture);
  }

  public function onReturn(OrderInterface $order, Request $request): void {
    if (\Drupal::service('marketplace_connect.payment_scope')->requiresProtection($order)) {
      throw new PaymentGatewayException('Auction payments require the marketplace payment gateway.');
    }
    parent::onReturn($order, $request);
  }

  protected function handlePaymentIntent(OrderInterface $order, PaymentIntent $payment_intent): void {
    // Native webhooks reload the order under lock before invoking this method.
    if ($order->get('payment_gateway')->target_id !== $this->parentEntity->id() ||
      \Drupal::service('marketplace_connect.payment_scope')->requiresProtection($order)) {
      throw new PaymentGatewayException('The order requires a different payment gateway.');
    }
    parent::handlePaymentIntent($order, $payment_intent);
  }

  public function processWebHook(?int $webhook_event_id, Event $webhook_event): ?Response {
    $object = $webhook_event->data->object;
    if (isset($object->metadata['marketplace_order_id'])) {
      return $this->skipEvent($webhook_event_id);
    }
    $intentId = $webhook_event->type === Event::CHARGE_REFUNDED ? $object->payment_intent : $object->id;
    if ($intentId && in_array($webhook_event->type, [
      Event::CHARGE_REFUNDED, Event::PAYMENT_INTENT_SUCCEEDED,
      Event::PAYMENT_INTENT_PAYMENT_FAILED, Event::PAYMENT_INTENT_CANCELED,
    ], TRUE)) {
      $payment = $this->entityTypeManager->getStorage('commerce_payment')->loadByRemoteId($intentId);
      if ($payment) {
        return $payment->getPaymentGatewayId() === $this->parentEntity->id()
          ? parent::processWebHook($webhook_event_id, $webhook_event)
          : $this->skipEvent($webhook_event_id);
      }
    }
    if ($webhook_event->type === Event::PAYMENT_INTENT_SUCCEEDED) {
      $orderId = $object->metadata['order_id'] ?? NULL;
      $order = $orderId ? $this->entityTypeManager->getStorage('commerce_order')->load($orderId) : NULL;
      if ($order && ($order->get('payment_gateway')->target_id !== $this->parentEntity->id() ||
        \Drupal::service('marketplace_connect.payment_scope')->requiresProtection($order))) {
        return $this->skipEvent($webhook_event_id);
      }
    }
    return parent::processWebHook($webhook_event_id, $webhook_event);
  }
  private function skipEvent(?int $eventId): Response {
    $this->updateWebhookEventStatus($eventId, (string) WebhookEventState::Skipped->value,
      'Event belongs to a different payment gateway.');
    return new Response('', 200);
  }

}
