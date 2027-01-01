<?php

declare(strict_types=1);

namespace Drupal\Tests\marketplace_order\Kernel;

use Drupal\Core\Config\FileStorage;
use Drupal\Tests\commerce_order\Kernel\OrderKernelTestBase;
use Drupal\marketplace_auction\Entity\Auction;
use Drupal\marketplace_auction\Entity\Bid;
use Drupal\marketplace_seller\Entity\Seller;

abstract class SaleKernelTestBase extends OrderKernelTestBase {

  protected static $modules = [
    'file', 'image', 'media', 'physical', 'commerce_shipping', 'commerce_cart',
    'commerce_checkout', 'commerce_payment', 'commerce_stripe', 'marketplace_seller',
    'marketplace_auction', 'marketplace_order', 'marketplace_finance',
  ];

  protected function installSaleSchema(): void {
    $this->installConfig(['user', 'profile', 'marketplace_order', 'marketplace_finance', 'commerce_checkout', 'commerce_shipping']);
    $this->installSchema('user', ['users_data']);
    foreach (['commerce_payment', 'commerce_payment_method', 'commerce_shipment', 'commerce_shipping_method', 'marketplace_seller', 'marketplace_auction', 'marketplace_auction_settlement', 'marketplace_bid'] as $type) {
      $this->installEntitySchema($type);
    }
    $this->installSchema('marketplace_order', ['marketplace_order_settlement', 'marketplace_review']);
    $this->installSchema('marketplace_finance', ['marketplace_finance_transaction', 'marketplace_finance_payment_snapshot']);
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
  }

  protected function soldFixture(): array {
    $this->installSaleSchema();
    $sellerAccount = $this->createUser(['manage own marketplace sales']);
    $seller = Seller::create(['name' => 'Grower', 'user_id' => $sellerAccount->id(), 'status' => Seller::STATUS_ACTIVE]);
    $seller->save();
    $buyer = $this->createUser(['access checkout', 'view own commerce_order']);
    $worker = $this->createUser([], 'order_worker');
    return [$this->settledLot($seller, $sellerAccount, $buyer), $sellerAccount, $buyer, $worker];
  }

  protected function settledLot(Seller $seller, \Drupal\user\UserInterface $sellerAccount, \Drupal\user\UserInterface $buyer): \Drupal\marketplace_auction\Entity\AuctionSettlement {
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

    return $settlement;
  }

}
