<?php

declare(strict_types=1);

namespace Drupal\marketplace_connect\Plugin\Commerce\PaymentGateway;

use Drupal\commerce_payment\Entity\PaymentInterface;
use Drupal\commerce_payment\Exception\PaymentGatewayException;
use Drupal\commerce_stripe\Plugin\Commerce\PaymentGateway\Stripe;

final class GuardedStripe extends Stripe {

  public function createPayment(PaymentInterface $payment, $capture = TRUE): void {
    if (\Drupal::service('marketplace_connect.payment_scope')->requiresProtection($payment->getOrder())) {
      throw new PaymentGatewayException('Auction payments require the marketplace payment gateway.');
    }
    parent::createPayment($payment, $capture);
  }

}
