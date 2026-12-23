<?php

declare(strict_types=1);

namespace Drupal\Tests\marketplace_autopay\Kernel;

use Drupal\Tests\marketplace_order\Kernel\SaleKernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

#[Group('marketplace_autopay')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(FALSE)]
final class WinnerReviewTest extends SaleKernelTestBase {

  public function testHandoffRequiresTheWinnersBidAndPreservesManualSelection(): void {
    [$settlement, $seller, $buyer, $worker] = $this->soldFixture();
    $worker->addRole('marketplace_order_worker');
    $worker->save();
    $this->setCurrentUser($worker);
    $this->config('marketplace_order.settings')->set('store_uuid', $this->store->uuid())->save();
    $order = $this->container->get('marketplace_order.auction_order_manager')->createOrder((int) $settlement->id());

    // Start with a pre-existing mapped sale and then exercise fresh opt-in
    // evidence in the isolated test database only.
    $this->enableModules(['marketplace_connect', 'marketplace_autopay']);
    $this->installSchema('marketplace_autopay', ['marketplace_autopay_bid', 'marketplace_autopay_bid_terms', 'marketplace_autopay_review', 'marketplace_autopay_consent']);
    $this->installConfig(['marketplace_autopay']);
    $db = $this->container->get('database');
    $handoff = fn () => $this->container->get('module_handler')->invoke('marketplace_autopay', 'marketplace_order_ready', [(int) $settlement->id(), $order]);
    $jobs = fn () => $db->select('marketplace_autopay_review', 'r')->fields('r')->execute()->fetchAllAssoc('order_id');
    $handoff();
    self::assertSame([], $jobs());
    $record = function ($account, bool $automatic) use ($db, $settlement): void {
      $keys = ['auction_id' => $settlement->get('auction_id')->target_id, 'uid' => $account->id()];
      $terms = $db->insert('marketplace_autopay_bid_terms')->fields($keys + [
        'consent_id' => 1, 'accepted' => time(), 'quote' => json_encode(['automatic' => $automatic, 'review_minutes' => 60]),
      ])->execute();
      $db->merge('marketplace_autopay_bid')->keys($keys)->fields(['terms_id' => $terms])->execute();
    };
    $record($seller, TRUE);
    $handoff();
    self::assertSame([], $jobs());
    $record($buyer, FALSE);
    $handoff();
    self::assertSame([], $jobs());
    try {
      $this->container->get('module_handler')->invoke('marketplace_autopay', 'marketplace_validate_payment_order', [$order]);
      self::fail('Checkout-only bid was allowed to skip shipment validation.');
    }
    catch (\DomainException $e) {
      self::assertStringContainsString('shipping destination', $e->getMessage());
    }
    $record($buyer, TRUE);
    $handoff();
    $handoff();
    self::assertCount(1, $jobs());
    $job = $jobs()[$order->id()];
    self::assertEquals(60, $job->window_minutes);
    self::assertSame('prepare', $job->status);

    try {
      $this->container->get('module_handler')->invoke('marketplace_autopay', 'marketplace_manual_payment_start', [(int) $order->id()]);
      self::fail('A different account claimed manual checkout.');
    }
    catch (\DomainException) {
      self::assertSame('prepare', $jobs()[$order->id()]->status);
    }
    $this->setCurrentUser($buyer);
    $this->container->get('module_handler')->invoke('marketplace_autopay', 'marketplace_manual_payment_start', [(int) $order->id()]);
    $handoff();
    self::assertSame('manual', $jobs()[$order->id()]->status);
    $this->container->get('marketplace_autopay.worker')->run();
    self::assertSame('manual', $jobs()[$order->id()]->status);

    $db->update('marketplace_autopay_review')->fields(['status' => 'confirming'])
      ->condition('order_id', $order->id())->execute();
    $this->container->get('router.builder')->rebuild();
    $checkout = \Drupal\Core\Url::fromRoute('commerce_checkout.form', ['commerce_order' => $order->id()]);
    self::assertFalse($checkout->access($buyer));
    $this->expectException(\DomainException::class);
    $this->container->get('module_handler')->invoke('marketplace_autopay', 'marketplace_manual_payment_start', [(int) $order->id()]);
  }

}
