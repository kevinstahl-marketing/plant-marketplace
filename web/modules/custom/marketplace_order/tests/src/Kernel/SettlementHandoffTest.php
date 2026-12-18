<?php

declare(strict_types=1);

namespace Drupal\Tests\marketplace_order\Kernel;

use Drupal\Core\Link;
use Drupal\commerce_order\Entity\Order;
use Drupal\marketplace_order\Controller\AuctionWinsController;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

#[Group('marketplace_order')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(FALSE)]
final class SettlementHandoffTest extends SaleKernelTestBase {

  public function testSoldSettlementReachesOnlyItsWinner(): void {
    [$settlement, , $buyer, $worker] = $this->soldFixture();
    $db = $this->container->get('database');
    $mappings = fn () => $db->select('marketplace_order_settlement', 'm')->fields('m', ['order_id'])->execute()->fetchCol();
    $settings = $this->config('marketplace_order.settings');
    $settings->set('store_uuid', $this->store->uuid())->save();
    $status = fn () => (new \Drupal\marketplace_order\Drush\Commands\SettlementCommands())->status();
    self::assertSame('disabled', $status()['worker']);
    self::assertSame(1, $status()['pending_sold']);
    $runCron = fn () => $this->container->get('module_handler')->invoke('marketplace_order', 'cron');
    $runCron();
    self::assertSame([], $mappings());
    $settings->set('worker_uuid', $worker->uuid())->save();
    $runCron();
    self::assertSame([], $mappings());
    $worker->addRole('marketplace_order_worker');
    $worker->save();
    $this->setCurrentUser($buyer);
    $settings->set('store_uuid', '')->save();
    self::assertFalse($status()['published_usd_store']);
    // Missing store fails inside the order manager. The next cron can retry.
    $runCron();
    self::assertSame([], $mappings());
    self::assertSame([(int) $settlement->id()], $status()['last_order_batch']['failed_ids']);
    self::assertEquals($buyer->id(), \Drupal::currentUser()->id());
    $listing = new AuctionWinsController();
    self::assertSame('Checkout pending', (string) $listing->listing()['wins']['#rows'][0][1]);

    $settings->set('store_uuid', $this->store->uuid())->save();
    $this->store->setUnpublished()->save();
    $runCron();
    self::assertSame([], $mappings());
    self::assertSame(0, $status()['outstanding_balance_count']);
    self::assertSame([(int) $settlement->id()], $status()['last_order_batch']['failed_ids']);
    $this->store->setPublished()->save();
    $runCron();
    $ids = $mappings();
    self::assertCount(1, $ids);
    self::assertSame(0, $status()['pending_sold']);
    self::assertSame(1, $status()['outstanding_balance_count']);
    self::assertEquals($ids, $status()['oldest_outstanding_order_ids']);
    self::assertSame(1, $status()['last_order_batch']['processed']);
    $runCron();
    self::assertSame($ids, $mappings());
    $order = Order::load($ids[0]);
    self::assertSame('draft', $order->getState()->getId());
    self::assertEquals($buyer->id(), $order->getCustomerId());
    $agreement = $this->container->get('marketplace_finance.transaction_manager')->loadByOrder((int) $order->id());
    self::assertEquals($settlement->id(), $agreement['settlement_id']);
    self::assertEquals(150, $agreement['commission_amount']);
    self::assertEquals(1350, $agreement['seller_proceeds']);

    $this->container->get('router.builder')->rebuild();
    $page = $listing->listing();
    self::assertTrue($page['history']['#access']);
    self::assertEquals($buyer->id(), $page['history']['#url']->getRouteParameters()['user']);
    $link = $page['wins']['#rows'][0][1];
    self::assertInstanceOf(Link::class, $link);
    self::assertSame('commerce_checkout.form', $link->getUrl()->getRouteName());
    self::assertEquals($order->id(), $link->getUrl()->getRouteParameters()['commerce_order']);
    $outsider = $this->createUser(['access checkout', 'view own commerce_order']);
    $this->setCurrentUser($outsider);
    self::assertSame([], $listing->listing()['wins']['#rows']);
    self::assertFalse($link->getUrl()->access($outsider));
  }

}
