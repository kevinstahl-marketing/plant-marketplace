<?php

declare(strict_types=1);

namespace Drupal\Tests\marketplace_autopay\Kernel;

use Drupal\Tests\marketplace_connect\Kernel\PaymentCompletionKernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

#[Group('marketplace_autopay')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(FALSE)]
final class WinnerPaymentObservationTest extends PaymentCompletionKernelTestBase {

  protected static $modules = [
    'physical', 'commerce_shipping', 'commerce_tax', 'marketplace_autopay',
  ];

  private function interruptedConfirmation(int $due): void {
    $this->bindFixture();
    $this->installSchema('marketplace_autopay', ['marketplace_autopay_review', 'marketplace_autopay_bid_terms', 'marketplace_autopay_consent']);
    $this->intent['customer'] = 'cus_fixture';
    $uid = \Drupal\commerce_order\Entity\Order::load($this->orderId)->getCustomerId();
    $db = $this->container->get('database');
    $db->insert('marketplace_autopay_consent')->fields([
      'uid' => $uid, 'profile_id' => 1, 'billing_profile_id' => 1, 'address_hash' => 'fixture', 'billing_hash' => 'fixture',
      'terms' => 'fixture', 'status' => 'revoked', 'gateway_id' => 'fixture', 'platform_id' => 'acct_platform',
      'session_id' => 'cs_fixture', 'customer_id' => 'cus_fixture', 'method_id' => 'pm_fixture', 'accepted' => 1,
    ])->execute();
    $db->insert('marketplace_autopay_bid_terms')->fields([
      'auction_id' => 1, 'uid' => $uid, 'consent_id' => 1, 'quote' => '{}', 'accepted' => 1,
    ])->execute();
    $this->container->get('database')->insert('marketplace_autopay_review')->fields([
      'order_id' => $this->orderId, 'settlement_id' => 1, 'terms_id' => 1,
      'window_minutes' => 60, 'status' => 'confirming', 'due' => $due,
      'intent_id' => 'pi_fixture1',
    ])->execute();
  }

  private function job(): array {
    return $this->container->get('database')->select('marketplace_autopay_review', 'r')->fields('r')
      ->condition('order_id', $this->orderId)->execute()->fetchAssoc();
  }

  /**
   * Recovers committed confirmations using retrieval-only Stripe transport.
   */
  public function testWinnerWorkerObservesTheOriginalIntent(): void {
    $this->interruptedConfirmation(0);
    $worker = $this->container->get('marketplace_autopay.worker');
    $this->unavailable = TRUE;
    $worker->run();
    self::assertSame('confirming', $this->job()['status']);
    self::assertGreaterThan(0, (int) $this->job()['due']);
    self::assertSame('pi_fixture1', $this->job()['intent_id']);
    $this->assertSettlement(FALSE);

    // A signed success can arrive while the worker is waiting to retry.
    $this->unavailable = FALSE;
    self::assertSame(200, $this->notify());
    $this->container->get('database')->update('marketplace_autopay_review')->fields(['due' => 0])
      ->condition('order_id', $this->orderId)->execute();
    $worker->run();
    self::assertSame('paid', $this->job()['status']);
    $worker->run();
    self::assertSame(200, $this->notify());
    $this->assertSettlement(TRUE);
  }

  public function testForeignCardSuccessRequiresInvestigation(): void {
    $this->interruptedConfirmation(0);
    $this->intent['payment_method'] = 'pm_other';
    self::assertSame(503, $this->notify());
    $this->container->get('marketplace_autopay.worker')->run();
    self::assertSame('exception', $this->job()['status']);
    $this->assertSettlement(FALSE);
    $this->intent['payment_method'] = 'pm_fixture';
    $this->intent['customer'] = 'cus_other';
    self::assertSame(503, $this->notify());
    $this->assertSettlement(FALSE);
  }

  public function testUnrelatedDeclineCannotUnlockCheckout(): void {
    $this->interruptedConfirmation(0);
    $this->intent['status'] = 'requires_payment_method';
    $this->intent['amount_received'] = 0;
    $this->intent['last_payment_error'] = [
      'code' => 'card_declined', 'payment_method' => ['id' => 'pm_other'],
    ];
    $this->container->get('marketplace_autopay.worker')->run();
    self::assertSame('exception', $this->job()['status']);
    self::assertSame('verification_mismatch', $this->job()['reason']);
    self::assertFalse(marketplace_autopay_marketplace_checkout_editable($this->orderId));
    $this->assertSettlement(FALSE);
  }

  public function testDeclinedIntentRemainsAvailableForRecovery(): void {
    $this->interruptedConfirmation(time() + 3600);
    $this->intent['status'] = 'requires_payment_method';
    $this->intent['amount_received'] = 0;
    $this->intent['latest_charge'] = NULL;
    $this->intent['last_payment_error'] = ['code' => 'authentication_required'];
    $worker = $this->container->get('marketplace_autopay.worker');
    $worker->run();
    self::assertSame('confirming', $this->job()['status']);
    $this->container->get('database')->update('marketplace_autopay_review')->fields(['due' => 0])
      ->condition('order_id', $this->orderId)->execute();
    $worker->run();
    self::assertSame('manual', $this->job()['status']);
    $worker->run();
    self::assertSame('pi_fixture1', $this->job()['intent_id']);
    $this->assertSettlement(FALSE);
  }

}
