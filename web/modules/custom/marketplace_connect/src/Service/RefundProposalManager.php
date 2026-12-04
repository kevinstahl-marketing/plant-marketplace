<?php

declare(strict_types=1);

namespace Drupal\marketplace_connect\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\marketplace_finance\Service\StripeReconciliationManager;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Reserves explicit refund allocations locally. Has no Stripe write client.
 */
final class RefundProposalManager {

  private const TABLE = 'marketplace_connect_refund_proposal';

  public function __construct(
    private readonly Connection $database,
    private readonly EntityTypeManagerInterface $entities,
    private readonly AccountProxyInterface $actor,
    private readonly TimeInterface $time,
    private readonly StripeReconciliationManager $reconciliation,
  ) {}

  /**
   * Amounts are explicit USD cents. The unfunded residual is platform expense.
   */
  public function propose(int $paymentId, string $requestId, string $reason,
    int $merchandise, int $shipping, int $tax, int $sellerReversal, int $commissionCredit): int {
    $this->checkAccess();
    if (!\Drupal\Component\Uuid\Uuid::isValid($requestId) || trim($reason) === '' || mb_strlen($reason) > 255) {
      throw new \DomainException('A request UUID and a reason of up to 255 characters are required.');
    }
    $amounts = [
      'merchandise' => $merchandise, 'shipping' => $shipping, 'tax' => $tax,
      'seller_reversal' => $sellerReversal, 'commission_credit' => $commissionCredit,
    ];
    if (min($amounts) < 0 || $merchandise + $shipping + $tax <= 0 ||
      $commissionCredit > $merchandise || $sellerReversal + $commissionCredit > $merchandise + $shipping) {
      throw new \DomainException('Invalid refund components or funding.');
    }
    $payment = $this->entities->getStorage('commerce_payment')->loadUnchanged($paymentId);
    if (!$payment || $payment->getPaymentGatewayMode() !== 'test' ||
      $payment->getPaymentGateway()?->getPluginId() !== 'marketplace_stripe') {
      throw new \DomainException('Expected a test marketplace payment.');
    }
    $tx = $this->database->startTransaction();
    try {
      // Every proposal for this payment competes for the same settled row.
      $attempt = $this->database->select('marketplace_connect_payment_attempt', 'a')->fields('a')
        ->condition('active_order_id', $payment->getOrderId())->condition('status', 'settled')
        ->condition('payment_intent_id', $payment->getRemoteId())->condition('gateway_id', $payment->getPaymentGatewayId())
        ->condition('mode', 'test')->forUpdate()->execute()->fetchAssoc();
      if (!$attempt || $attempt['currency'] !== 'USD') {
        throw new \DomainException('Matching settled USD reservation required.');
      }
      $requested = $amounts + ['payment_id' => $paymentId, 'reason' => trim($reason), 'created_by' => (int) $this->actor->id()];
      $existing = $this->database->select(self::TABLE, 'r')->fields('r')
        ->condition('request_id', strtolower($requestId))->execute()->fetchAssoc();
      if ($existing) {
        foreach ($requested as $field => $value) {
          if ((string) $existing[$field] !== (string) $value) {
            throw new \DomainException('Request UUID already identifies a different proposal.');
          }
        }
        return (int) $existing['id'];
      }
      $observation = $this->reconciliation->latest($paymentId);
      if (!$observation || $observation['reconciliation_status'] !== 'matched' ||
        $observation['payment_intent_id'] !== $attempt['payment_intent_id'] ||
        empty($observation['transfer_id']) || (int) $observation['transfer_reversed'] !== 0 ||
        (int) $observation['transfer_amount'] !== (int) $attempt['seller_proceeds'] ||
        (int) $observation['transaction_id'] !== (int) $attempt['agreement_id'] ||
        (int) $observation['stripe_received'] !== (int) $attempt['buyer_total'] ||
        (int) $observation['stripe_refunded'] !== 0 || (int) $observation['livemode'] !== 0 ||
        $payment->getState()->getId() !== 'completed' || !$payment->getRefundedAmount()->isZero()) {
        throw new \DomainException('An unrefunded, reconciled payment is required for planning.');
      }
      $allocation = json_decode($attempt['allocation_json'], TRUE, flags: JSON_THROW_ON_ERROR);
      $limits = [
        'merchandise' => $allocation['merchandise'], 'shipping' => $allocation['shipping'],
        'tax' => $allocation['tax'], 'seller_reversal' => $allocation['seller_proceeds'],
        'commission_credit' => $allocation['commission'],
      ];
      $query = $this->database->select(self::TABLE, 'r')->condition('attempt_id', $attempt['id'])->isNull('withdrawn_at');
      foreach ($limits as $field => $limit) {
        $query->addExpression("COALESCE(SUM(r.$field), 0)", $field);
      }
      $reserved = $query->execute()->fetchAssoc();
      foreach ($amounts as $field => $amount) {
        if ($amount > $limits[$field] - (int) $reserved[$field]) {
          throw new \DomainException('Refund proposals exceed the available ' . $field . '.');
        }
      }
      return (int) $this->database->insert(self::TABLE)->fields($requested + [
        'attempt_id' => $attempt['id'], 'request_id' => strtolower($requestId),
        'snapshot_id' => $observation['id'], 'created' => $this->time->getCurrentTime(),
      ])->execute();
    }
    catch (\Throwable $e) {
      $tx->rollBack();
      throw $e;
    }
  }

  public function withdraw(int $proposalId): void {
    $this->checkAccess();
    $this->database->update(self::TABLE)->fields([
      'withdrawn_by' => $this->actor->id(), 'withdrawn_at' => $this->time->getCurrentTime(),
    ])->condition('id', $proposalId)->isNull('withdrawn_at')->execute();
  }

  private function checkAccess(): void {
    if (!$this->actor->isAuthenticated() || !$this->actor->hasPermission('plan marketplace refunds')) {
      throw new AccessDeniedHttpException();
    }
  }

}
