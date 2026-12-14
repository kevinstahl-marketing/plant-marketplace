<?php

declare(strict_types=1);

namespace Drupal\Tests\marketplace_connect\Functional;

use Drupal\Tests\BrowserTestBase;
use Drupal\commerce_order\Entity\{Order, OrderItem, OrderItemType, OrderType};
use Drupal\commerce_payment\Entity\PaymentGateway;
use Drupal\commerce_price\Price;
use Drupal\commerce_store\StoreCreationTrait;
use Drupal\marketplace_auction\Entity\Auction;
use Drupal\marketplace_auction\Entity\AuctionSettlement;
use Drupal\marketplace_auction\Entity\Bid;
use Drupal\marketplace_seller\Entity\Seller;
use Drupal\marketplace_connect\ValueObject\PaymentRoutingPlan;
use Drupal\marketplace_finance\ValueObject\PaymentAllocation;
use GuzzleHttp\Client;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

#[Group('marketplace_connect')]
#[RunTestsInSeparateProcesses]
final class ConcurrentCompletionTest extends BrowserTestBase {

  use StoreCreationTrait;

  protected static $modules = ['marketplace_overlap_test'];
  protected $defaultTheme = 'stark';

  public function testConcurrentReturnAndRepeatedWebhook(): void {
    $buyer = $this->drupalCreateUser(['view marketplace auctions', 'view own commerce_order', 'access checkout']);
    $this->drupalLogin($buyer);
    $secret = bin2hex(random_bytes(24));
    PaymentGateway::create([
      'id' => 'fixture', 'label' => 'Fixture', 'plugin' => 'marketplace_stripe', 'status' => FALSE,
      'configuration' => ['mode' => 'test', 'secret_key' => 'sk_test_fixture',
        'publishable_key' => 'pk_test_fixture', 'webhook_signing_secret' => $secret],
    ])->save();
    $this->config('marketplace_connect.settings')->set('enabled', TRUE)->set('payment_routing_enabled', FALSE)->save();
    OrderType::create(['id' => 'auction_order', 'label' => 'Fixture', 'workflow' => 'order_default'])->save();
    OrderItemType::create(['id' => 'auction_purchase', 'label' => 'Fixture', 'orderType' => 'auction_order'])->save();
    $item = OrderItem::create(['type' => 'auction_purchase', 'quantity' => 1, 'unit_price' => new Price('10', 'USD')]);
    $item->save();
    $order = Order::create(['type' => 'auction_order', 'store_id' => $this->createStore(mail: 'test@example.com'),
      'uid' => $buyer->id(), 'order_items' => [$item], 'payment_gateway' => 'fixture',
      'checkout_flow' => 'default', 'checkout_step' => 'order_information']);
    $order->save();
    $id = (int) $order->id();
    $owner = $this->drupalCreateUser();
    $seller = Seller::create(['user_id' => $owner->id(), 'name' => 'Nursery', 'status' => Seller::STATUS_ACTIVE]);
    $seller->save();
    $auction = Auction::create(['title' => 'Sale fixture', 'status' => Auction::STATUS_CLOSED,
      'seller_id' => $owner->id(), 'seller_profile_id' => $seller->id(), 'current_price' => 1000,
      'starts_at' => time() - 600, 'ends_at' => time() - 60]);
    $auction->save();
    $bid = Bid::create(['auction_id' => $auction->id(), 'bidder_id' => $buyer->id(), 'amount' => 1000]);
    $bid->save();
    $settlement = AuctionSettlement::create(['auction_id' => $auction->id(), 'seller_profile_id' => $seller->id(),
      'winning_bid_id' => $bid->id(), 'final_price' => 1000,
      'winner_id' => $buyer->id(), 'outcome' => 'sold', 'settled_at' => time()]);
    $settlement->save();
    $db = $this->container->get('database');
    $db->insert('marketplace_order_settlement')->fields(['settlement_id' => $settlement->id(),
      'order_id' => $id, 'order_item_id' => $item->id(), 'created' => time()])->execute();
    $agreement = $db->insert('marketplace_finance_transaction')->fields(['auction_id' => $auction->id(),
      'settlement_id' => $settlement->id(), 'seller_id' => $seller->id(), 'buyer_id' => $buyer->id(), 'order_id' => $id,
      'currency' => 'USD', 'merchandise_amount' => 1000, 'commission_bps' => 1000,
      'commission_amount' => 100, 'seller_proceeds' => 900, 'commission_source' => 'fixture', 'created' => time()])->execute();
    $this->drupalGet('account/auction-bids');
    $this->assertSession()->pageTextContains('Won');
    $this->clickLink('My auction wins');
    $this->assertSession()->linkByHrefExists('/checkout/' . $id);
    $this->clickLink('Continue to checkout');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->addressMatches("~/checkout/$id(?:/|$)~");
    $order = $this->container->get('entity_type.manager')->getStorage('commerce_order')->loadUnchanged($id);
    $order->set('checkout_step', 'payment')->set('payment_gateway', 'fixture')->save();
    $plan = new PaymentRoutingPlan($id, (int) $agreement, (int) $seller->id(), 'acct_platform', 'acct_seller', 'fixture', 'test',
      new PaymentAllocation('USD', 1000, 0, 0, 100, 900, 1000));
    $attempts = $this->container->get('marketplace_connect.payment_attempt_manager');
    $attempt = $attempts->reserve($plan);
    $attempts->bindVerifiedIntent((int) $attempt['id'], 'pi_fixture1');
    $order->setData('stripe_intent', 'pi_fixture1')->setData('marketplace_payment_managed', TRUE)
      ->setData('marketplace_payment_fingerprint', $attempt['fingerprint'])->save();
    $this->container->get('state')->set('overlap.intent', json_decode($attempt['request_json'], TRUE, flags: JSON_THROW_ON_ERROR) + [
      'object' => 'payment_intent', 'id' => 'pi_fixture1', 'livemode' => FALSE, 'amount_received' => 1000,
      'status' => 'succeeded', 'latest_charge' => 'ch_fixture', 'payment_method' => 'pm_fixture',
    ]);
    $http = new Client(['allow_redirects' => FALSE, 'http_errors' => FALSE, 'timeout' => 25,
      'headers' => ['User-Agent' => drupal_generate_test_ua($this->databasePrefix)]]);
    $body = json_encode(['type' => 'payment_intent.succeeded', 'object' => 'event', 'id' => 'evt_fixture',
      'livemode' => FALSE, 'data' => ['object' => ['id' => 'pi_fixture1', 'object' => 'payment_intent',
        'metadata' => ['marketplace_order_id' => (string) $id]]]], JSON_THROW_ON_ERROR);
    $ts = time();
    $signature = hash_hmac('sha256', "$ts.$body", $secret);
    $delivery = ['body' => $body, 'headers' => ['Stripe-Signature' => "t=$ts,v1=$signature"]];
    $endpoint = $this->buildUrl('payment/notify/fixture');
    $return = $http->getAsync($this->buildUrl("checkout/$id/payment/return"), [
      'cookies' => $this->getSessionCookies(), 'query' => ['payment_intent' => 'pi_fixture1'],
    ]);
    $notification = $http->postAsync($endpoint, $delivery);
    $redirect = $return->wait();
    self::assertSame(302, $redirect->getStatusCode());
    self::assertStringContainsString("/checkout/$id/complete", $redirect->getHeaderLine('Location'));
    // Commerce releases its order lock when it saves the paid balance. A
    // delivery arriving before placement finishes can legitimately request
    // a retry. The same signed event must then succeed with identical rows.
    self::assertContains($notification->wait()->getStatusCode(), [200, 503]);
    self::assertFileExists($this->siteDirectory . '/files/webhook-contended');

    $records = function () use ($db, $id): array {
      $snapshot = [];
      foreach (['commerce_payment', 'marketplace_finance_transaction', 'marketplace_connect_payment_attempt', 'marketplace_order_settlement'] as $table) {
        $snapshot[$table] = $db->select($table, 'r')->fields('r')->condition('order_id', $id)->execute()->fetchAll(\PDO::FETCH_ASSOC);
        self::assertCount(1, $snapshot[$table]);
      }
      $paymentId = $snapshot['commerce_payment'][0]['payment_id'];
      foreach (['marketplace_finance_payment_snapshot' => 'commerce_payment_id', 'marketplace_connect_refund_proposal' => 'payment_id'] as $table => $field) {
        $snapshot[$table] = (int) $db->select($table, 'r')->condition($field, $paymentId)->countQuery()->execute()->fetchField();
      }
      return $snapshot;
    };
    $before = $records();
    self::assertSame('settled', $before['marketplace_connect_payment_attempt'][0]['status']);
    self::assertSame('completed', $before['commerce_payment'][0]['state']);
    $lock = $this->container->get('lock');
    $name = 'marketplace_connect.payment_order.' . $id;
    self::assertTrue($lock->acquire($name));
    try {
      self::assertSame(503, $http->post($endpoint, $delivery)->getStatusCode());
      self::assertSame($before, $records());
    }
    finally {
      $lock->release($name);
    }
    self::assertSame(200, $http->post($endpoint, $delivery)->getStatusCode());
    self::assertSame($before, $records());
    $order = $this->container->get('entity_type.manager')->getStorage('commerce_order')->loadUnchanged($id);
    self::assertTrue($order->getBalance()->isZero());
    self::assertSame('complete', $order->get('checkout_step')->value);
    $this->drupalGet('account/auction-wins');
    $this->clickLink('View order');
    $this->assertSession()->addressEquals('user/' . $buyer->id() . '/orders/' . $id);
    $this->assertSession()->statusCodeEquals(200);
  }

}
