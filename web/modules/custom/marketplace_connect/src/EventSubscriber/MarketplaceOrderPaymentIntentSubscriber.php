<?php

declare(strict_types=1);

namespace Drupal\marketplace_connect\EventSubscriber;

use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_order\Event\OrderEvent;
use Drupal\commerce_stripe\EventSubscriber\OrderPaymentIntentSubscriber;

/**
 * Protects marketplace-managed payment instructions during order saves.
 */
final class MarketplaceOrderPaymentIntentSubscriber extends OrderPaymentIntentSubscriber {

  public function onOrderPreSave(OrderEvent $event): void {
    $scope = \Drupal::service(
      'marketplace_connect.payment_scope'
    );

    $order = $event->getOrder();
    $original = $order->getOriginal();

    if (
      $original instanceof OrderInterface &&
      $order->bundle() === 'auction_order'
    ) {
      $attempt = \Drupal::service(
        'marketplace_connect.payment_attempt_manager'
      )->loadOutstanding((int) $order->id());

      if ($attempt && $attempt['status'] === 'canceled') {
        \Drupal::service(
          'marketplace_connect.order_financial_guard'
        )->assertCanceledDetachment(
          $original,
          $order,
          $attempt,
        );

        return;
      }

      if ($attempt && $attempt['status'] === 'settled') {
        \Drupal::service(
          'marketplace_connect.order_financial_guard'
        )->assertUnchanged($original, $order);

        if (
          $order->getData('stripe_intent') !==
            $attempt['payment_intent_id'] ||
          $order->getData(
            'marketplace_payment_fingerprint'
          ) !== $attempt['fingerprint'] ||
          $order->get('payment_gateway')->target_id !==
            $attempt['gateway_id']
        ) {
          throw new \DomainException(
            'Settled payment identity mismatch.'
          );
        }

        return;
      }

      if ($attempt) {
        \Drupal::service(
          'marketplace_connect.order_financial_guard'
        )->assertReservationUnchanged(
          $original,
          $order,
          $attempt,
        );

        if ($scope->isManaged($original)) {
          \Drupal::service(
            'marketplace_connect.order_financial_guard'
          )->assertUnchanged($original, $order);
        }

        return;
      }
    }

    // Check persisted ownership before trusting the modified order.
    if (
      $original instanceof OrderInterface &&
      $scope->isManaged($original)
    ) {
      \Drupal::service(
        'marketplace_connect.order_financial_guard'
      )->assertUnchanged($original, $order);

      return;
    }

    if ($scope->requiresProtection($order)) {
      return;
    }

    parent::onOrderPreSave($event);
  }

  public function onOrderUpdate(OrderEvent $event): void {
    $scope = \Drupal::service(
      'marketplace_connect.payment_scope'
    );

    $order = $event->getOrder();

    if (
      $order->bundle() === 'auction_order' &&
      \Drupal::service(
        'marketplace_connect.payment_attempt_manager'
      )->loadOutstanding((int) $order->id())
    ) {
      return;
    }

    if ($scope->requiresProtection($order)) {
      return;
    }

    parent::onOrderUpdate($event);
  }

}
