<?php

declare(strict_types=1);

namespace Drupal\marketplace_connect\Plugin\Commerce\PaymentGateway;

use Drupal\commerce_payment\Entity\PaymentInterface;
use Drupal\commerce_payment\Exception\PaymentGatewayException;
use Drupal\commerce_stripe\Plugin\Commerce\PaymentGateway\Stripe;

final class GuardedStripe extends Stripe {

  public function createPayment(PaymentInterface $payment, $capture = TRUE): void {
    $scope = \Drupal::service('marketplace_connect.payment_scope');
    $order = $payment->getOrder();
    if ($scope->requiresProtection($order)) {
      $id = $order->getData('stripe_intent');
      if (!$scope->ownsNativeIntent($order, $this->parentEntity->id(), $id) ||
        $payment->getPaymentGatewayId() !== $this->parentEntity->id() ||
        !$payment->getAmount()->equals($order->getBalance())) {
        throw new PaymentGatewayException('Auction payments require the marketplace payment gateway.');
      }
      $intent = \Stripe\PaymentIntent::retrieve($id);
      $scope->assertNativeSettlement($order, $intent, $this->getMode());
      // Legacy Stripe's createPayment can confirm. Only hand it a final charge
      // or an existing authorization, neither can return to requires_confirmation.
      if ($intent->id !== $id || !in_array($intent->status, ['succeeded', 'requires_capture'], TRUE)) {
        throw new PaymentGatewayException('Existing auction payment has not been authorized.');
      }
    }
    parent::createPayment($payment, $capture);
  }

}
