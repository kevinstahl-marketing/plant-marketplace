<?php

declare(strict_types=1);

namespace Drupal\Tests\marketplace_notifications\Kernel;

use Drupal\Core\Mail\MailManagerInterface;
use Drupal\marketplace_notifications\Drush\Commands\NoticeCommands;
use Drupal\marketplace_seller\Entity\Seller;
use Drupal\Tests\marketplace_order\Kernel\SaleKernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Exercises event identity, authorization, delivery claims and recovery.
 */
#[Group('marketplace_notifications')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(FALSE)]
final class NoticeDeliveryTest extends SaleKernelTestBase {

  protected static $modules = ['marketplace_notifications'];

  private array $messages = [];
  private bool $reenter = TRUE;
  private string $outcome = 'accepted';

  protected function setUp(): void {
    parent::setUp();
    $this->createUser([], 'reserved_admin');
    $this->installSchema('marketplace_notifications', ['marketplace_notice', 'marketplace_subscription']);
    $this->installConfig(['marketplace_notifications']);
    self::assertCount(0, $this->container->get('config.typed')->get('marketplace_notifications.settings')->validate());
    $mail = $this->createMock(MailManagerInterface::class);
    $mail->method('mail')->willReturnCallback(function ($module, $key, $to, $langcode, $params) {
      $this->messages[] = [$key, $to, $params];
      // A reentrant dispatcher cannot claim the same event again.
      if ($this->reenter) {
        $this->container->get('marketplace_notifications.delivery')->dispatch();
      }
      if ($this->outcome === 'ambiguous') {
        throw new \RuntimeException('Connection lost');
      }
      return ['result' => $this->outcome === 'accepted'];
    });
    $this->container->set('plugin.manager.mail', $mail);
  }

  private function events(): array {
    return $this->container->get('database')->select('marketplace_notice', 'n')->fields('n')
      ->orderBy('event_key')->execute()->fetchAllAssoc('event_key');
  }

  public function testOrderConversation(): void {
    $this->installSchema('marketplace_notifications', ['marketplace_thread', 'marketplace_message']);
    [$settlement, $seller, $buyer, $worker] = $this->soldFixture();
    $worker->addRole('marketplace_order_worker');
    $worker->save();
    $this->setCurrentUser($worker);
    $this->container->get('router.builder')->rebuild();
    $this->config('marketplace_order.settings')->set('store_uuid', $this->store->uuid())->save();
    $order = $this->container->get('marketplace_order.auction_order_manager')->createOrder((int) $settlement->id());
    $auction = (int) $settlement->get('auction_id')->target_id;
    $service = $this->container->get('marketplace_notifications.messages');
    $this->setCurrentUser($buyer);
    $send = fn () => $service->submit(0, $auction, 'send', 'Confidential question', bin2hex(random_bytes(16)), []);
    $id = $send();
    self::assertEquals($order->id(), $service->conversation($id)->order);
    self::assertSame($id, $send());
    $this->config('marketplace_notifications.settings')->set('delivery_enabled', TRUE)->save();
    $this->container->get('marketplace_notifications.delivery')->dispatch();
    $sent = array_values(array_filter($this->messages, fn ($mail) => $mail[0] === 'message'));
    self::assertCount(1, $sent);
    self::assertSame($seller->getEmail(), $sent[0][1]);
    self::assertStringNotContainsString('Confidential', json_encode($sent));
    self::assertStringEndsWith('/account/messages/' . $id, $sent[0][2]['link']);
    $this->setCurrentUser($worker);
    foreach ([0, $id] as $target) {
      try {
        $service->submit($target, $auction, 'send', 'Forged', bin2hex(random_bytes(16)), []);
        self::fail('Only sale participants may write.');
      }
      catch (AccessDeniedHttpException) {
        self::assertTrue(TRUE);
      }
    }
    $this->setCurrentUser($buyer);
    for ($i = 2; $i < 10; $i++) {
      self::assertSame($id, $send());
    }
    $this->expectException(\Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException::class);
    $send();
  }

  public function testSalesOnlyAfterInstallationAndForCurrentOwners(): void {
    [$settlement, $seller, $buyer, $worker] = $this->soldFixture();
    $worker->addRole('marketplace_order_worker');
    $worker->save();
    $this->setCurrentUser($worker);
    $this->container->get('router.builder')->rebuild();
    $this->config('marketplace_order.settings')->set('store_uuid', $this->store->uuid())->save();
    $order = $this->container->get('marketplace_order.auction_order_manager')->createOrder((int) $settlement->id());
    $delivery = $this->container->get('marketplace_notifications.delivery');
    $this->container->get('module_handler')->loadInclude('marketplace_notifications', 'install');
    marketplace_notifications_install();
    $delivery->collectSales();
    self::assertSame(['published'], array_column($this->events(), 'kind'), 'Historical settlement excluded.');
    $this->container->get('state')->set('marketplace_notifications.first_settlement', (int) $settlement->id());
    $cron = fn () => $this->container->get('module_handler')->invoke('marketplace_notifications', 'cron');
    $cron();
    $cron();
    $report = (new NoticeCommands())->status();
    self::assertFalse($report['delivery_enabled']);
    self::assertSame(3, $report['pending_due']);
    self::assertSame([], $this->messages);
    $other = $this->createUser(['view own commerce_order', 'manage own marketplace sales']);
    foreach (['won', 'sold'] as $kind) {
      $delivery->record($kind, (int) $order->id(), (int) $other->id());
    }
    $this->config('marketplace_notifications.settings')->set('delivery_enabled', TRUE)->save();
    $cron();
    $cron();
    self::assertCount(2, $this->messages);
    self::assertSame($seller->getEmail(), $this->messages[0][1]);
    self::assertStringContainsString('/seller/sales/' . $order->id(), $this->messages[0][2]['link']);
    self::assertSame($buyer->getEmail(), $this->messages[1][1]);
    self::assertStringContainsString('/account/auction-wins', $this->messages[1][2]['link']);
    $counts = (new NoticeCommands())->status()['counts'];
    self::assertEquals(2, $counts['sent']);
    self::assertEquals(3, $counts['skipped']);
    self::assertArrayNotHasKey('fulfill', array_flip(array_column($this->events(), 'kind')));
  }

  public function testTemplateUpgradePreservesSettingsAndDelivery(): void {
    $name = 'marketplace_notifications.settings';
    $this->config($name)->set('templates', ['won' => ['subject' => 'Local title', 'body' => 'Local text']])->save();
    $this->container->get('module_handler')->loadInclude('marketplace_notifications', 'install');
    marketplace_notifications_update_11002();
    marketplace_notifications_update_11002();
    $config = $this->config($name);
    self::assertFalse($config->get('delivery_enabled'));
    self::assertSame('Local title', $config->get('templates.won.subject'));
    foreach (['review_ready', 'applied', 'bid_accepted', 'outbid_at_entry'] as $kind) {
      self::assertNotEmpty($config->get("templates.$kind.body"));
    }
    self::assertCount(0, $this->container->get('config.typed')->get($name)->validate());
  }

  public function testNearestWatchWinsBothBatchLimits(): void {
    // Measure a single dispatch pass, without another worker picking up the rest.
    $this->reenter = FALSE;
    $now = time();
    $clock = $this->createMock(\Drupal\Component\Datetime\TimeInterface::class);
    foreach (['getCurrentTime', 'getRequestTime', 'getCurrentMicroTime', 'getRequestMicroTime'] as $method) {
      $clock->method($method)->willReturnCallback(function () use (&$now) {
        return $now;
      });
    }
    $this->container->set('datetime.time', $clock);
    $this->installSaleSchema();
    $this->container->get('router.builder')->rebuild();
    $owner = $this->createUser([]);
    $seller = Seller::create(['name' => 'Garden', 'user_id' => $owner->id(), 'status' => Seller::STATUS_ACTIVE]);
    $seller->save();
    $buyer = $this->createUser(['view marketplace auctions']);
    $this->setCurrentUser($buyer);
    $subscriptions = $this->container->get('marketplace_notifications.subscriptions');
    $delivery = $this->container->get('marketplace_notifications.delivery');
    $subscriptions->setPreferences(['email' => TRUE, 'ending' => TRUE]);
    $auctions = [];
    for ($i = 0; $i <= 100; $i++) {
      $auction = \Drupal\marketplace_auction\Entity\Auction::create([
        'title' => 'Listing ' . $i, 'seller_id' => $owner->id(), 'seller_profile_id' => $seller->id(),
        'status' => 'open', 'starting_price' => 1000, 'bid_increment' => 100,
        'starts_at' => $now - 60, 'ends_at' => $now + ($i === 100 ? 45 : 1800),
      ]);
      $auction->save();
      $subscriptions->change('watch', (int) $auction->id(), TRUE);
    }
    $subscriptions->collect($delivery);
    self::assertSame(100, (new NoticeCommands())->status()['urgent_due']);
    $this->config('marketplace_notifications.settings')->set('delivery_enabled', TRUE)->save();
    $delivery->dispatch();
    self::assertCount(50, $this->messages);
    self::assertStringEndsWith('/auctions/' . $auction->id(), $this->messages[0][2]['link']);
    $subscriptions->collect($delivery);
    $subscriptions->collect($delivery);
    self::assertSame(51, (new NoticeCommands())->status()['urgent_due']);
  }

  public function testReminderDeliveryRechecksWatchAndDeadline(): void {
    $now = time();
    $clock = $this->createMock(\Drupal\Component\Datetime\TimeInterface::class);
    foreach (['getCurrentTime', 'getRequestTime', 'getCurrentMicroTime', 'getRequestMicroTime'] as $method) {
      $clock->method($method)->willReturnCallback(function () use (&$now) {
        return $now;
      });
    }
    $this->container->set('datetime.time', $clock);
    $this->installSaleSchema();
    $this->container->get('router.builder')->rebuild();
    $owner = $this->createUser([]);
    $seller = Seller::create(['name' => 'Garden', 'user_id' => $owner->id(), 'status' => Seller::STATUS_ACTIVE]);
    $seller->save();
    $buyer = $this->createUser(['view marketplace auctions']);
    $this->setCurrentUser($buyer);
    $subscriptions = $this->container->get('marketplace_notifications.subscriptions');
    $delivery = $this->container->get('marketplace_notifications.delivery');
    $subscriptions->setPreferences(['email' => TRUE, 'ending' => TRUE]);
    $auctions = [];
    foreach (['extended', 'removed', 'expired', 'valid'] as $scenario) {
      $auction = \Drupal\marketplace_auction\Entity\Auction::create([
        'title' => $scenario, 'seller_id' => $owner->id(), 'seller_profile_id' => $seller->id(),
        'status' => 'open', 'starting_price' => 1000, 'bid_increment' => 100,
        'starts_at' => $now - 600, 'ends_at' => $now + ($scenario === 'expired' ? 30 : 1200),
        'soft_close_window' => 1800, 'soft_close_extension' => 7200, 'bidding_mode' => 'direct',
      ]);
      $auction->save();
      $subscriptions->change('watch', (int) $auction->id(), TRUE);
      $auctions[$scenario] = $auction;
    }
    $subscriptions->collect($delivery);
    $subscriptions->collect($delivery);
    $subscriptions->change('watch', (int) $auctions['removed']->id(), FALSE);
    $bidder = $this->createUser(['place marketplace bids']);
    $this->setCurrentUser($bidder);
    $this->container->get('marketplace_auction.bid_manager')->placeBid((int) $auctions['extended']->id(), (int) $bidder->id(), 1000);
    $now += 60;
    $this->config('marketplace_notifications.settings')->set('delivery_enabled', TRUE)->save();
    $delivery->dispatch();
    $delivery->dispatch();
    $alerts = array_values(array_filter($this->messages, fn ($item) => $item[0] === 'ending'));
    self::assertCount(1, $alerts);
    self::assertSame($buyer->getEmail(), $alerts[0][1]);
    self::assertStringContainsString('/auctions/' . $auctions['valid']->id(), $alerts[0][2]['link']);
  }

  public function testBidderRemindersAndSellerOutcomes(): void {
    $this->installSaleSchema();
    $this->container->get('router.builder')->rebuild();
    $owner = $this->createUser(['view marketplace auctions', 'edit own marketplace auctions']);
    $seller = Seller::create(['name' => 'Garden', 'user_id' => $owner->id(), 'status' => Seller::STATUS_ACTIVE]);
    $seller->save();
    $buyer = $this->createUser(['place marketplace bids', 'view marketplace auctions']);
    $this->setCurrentUser($buyer);
    $base = [
      'title' => 'Test lot', 'seller_id' => $owner->id(), 'seller_profile_id' => $seller->id(),
      'status' => 'open', 'starting_price' => 1000, 'bid_increment' => 100,
      'starts_at' => time() - 600, 'ends_at' => time() + 1200, 'bidding_mode' => 'direct',
    ];
    $create = function (array $data) {
      $lot = \Drupal\marketplace_auction\Entity\Auction::create($data);
      $lot->save();
      return $lot;
    };
    $lot = $create($base);
    $this->container->get('marketplace_auction.bid_manager')->placeBid((int) $lot->id(), (int) $buyer->id(), 1000);
    $expired = $create(['ends_at' => time() - 5] + $base);
    $this->container->get('marketplace_auction.lifecycle')->processAuction((int) $expired->id());
    $cancel = $create($base);
    $cancel->set('status', 'cancelled')->save();
    $sub = $this->container->get('marketplace_notifications.subscriptions');
    $sub->setPreferences(['email' => TRUE, 'ending' => TRUE]);
    $sub->collect($this->container->get('marketplace_notifications.delivery'));
    $sub->change('watch', (int) $lot->id(), TRUE);
    $sub->collect($this->container->get('marketplace_notifications.delivery'));
    $this->config('marketplace_notifications.settings')->set('delivery_enabled', TRUE)->save();
    $this->container->get('marketplace_notifications.delivery')->dispatch();
    foreach (['ending' => $buyer, 'unsold' => $owner, 'cancelled' => $owner] as $kind => $recipient) {
      $sent = array_values(array_filter($this->messages, fn ($item) => $item[0] === $kind));
      self::assertCount(1, $sent, $kind);
      self::assertSame($recipient->getEmail(), $sent[0][1]);
    }
  }

  public function testBoundedRetryAndAmbiguousDelivery(): void {
    $this->installSaleSchema();
    $this->container->get('router.builder')->rebuild();
    $account = $this->createUser(['edit own marketplace seller profile']);
    $this->setCurrentUser($account);
    $seller = Seller::create(['user_id' => $account->id(), 'name' => 'Nursery', 'status' => Seller::STATUS_PENDING]);
    $seller->save();
    $seller->set('status', Seller::STATUS_ACTIVE)->save();
    $key = 'approved.' . $seller->id() . '.' . $account->id() . '.0';
    self::assertArrayHasKey($key, $this->events());
    $delivery = $this->container->get('marketplace_notifications.delivery');
    $this->config('marketplace_notifications.settings')->set('delivery_enabled', TRUE)->save();
    $this->outcome = 'rejected';
    $db = $this->container->get('database');
    for ($attempt = 1; $attempt <= 5; $attempt++) {
      $db->update('marketplace_notice')->fields(['available' => 0])->condition('event_key', $key)->execute();
      $delivery->dispatch();
      $delivery->dispatch();
      self::assertCount($attempt, $this->messages);
    }
    $commands = new NoticeCommands();
    self::assertSame('failed', $this->events()[$key]->status);
    self::assertSame($key, $commands->status()['first_events']['failed'][0]['event_key']);
    try {
      $commands->retry($key);
      self::fail('An unprivileged user retried a failed delivery.');
    }
    catch (AccessDeniedHttpException) {
      self::assertSame('failed', $this->events()[$key]->status);
    }
    $this->setCurrentUser($this->createUser(['retry failed marketplace notices']));
    $commands->retry($key);
    self::assertCount(5, $this->messages);
    $this->outcome = 'ambiguous';
    $delivery->dispatch();
    $delivery->dispatch();
    self::assertSame('review', $this->events()[$key]->status);
    self::assertCount(6, $this->messages);
    $this->expectException(\DomainException::class);
    $commands->retry($key);
  }

}
