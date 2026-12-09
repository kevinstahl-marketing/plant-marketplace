<?php

declare(strict_types=1);

namespace Drupal\Tests\marketplace_order\Kernel;

use Drupal\Core\Config\FileStorage;
use Drupal\Core\Link;
use Drupal\Tests\commerce_order\Kernel\OrderKernelTestBase;
use Drupal\commerce_order\Entity\Order;
use Drupal\marketplace_auction\Entity\Auction;
use Drupal\marketplace_auction\Entity\Bid;
use Drupal\marketplace_order\Controller\AuctionWinsController;
use Drupal\marketplace_seller\Entity\Seller;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

#[Group('marketplace_order')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(FALSE)]
final class SettlementHandoffTest extends OrderKernelTestBase {

  protected static $modules = [
    'file', 'image', 'media', 'physical', 'commerce_shipping', 'commerce_cart',
    'commerce_checkout', 'commerce_payment', 'commerce_stripe', 'marketplace_seller',
    'marketplace_auction', 'marketplace_order', 'marketplace_finance',
  ];

  public function testSoldSettlementReachesOnlyItsWinner(): void {
    $this->installConfig(['user', 'profile', 'marketplace_order', 'marketplace_finance', 'commerce_checkout', 'commerce_shipping']);
    $this->installSchema('user', ['users_data']);
    foreach (['commerce_payment', 'commerce_payment_method', 'commerce_shipment', 'commerce_shipping_method', 'marketplace_seller', 'marketplace_auction', 'marketplace_auction_settlement', 'marketplace_bid'] as $type) {
      $this->installEntitySchema($type);
    }
    $this->installSchema('marketplace_order', ['marketplace_order_settlement']);
    $this->installSchema('marketplace_finance', ['marketplace_finance_transaction']);
    $sync = new FileStorage(dirname(\Drupal::root()) . '/config/sync');
    foreach ([
      'commerce_order_type' => 'commerce_order.commerce_order_type.auction_order',
      'commerce_order_item_type' => 'commerce_order.commerce_order_item_type.auction_purchase',
      'commerce_product_variation_type' => 'commerce_product.commerce_product_variation_type.auction_lot',
      'commerce_product_type' => 'commerce_product.commerce_product_type.auction_lot',
      'user_role' => 'user.role.marketplace_order_worker',
    ] as $type => $name) {
      $this->entityTypeManager->getStorage($type)->create($sync->read($name))->save();
    }
    $traits = $this->container->get('plugin.manager.commerce_entity_trait');
    $traits->installTrait($traits->createInstance('purchasable_entity_shippable'), 'commerce_product_variation', 'auction_lot');

    $sellerAccount = $this->createUser();
    $seller = Seller::create(['name' => 'Grower', 'user_id' => $sellerAccount->id(), 'status' => Seller::STATUS_ACTIVE]);
    $seller->save();
    $buyer = $this->createUser(['access checkout', 'view own commerce_order']);
    $worker = $this->createUser([], 'order_worker');
    $auction = Auction::create([
      'title' => 'Specimen', 'seller_id' => $sellerAccount->id(), 'seller_profile_id' => $seller->id(),
      'status' => Auction::STATUS_OPEN, 'starting_price' => 1500, 'current_price' => 1500,
      'starts_at' => time() - 600, 'ends_at' => time() - 1,
      'package_weight_g' => 250, 'package_length_mm' => 100, 'package_width_mm' => 100,
      'package_height_mm' => 100, 'handling_days' => 1,
    ]);
    $auction->save();
    $bid = Bid::create(['auction_id' => $auction->id(), 'bidder_id' => $buyer->id(), 'amount' => 1500]);
    $bid->save();
    $auction->set('bid_count', 1)->set('leading_bid_id', $bid->id())->save();
    $lifecycle = $this->container->get('marketplace_auction.lifecycle');
    self::assertSame('closed', $lifecycle->processAuction((int) $auction->id()));
    $settlement = $this->container->get('marketplace_auction.settlement_manager')->getSettlement((int) $auction->id());
    self::assertTrue($settlement->isSold());

    $db = $this->container->get('database');
    $mappings = fn () => $db->select('marketplace_order_settlement', 'm')->fields('m', ['order_id'])->execute()->fetchCol();
    $settings = $this->config('marketplace_order.settings');
    $settings->set('store_uuid', $this->store->uuid())->save();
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
    // Missing store fails inside the order manager. The next cron can retry.
    $runCron();
    self::assertSame([], $mappings());
    self::assertEquals($buyer->id(), \Drupal::currentUser()->id());
    $listing = new AuctionWinsController();
    self::assertSame('Checkout pending', (string) $listing->listing()['wins']['#rows'][0][1]);

    $settings->set('store_uuid', $this->store->uuid())->save();
    $runCron();
    $ids = $mappings();
    self::assertCount(1, $ids);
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
    $link = $listing->listing()['wins']['#rows'][0][1];
    self::assertInstanceOf(Link::class, $link);
    self::assertSame('commerce_checkout.form', $link->getUrl()->getRouteName());
    self::assertEquals($order->id(), $link->getUrl()->getRouteParameters()['commerce_order']);
    $outsider = $this->createUser(['access checkout', 'view own commerce_order']);
    $this->setCurrentUser($outsider);
    self::assertSame([], $listing->listing()['wins']['#rows']);
    self::assertFalse($link->getUrl()->access($outsider));
  }

}
