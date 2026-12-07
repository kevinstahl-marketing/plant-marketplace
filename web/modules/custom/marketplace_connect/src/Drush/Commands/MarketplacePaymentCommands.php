<?php

declare(strict_types=1);

namespace Drupal\marketplace_connect\Drush\Commands;

use Consolidation\OutputFormatters\StructuredData\PropertyList;
use Drush\Attributes as CLI;
use Drush\Commands\DrushCommands;

/**
 * Operator diagnostics for a single auction checkout.
 */
final class MarketplacePaymentCommands extends DrushCommands {

  /**
   * Inspect local settlement and reconciliation without contacting Stripe.
   */
  #[CLI\Command(name: 'marketplace:payment-status')]
  #[CLI\Argument(name: 'orderId', description: 'Numeric auction order ID.')]
  public function status(int $orderId): PropertyList {
    $db = \Drupal::database();
    $order = $db->select('commerce_order', 'o')->fields('o', ['order_id', 'state'])
      ->condition('order_id', $orderId)->condition('type', 'auction_order')->execute()->fetchAssoc();
    if (!$order) {
      throw new \DomainException('Auction order not found.');
    }
    $attempt = \Drupal::service('marketplace_connect.payment_attempt_manager')->loadOutstanding($orderId);
    $payments = $db->select('commerce_payment', 'p')->fields('p', ['payment_id'])
      ->condition('order_id', $orderId)->execute()->fetchCol();
    $latest = count($payments) === 1
      ? \Drupal::service('marketplace_finance.stripe_reconciliation')->latest((int) reset($payments)) : NULL;
    return new PropertyList($order + [
      'reservation' => $attempt['id'] ?? NULL, 'reservation_state' => $attempt['status'] ?? NULL,
      'gateway' => $attempt['gateway_id'] ?? NULL, 'buyer_cents' => $attempt['buyer_total'] ?? NULL,
      'seller_cents' => $attempt['seller_proceeds'] ?? NULL, 'payment_count' => count($payments),
      'payment_ids' => implode(', ', $payments), 'reconciliation' => $latest['reconciliation_status'] ?? NULL,
      'fee_cents' => $latest['stripe_fee'] ?? NULL, 'observed_transfer_cents' => $latest['transfer_amount'] ?? NULL,
    ]);
  }

  /**
   * Recover a known test intent. All Stripe requests are reads.
   */
  #[CLI\Command(name: 'marketplace:recover-payment')]
  #[CLI\Argument(name: 'orderId', description: 'Numeric auction order ID.')]
  #[CLI\Argument(name: 'intentId', description: 'Independently identified test PaymentIntent ID.')]
  public function recover(int $orderId, string $intentId): string {
    $actor = \Drupal::currentUser()->getAccount();
    $uid = function_exists('posix_geteuid') ? posix_geteuid() : NULL;
    if (!$actor->isAuthenticated() && $uid !== NULL) {
      // Drush bootstraps anonymously. Only site configuration can map the
      // effective OS identity to a Drupal operator, never a command argument.
      $map = \Drupal\Core\Site\Settings::get('marketplace_connect.recovery_operators', []);
      $actor = isset($map[$uid]) ? \Drupal\user\Entity\User::load($map[$uid]) : NULL;
    }
    $context = ['@order' => $orderId, '@uid' => $actor?->id() ?? 0, '@os' => $uid ?? 'unknown'];
    $logger = \Drupal::logger('marketplace_connect');
    if (!$actor || !$actor->isAuthenticated() || ($actor instanceof \Drupal\user\UserInterface && !$actor->isActive()) ||
      !$actor->hasPermission('recover marketplace payments')) {
      $logger->warning('Recovery denied for order @order, Drupal uid @uid, OS uid @os.', $context);
      throw new \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException('Payment recovery permission required.');
    }
    $logger->notice('Recovery started for order @order, Drupal uid @uid, OS uid @os.', $context);
    $switcher = \Drupal::service('account_switcher');
    $switcher->switchTo($actor);
    try {
      $result = $this->recoverIntent($orderId, $intentId);
      $logger->notice('Recovery for order @order, Drupal uid @uid, OS uid @os: @result', $context + ['@result' => $result]);
      return $result;
    }
    catch (\Exception $e) {
      $logger->error('Recovery failed for order @order, Drupal uid @uid, OS uid @os (@type).', $context + ['@type' => get_class($e)]);
      throw new \RuntimeException('Payment recovery failed. Inspect the reservation and operator log.');
    }
    finally {
      $switcher->switchBack();
    }
  }

  private function recoverIntent(int $orderId, string $intentId): string {
    if (!preg_match('/^pi_[a-zA-Z0-9]+$/D', $intentId)) {
      throw new \DomainException('A PaymentIntent ID is required.');
    }
    $settings = \Drupal::config('marketplace_connect.settings');
    $attempt = \Drupal::service('marketplace_connect.payment_attempt_manager')->loadOutstanding($orderId);
    if (!$settings->get('enabled') || $settings->get('mode') !== 'test' || !$attempt || $attempt['mode'] !== 'test') {
      throw new \DomainException('An enabled test environment and existing test reservation are required.');
    }
    if ($attempt['status'] === 'preparing') {
      $attempt = \Drupal::service('marketplace_connect.payment_coordinator')->recoverPreparing($orderId, $intentId);
    }
    if ($attempt['payment_intent_id'] !== $intentId) {
      throw new \DomainException('PaymentIntent does not match the reservation.');
    }
    $client = \Drupal::service('marketplace_connect.stripe_client')->getSettlementClient($attempt['gateway_id']);
    $intent = $client->paymentIntents->retrieve($intentId);
    if ($intent->livemode !== FALSE || $intent->id !== $intentId) {
      throw new \DomainException('Unexpected Stripe environment or identity.');
    }
    if ($intent->status === 'succeeded') {
      $gateway = \Drupal::entityTypeManager()->getStorage('commerce_payment_gateway')->load($attempt['gateway_id']);
      if ($gateway->getPlugin()->completeOwnedIntent($orderId, $intentId) === NULL) {
        throw new \DomainException('Order payment gateway changed.');
      }
      return 'Verified and recorded the successful payment.';
    }
    if ($intent->status === 'canceled') {
      \Drupal::service('marketplace_connect.payment_intent_cancellation_service')
        ->cancelAndRelease($orderId, $intentId, alreadyCanceledOnly: TRUE);
      return 'Verified canceled payment and released the reservation.';
    }
    return 'Reservation retained. Stripe status ' . $intent->status;
  }

}
