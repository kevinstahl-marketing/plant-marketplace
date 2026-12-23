<?php

declare(strict_types=1);

namespace Drupal\marketplace_connect\Service;

use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_payment\Entity\PaymentInterface;

/**
 * Records independently verified marketplace payments in Commerce.
 */
final class MarketplacePaymentCompletion {

  public function complete(
    int $orderId,
    string $intentId,
    ?OrderInterface $lockedOrder = NULL,
  ): PaymentInterface {
    $settings = \Drupal::config(
      'marketplace_connect.settings'
    );

    if (
      !$settings->get('enabled') ||
      $settings->get('mode') !== 'test' ||
      $orderId <= 0 ||
      !preg_match('/^pi_[a-zA-Z0-9]+$/D', $intentId)
    ) {
      throw new \DomainException(
        'Invalid marketplace completion request.'
      );
    }

    $database = \Drupal::database();

    if ($database->inTransaction()) {
      throw new \DomainException(
        'Payment completion requires an independent transaction.'
      );
    }

    $lock = \Drupal::service('lock');

    $lockName =
      'marketplace_connect.payment_order.' . $orderId;

    if (!$lock->acquire($lockName, 300.0)) {
      throw new \RuntimeException(
        'Another marketplace payment operation is underway.'
      );
    }

    $entityManager = \Drupal::entityTypeManager();

    $orders = $entityManager->getStorage('commerce_order');

    $payments = $entityManager->getStorage(
      'commerce_payment'
    );

    $orderLocked = FALSE;

    try {
      // The native return controller owns the Commerce lock until redirect.
      $order = $lockedOrder ?? $orders->loadForUpdate($orderId);
      $orderLocked = $lockedOrder === NULL;

      if (!$order instanceof OrderInterface || (int) $order->id() !== $orderId) {
        throw new \DomainException('Order not found.');
      }

      $manager = \Drupal::service(
        'marketplace_connect.payment_attempt_manager'
      );

      $attempt = $manager->loadOutstanding($orderId);

      if (
        !$attempt ||
        $attempt['payment_intent_id'] !== $intentId ||
        !in_array($attempt['status'], [
          'active',
          'settled',
        ], TRUE)
      ) {
        throw new \DomainException(
          'Matching payment reservation not found.'
        );
      }

      $gateway = $order->get('payment_gateway')->entity;

      if (
        !$gateway ||
        $gateway->id() !== $attempt['gateway_id'] ||
        $gateway->getPluginId() !== 'marketplace_stripe' ||
        $gateway->getPlugin()->getMode() !== 'test'
      ) {
        throw new \DomainException(
          'Invalid marketplace payment gateway.'
        );
      }

      $verifiedOrder = $order;
      $restore = $attempt['status'] === 'active' && $order->getState()->getId() === 'draft' &&
        $order->getData('stripe_intent') === NULL &&
        $order->getData(MarketplacePaymentScope::MANAGED_KEY) === NULL &&
        $order->getData(MarketplaceOrderFinancialGuard::FINGERPRINT_KEY) === NULL;
      if ($restore) {
        // Binding can commit before the order save. Verify on a copy before
        // writing any attachment. Partial or conflicting markers fail closed.
        $verifiedOrder = clone $order;
        $verifiedOrder->setData('stripe_intent', $intentId)
          ->setData(MarketplacePaymentScope::MANAGED_KEY, TRUE)
          ->setData(MarketplaceOrderFinancialGuard::FINGERPRINT_KEY, $attempt['fingerprint']);
      }

      $intent = \Drupal::service(
        'marketplace_connect.payment_intent_lifecycle_service'
      )->verifySuccessfulPayment($verifiedOrder, $attempt);

      \Drupal::moduleHandler()->invokeAll('marketplace_verified_intent', [$order, $intent]);

      $client = \Drupal::service(
        'marketplace_connect.stripe_client'
      )->getSettlementClient($attempt['gateway_id']);

      $charge = $client->charges->retrieve(
        (string) $intent->latest_charge,
      );

      if (
        $charge->id !== $intent->latest_charge ||
        $charge->livemode !== FALSE ||
        $charge->payment_intent !== $intentId ||
        $charge->paid !== TRUE ||
        $charge->captured !== TRUE ||
        $charge->amount !== (int) $attempt['buyer_total'] ||
        $charge->amount_refunded !== 0 ||
        $charge->currency !==
          strtolower($attempt['currency']) ||
        $charge->disputed !== FALSE
      ) {
        throw new \DomainException(
          'Stripe charge cannot be accepted as settled.'
        );
      }

      $transaction = $database->startTransaction();

      try {
        // Remote verification can outlast a Drupal lock lease. Serialize the
        // final local decision on the durable reservation, then read payments.
        $status = $database->select('marketplace_connect_payment_attempt', 'a')
          ->fields('a', ['status'])
          ->condition('id', $attempt['id'])
          ->condition('active_order_id', $orderId)
          ->condition('payment_intent_id', $intentId)
          ->forUpdate()
          ->execute()->fetchField();
        if ($status !== $attempt['status'] ||
          $orders->loadUnchanged($orderId)?->getVersion() !== $order->getVersion()) {
          throw new \RuntimeException('Payment state changed during verification. Retry completion.');
        }
        $amount = $order->getTotalPrice();

        $existing = $payments->loadByProperties([
          'remote_id' => $intentId,
        ]);

        $orderPayments = $payments->loadMultipleByOrder(
          $order,
        );

        if (count($existing) > 1) {
          throw new \DomainException(
            'Duplicate Commerce payment records detected.'
          );
        }

        $payment = $existing ? reset($existing) : NULL;

        if ($payment) {
          if (
            count($orderPayments) !== 1 ||
            (int) $payment->getOrderId() !== $orderId ||
            $payment->getPaymentGateway()->id() !==
              $attempt['gateway_id'] ||
            $payment->getPaymentGatewayMode() !== 'test' ||
            $payment->getState()->getId() !== 'completed' ||
            !$payment->getAmount()->equals($amount) ||
            !$payment->getRefundedAmount()->isZero()
          ) {
            throw new \DomainException(
              'Existing Commerce payment is inconsistent.'
            );
          }
        }
        elseif (
          $orderPayments ||
          $attempt['status'] !== 'active' ||
          $order->getState()->getId() !== 'draft' ||
          !$order->getBalance()->equals($amount)
        ) {
          throw new \DomainException(
            'Order cannot accept a new completed payment.'
          );
        }

        if ($restore) {
          $order->setData('stripe_intent', $intentId)
            ->setData(MarketplacePaymentScope::MANAGED_KEY, TRUE)
            ->setData(MarketplaceOrderFinancialGuard::FINGERPRINT_KEY, $attempt['fingerprint'])
            ->save();
        }
        if (!$payment) {
          $payment = $payments->create([
            'state' => 'completed',
            'amount' => $amount,
            'payment_gateway' => $attempt['gateway_id'],
            'payment_gateway_mode' => 'test',
            'order_id' => $orderId,
            'remote_id' => $intentId,
            'remote_state' => 'succeeded',
          ]);

          $payment->save();
        }

        $manager->recordVerifiedSettlement(
          (int) $attempt['id'],
          $intentId,
        );

        if ($restore) {
          // Commerce may refresh the just-attached order during payment save.
          $order = $orders->loadUnchanged($orderId);
        }

        // Reuse Commerce's native paid-balance calculation.
        \Drupal::service(
          'commerce_payment.order_updater'
        )->updateOrder($order, TRUE);

        if (!$order->getBalance()->isZero()) {
          throw new \RuntimeException(
            'Order balance remains unpaid.'
          );
        }

        unset($transaction);

        return $payment;
      }
      catch (\Throwable $e) {
        $transaction->rollBack();

        $orders->resetCache([$orderId]);
        $payments->resetCache();

        throw $e;
      }
    }
    finally {
      try {
        if ($orderLocked) {
          $orders->releaseLock($orderId);
        }
      }
      finally {
        $lock->release($lockName);
      }
    }
  }

}
