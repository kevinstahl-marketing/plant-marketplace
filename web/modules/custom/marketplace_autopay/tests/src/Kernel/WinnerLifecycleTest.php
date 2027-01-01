<?php

declare(strict_types=1);

namespace Drupal\Tests\marketplace_autopay\Kernel;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\commerce_order\Entity\Order;
use Drupal\commerce_payment\Entity\PaymentGateway;
use Drupal\commerce_shipping\Entity\ShippingMethod;
use Drupal\commerce_tax\Entity\TaxType;
use Drupal\marketplace_auction\Entity\Auction;
use Drupal\marketplace_auction\Exception\BidRejectedException;
use Drupal\marketplace_seller\Entity\Seller;
use Drupal\profile\Entity\Profile;
use Drupal\Tests\marketplace_order\Kernel\SaleKernelTestBase;
use Drupal\user\Entity\Role;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;

/**
 * Runs real bidding, close, settlement, Commerce pricing and Connect services.
 */
#[Group('marketplace_autopay')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(FALSE)]
final class WinnerLifecycleTest extends SaleKernelTestBase {

  protected static $modules = ['commerce_tax', 'marketplace_connect', 'marketplace_autopay', 'marketplace_notifications'];

  private int $now;
  private int $buyer;
  private int $orderId;
  private int $seller;
  private array $intent = [];
  private array $posts = [];
  private string $outcome = 'succeeded';
  private bool $detached = FALSE;
  private bool $checkoutBlocked = FALSE;
  private int $transfer = 2300;

  public function register(\Drupal\Core\DependencyInjection\ContainerBuilder $container) {
    parent::register($container);
    $container->register('lock', \Drupal\Core\Lock\DatabaseLockBackend::class)
      ->addArgument(new \Symfony\Component\DependencyInjection\Reference('database'));
  }

  protected function setUp(): void {
    parent::setUp();
    $this->now = time();
    $clock = $this->createMock(TimeInterface::class);
    foreach (['getCurrentTime', 'getRequestTime', 'getCurrentMicroTime', 'getRequestMicroTime'] as $method) {
      $clock->method($method)->willReturnCallback(fn () => $this->now);
    }
    $this->container->set('datetime.time', $clock);
    $this->installSaleSchema();
    $this->installSchema('marketplace_notifications', ['marketplace_notice', 'marketplace_subscription']);
    $this->installConfig(['marketplace_notifications']);
    $this->container->get('state')->set('marketplace_notifications.first_settlement', 1);
    $this->createUser([], 'reserved_admin');
    $this->installConfig(['commerce_payment', 'commerce_tax', 'marketplace_autopay']);
    $this->installSchema('marketplace_connect', ['marketplace_connect_account', 'marketplace_connect_payment_attempt', 'marketplace_connect_refund_proposal']);
    $this->installSchema('marketplace_auction', ['marketplace_proxy_bid']);
    $this->installSchema('marketplace_autopay', ['marketplace_autopay_consent', 'marketplace_autopay_bid_terms', 'marketplace_autopay_bid', 'marketplace_autopay_review']);
    $this->container->get('router.builder')->rebuild();
    Role::load('authenticated')->grantPermission('view commerce_shipping_method')->save();
    Role::load('anonymous')->grantPermission('view commerce_shipping_method')->save();
    $this->config('system.site')->set('uuid', $this->container->get('uuid')->generate())->save();
    $this->config('marketplace_connect.settings')->set('enabled', TRUE)->set('mode', 'test')
      ->set('country', 'US')->set('gateway_id', 'fixture')->set('payment_routing_enabled', TRUE)->save();
    $settings = $this->config('marketplace_autopay.settings');
    self::assertFalse($settings->get('automatic_charge_enabled'));
    $settings->set('enrollment_enabled', TRUE)->set('require_bid_enrollment', TRUE)
      ->set('automatic_charge_enabled', TRUE)->set('tax_estimates', [[
        'country' => 'US', 'region' => 'WI', 'postal_code' => '53703', 'tax_type' => 'fixture',
        'basis_points' => 500, 'tax_shipping' => FALSE,
      ]])->save();
    PaymentGateway::create([
      'id' => 'fixture', 'label' => 'Test', 'plugin' => 'marketplace_stripe', 'status' => TRUE,
      'configuration' => ['mode' => 'test', 'payment_method_usage' => 'single_use', 'secret_key' => 'sk_test_fixture', 'publishable_key' => 'pk_test_fixture',
        'webhook_signing_secret' => bin2hex(random_bytes(24))],
    ])->save();
    ShippingMethod::create([
      'name' => 'Flat', 'status' => 1, 'plugin' => [
        'target_plugin_id' => 'flat_rate', 'target_plugin_configuration' => [
          'rate_label' => 'Parcel', 'rate_amount' => ['number' => '99', 'currency_code' => 'USD'],
        ],
      ],
    ])->save();
    $this->store->set('tax_registrations', ['US'])->set('shipping_countries', ['US'])->save();
    TaxType::create([
      'id' => 'fixture', 'status' => TRUE, 'label' => 'Fixture', 'plugin' => 'custom',
      'configuration' => [
        'display_inclusive' => FALSE, 'display_label' => 'Tax', 'round' => TRUE,
        'rates' => [['id' => 'fixture', 'label' => 'Fixture', 'percentage' => '0.05']],
        'territories' => [['country_code' => 'US']],
      ],
    ])->save();
    $transport = $this->createMock(ClientInterface::class);
    $transport->method('request')->willReturnCallback(function ($verb, $url, $headers, $params) {
      $object = $this->respond($verb, parse_url($url, PHP_URL_PATH), $headers, $params);
      return [json_encode($object + ['livemode' => FALSE], JSON_THROW_ON_ERROR), 200, []];
    });
    ApiRequestor::setHttpClient($transport);
  }

  protected function tearDown(): void {
    ApiRequestor::setHttpClient(NULL);
    parent::tearDown();
  }

  private function respond(string $verb, string $path, array $headers, array $params): array {
    if ($path === '/v1/account' && $verb === 'get') {
      return ['object' => 'account', 'id' => 'acct_platform'];
    }
    if ($path === '/v1/accounts/acct_grower' && $verb === 'get') {
      return ['object' => 'account', 'id' => 'acct_grower', 'country' => 'US',
        'metadata' => ['marketplace_creation_key' => 'fixture', 'marketplace_seller_id' => (string) $this->seller],
        'details_submitted' => TRUE, 'charges_enabled' => TRUE, 'payouts_enabled' => $this->outcome !== 'payouts_disabled',
        'capabilities' => ['transfers' => 'active'], 'requirements' => ['currently_due' => []]];
    }
    if ($path === '/v1/customers' && $verb === 'post') {
      return ['object' => 'customer', 'id' => 'cus_' . $params['metadata']['marketplace_buyer_id'], 'metadata' => $params['metadata']];
    }
    if ($path === '/v1/checkout/sessions' && $verb === 'post') {
      return ['object' => 'checkout.session', 'id' => 'cs_' . $params['client_reference_id'],
        'url' => 'https://checkout.stripe.com/setup', 'customer' => $params['customer']];
    }
    if ($verb === 'get' && preg_match('#^/v1/(?:checkout/sessions/cs|setup_intents/seti|payment_methods/pm)_(\d+)$#', $path, $match)) {
      $uid = $match[1];
      return match ($path) {
        "/v1/checkout/sessions/cs_$uid" => ['object' => 'checkout.session', 'id' => "cs_$uid", 'customer' => "cus_$uid",
          'client_reference_id' => $uid, 'mode' => 'setup', 'status' => 'complete', 'setup_intent' => "seti_$uid"],
        "/v1/setup_intents/seti_$uid" => ['object' => 'setup_intent', 'id' => "seti_$uid", 'customer' => "cus_$uid",
          'metadata' => ['marketplace_buyer_id' => $uid, 'marketplace_site' => $this->config('system.site')->get('uuid')],
          'status' => 'succeeded', 'usage' => 'off_session', 'payment_method' => "pm_$uid"],
        "/v1/payment_methods/pm_$uid" => ['object' => 'payment_method', 'id' => "pm_$uid", 'type' => 'card',
          'customer' => $this->detached ? NULL : "cus_$uid", 'card' => ['exp_year' => (int) date('Y') + ($this->outcome === 'expired' ? -1 : 3), 'exp_month' => 12]],
      };
    }
    if ($verb === 'post') {
      $this->posts[] = [$path, $params, $headers];
      if ($path === '/v1/payment_intents') {
        if (!$this->intent) {
          $this->intent = $params + ['object' => 'payment_intent', 'id' => 'pi_winner',
            'status' => 'requires_payment_method', 'amount_received' => 0, 'latest_charge' => NULL, 'payment_method' => NULL, 'customer' => NULL];
          if ($this->outcome === 'creation_timeout') {
            throw new \Stripe\Exception\ApiConnectionException('Response lost before binding');
          }
        }
        return $this->intent;
      }
      if ($path === '/v1/payment_intents/pi_winner') {
        if ($this->outcome === 'disable_after_binding') {
          $this->outcome = 'payouts_disabled';
        }
        if ($this->outcome === 'withdraw') {
          $this->container->get('marketplace_autopay.enrollment')->withdraw();
        }
        return $this->intent = $params + $this->intent;
      }
      if ($path === '/v1/payment_intents/pi_winner/confirm') {
        // Race a legitimate buyer checkout against the committed confirmation.
        try {
          $this->container->get('module_handler')->invoke('marketplace_autopay', 'marketplace_manual_payment_start', [$this->orderId]);
        }
        catch (\DomainException) {
          $this->checkoutBlocked = TRUE;
        }
        if ($this->outcome === 'interrupted') {
          throw new \Stripe\Exception\ApiConnectionException('Request interrupted');
        }
        if ($this->outcome === 'insufficient_funds') {
          return $this->intent = ['last_payment_error' => [
            'code' => 'card_declined', 'decline_code' => 'insufficient_funds',
            'payment_method' => ['id' => $params['payment_method']],
          ]] + $this->intent;
        }
        if (in_array($this->outcome, ['authentication_required', 'card_declined'], TRUE)) {
          return $this->intent = ['last_payment_error' => ['code' => $this->outcome]] + $this->intent;
        }
        $this->intent = ['status' => 'succeeded', 'payment_method' => $params['payment_method'],
          'amount_received' => $this->intent['amount'], 'latest_charge' => 'ch_fixture'] + $this->intent;
        if ($this->outcome === 'timeout') {
          throw new \Stripe\Exception\ApiConnectionException('Response lost');
        }
        return $this->intent;
      }
    }
    $charge = ['object' => 'charge', 'id' => 'ch_fixture', 'currency' => 'usd', 'paid' => TRUE, 'captured' => TRUE,
      'amount' => $this->intent['amount'], 'amount_refunded' => 0, 'disputed' => FALSE, 'payment_intent' => 'pi_winner'];
    if ($verb === 'get' && $path === '/v1/charges/ch_fixture') {
      return $charge;
    }
    if ($verb === 'get' && $path === '/v1/payment_intents/pi_winner') {
      if (empty($params['expand'])) {
        return $this->intent;
      }
      return ['latest_charge' => $charge + [
        'transfer' => ['object' => 'transfer', 'id' => 'tr_fixture', 'destination' => 'acct_grower',
          'source_transaction' => 'ch_fixture', 'amount' => $this->transfer, 'currency' => 'usd', 'livemode' => FALSE, 'amount_reversed' => 0],
        'balance_transaction' => ['object' => 'balance_transaction', 'id' => 'txn_fixture', 'amount' => $charge['amount'],
          'fee' => 90, 'net' => $charge['amount'] - 90, 'currency' => 'usd', 'status' => 'available'],
      ]] + $this->intent;
    }
    self::fail("Unexpected fixture call $verb $path");
  }

  private function win(string $mode = 'proxy'): void {
    $sellerAccount = $this->createUser(['manage own marketplace sales', 'manage own marketplace payment account']);
    $seller = Seller::create(['name' => 'Grower', 'user_id' => $sellerAccount->id(), 'status' => Seller::STATUS_ACTIVE]);
    $seller->save();
    $this->seller = (int) $seller->id();
    $db = $this->container->get('database');
    $db->insert('marketplace_connect_account')->fields([
      'seller_id' => $this->seller, 'mode' => 'test', 'country' => 'US', 'platform_account_id' => 'acct_platform',
      'stripe_account_id' => 'acct_grower', 'creation_key' => 'fixture', 'created' => $this->now, 'changed' => $this->now,
    ])->execute();
    $worker = $this->createUser([]);
    $worker->addRole('marketplace_order_worker');
    $worker->save();
    $this->config('marketplace_order.settings')->set('store_uuid', $this->store->uuid())->set('worker_uuid', $worker->uuid())->save();
    $auction = Auction::create([
      'title' => 'Specimen', 'seller_id' => $sellerAccount->id(), 'seller_profile_id' => $this->seller,
      'status' => Auction::STATUS_OPEN, 'starting_price' => 1500, 'current_price' => 1500,
      'bidding_mode' => $mode, 'bid_increment' => 100, 'starts_at' => $this->now - 60, 'ends_at' => $this->now + 3600,
      'package_weight_g' => 250, 'package_length_mm' => 100, 'package_width_mm' => 100,
      'package_height_mm' => 100, 'handling_days' => 1, 'flat_shipping_cents' => 500, 'shipping_destinations' => 'US', 'excluded_us_regions' => 'CA',
    ]);
    $auction->save();
    $id = (int) $auction->id();
    $enroll = $this->container->get('marketplace_autopay.enrollment');
    $bids = $this->container->get('marketplace_auction.bid_manager');
    foreach ([1900, $mode === 'proxy' ? 4000 : 2000] as $maximum) {
      $buyer = $this->createUser(['place marketplace bids', 'access checkout', 'view own commerce_order', 'view marketplace auctions']);
      $this->setCurrentUser($buyer);
      $this->buyer = (int) $buyer->id();
      $profile = Profile::create(['type' => 'customer', 'uid' => $this->buyer, 'address' => [
        'country_code' => 'US', 'administrative_area' => 'WI', 'postal_code' => '53703',
        'locality' => 'Madison', 'address_line1' => '100 Main St', 'given_name' => 'Casey', 'family_name' => 'Buyer',
      ]]);
      $profile->save();
      $enroll->start(TRUE, (int) $profile->id());
      $enroll->finish((int) $enroll->status('pending')['id']);
      $quote = $enroll->quote($id, $maximum);
      try {
        $bids->placeBid($id, $this->buyer, $maximum, ['shipping' => 0] + $quote);
        self::fail('Forged quote accepted.');
      }
      catch (BidRejectedException) {
        self::assertSame($maximum, $quote['maximum']);
      }
      $bids->placeBid($id, $this->buyer, $maximum, $quote);
    }
    $this->now += 7200;
    self::assertSame('closed', $this->container->get('marketplace_auction.lifecycle')->processAuction($id));
    $settlement = $this->container->get('marketplace_auction.settlement_manager')->getSettlement($id);
    self::assertEquals(2000, $settlement->get('final_price')->value);
    $this->container->get('module_handler')->invoke('marketplace_order', 'cron');
    $this->orderId = (int) $db->select('marketplace_order_settlement', 'm')->fields('m', ['order_id'])->execute()->fetchField();
    self::assertGreaterThan(0, $this->orderId);
    self::assertSame('prepare', $this->job()['status']);
    self::assertFalse($this->container->get('marketplace_order.sales')->canShip(Order::load($this->orderId)));
  }

  private function job(): array {
    return $this->container->get('database')->select('marketplace_autopay_review', 'r')->fields('r')
      ->condition('order_id', $this->orderId)->execute()->fetchAssoc();
  }

  private function notices(): array {
    $delivery = $this->container->get('marketplace_notifications.delivery');
    $delivery->collectSales();
    $delivery->collectSales();
    return $this->container->get('database')->select('marketplace_notice', 'n')->fields('n', ['kind'])
      ->orderBy('kind')->execute()->fetchCol();
  }

  public function testScheduledSaleAndDelivery(): void {
    Role::load('authenticated')->grantPermission('view marketplace auctions')->save();
    $sent = [];
    $mail = $this->createMock(\Drupal\Core\Mail\MailManagerInterface::class);
    $mail->method('mail')->willReturnCallback(function ($module, $key, $to, $langcode, $params) use (&$sent) {
      if ($module === 'marketplace_notifications') {
        $sent[$key][] = [$to, $params['link']];
      }
      return ['result' => TRUE];
    });
    $this->container->set('plugin.manager.mail', $mail);
    $this->config('marketplace_notifications.settings')->set('delivery_enabled', TRUE)->save();
    $this->win();
    $buyer = Order::load($this->orderId)->getCustomer()->getEmail();
    $seller = Seller::load($this->seller)->get('user_id')->entity->getEmail();
    $cron = function (): void {
      foreach (['marketplace_autopay', 'marketplace_notifications'] as $module) {
        $this->container->get('module_handler')->invoke($module, 'cron');
      }
    };
    $cron();
    self::assertSame('review', $this->job()['status']);
    self::assertSame($buyer, $sent['review_ready'][0][0]);
    self::assertSame($buyer, $sent['won'][0][0]);
    self::assertSame($seller, $sent['sold'][0][0]);
    self::assertCount(2, $sent['bid_accepted']);
    self::assertCount(1, $sent['lost']);
    self::assertNotSame($buyer, $sent['lost'][0][0]);
    $this->now += 3600;
    $cron();
    self::assertSame('paid', $this->job()['status']);
    self::assertArrayNotHasKey('fulfill', $sent);
    $name = 'marketplace_finance_reconciliation';
    $queue = $this->container->get('queue')->get($name);
    $item = $queue->claimItem();
    self::assertNotFalse($item, 'The committed payment enqueued reconciliation.');
    $worker = $this->container->get('plugin.manager.queue_worker')->createInstance($name);
    $worker->processItem($item->data);
    $queue->deleteItem($item);
    $cron();
    $cron();
    self::assertCount(1, $sent['paid']);
    self::assertCount(1, $sent['fulfill']);
    self::assertSame($buyer, $sent['paid'][0][0]);
    self::assertSame($seller, $sent['fulfill'][0][0]);
    self::assertStringContainsString('/seller/sales/' . $this->orderId, $sent['fulfill'][0][1]);
    self::assertCount(3, $this->posts);
    self::assertArrayNotHasKey('shipment_reminder', $sent);
    $this->config('marketplace_notifications.settings')->set('shipment_reminder_hours', 2)->save();
    $this->now += 7200;
    $cron();
    $cron();
    self::assertCount(1, $sent['shipment_reminder']);
    self::assertSame($seller, $sent['shipment_reminder'][0][0]);
    $order = Order::load($this->orderId);
    $account = Seller::load($this->seller)->get('user_id')->entity;
    $this->setCurrentUser($account);
    $this->container->get('marketplace_order.sales')->dispatch($account, $this->orderId,
      (int) $order->get('shipments')->target_id, 'UPS', 'FIXTURE-TRACK');
    $cron();
    $cron();
    self::assertCount(1, $sent['shipped']);
    self::assertSame($buyer, $sent['shipped'][0][0]);
    self::assertCount(1, $sent['fulfill']);
  }

  public function testExcludedRegionRemovesRate(): void {
    $this->win();
    $this->container->get('marketplace_autopay.worker')->run();
    $order = Order::load($this->orderId);
    $review = $this->container->get('marketplace_autopay.review');
    $review->assertShipping($order);
    $profile = $order->get('shipments')->entity->getShippingProfile();
    $profile->get('address')->administrative_area = 'CA';
    $profile->get('address')->postal_code = '90210';
    $profile->get('address')->locality = 'Beverly Hills';
    $profile->save();
    self::assertSame([], $this->posts);
    $this->expectException(\DomainException::class);
    $this->expectExceptionMessage('The shipping service changed.');
    $review->assertShipping($order);
  }

  public function testProxyWinner(): void {
    $this->win();
    $worker = $this->container->get('marketplace_autopay.worker');
    $worker->run();
    self::assertSame('review', $this->job()['status']);
    self::assertSame($this->now + 3600, (int) $this->job()['review_until']);
    self::assertContains('review_ready', $this->notices());
    $this->now += 3599;
    $worker->run();
    self::assertSame('review', $this->job()['status']);
    $this->now++;
    // A separate cron owner has claimed this order at the deadline.
    $other = new \Drupal\Core\Lock\DatabaseLockBackend($this->container->get('database'));
    $lock = 'marketplace_autopay.order.' . $this->orderId;
    self::assertTrue($other->acquire($lock, 300));
    $worker->run();
    self::assertSame('review', $this->job()['status']);
    self::assertSame([], $this->posts);
    $other->release($lock);
    $worker->run();
    self::assertSame('paid', $this->job()['status']);
    $worker->run();
    self::assertTrue($this->checkoutBlocked);
    self::assertCount(3, $this->posts);
    self::assertSame(2600, $this->intent['amount']);
    self::assertSame(['destination' => 'acct_grower', 'amount' => 2300], $this->intent['transfer_data']);
    self::assertSame("cus_$this->buyer", $this->intent['customer']);
    self::assertSame("pm_$this->buyer", $this->intent['payment_method']);
    self::assertSame('true', $this->posts[2][1]['off_session']);
    self::assertStringContainsString($this->intent['metadata']['marketplace_creation_key'] . '-winner-confirm', implode(' ', $this->posts[2][2]));
    $order = Order::load($this->orderId);
    self::assertSame('fulfillment', $order->getState()->getId());
    $payments = $this->entityTypeManager->getStorage('commerce_payment')->loadMultipleByOrder($order);
    self::assertCount(1, $payments);
    $payment = (int) reset($payments)->id();
    $this->setCurrentUser(Seller::load($this->seller)->get('user_id')->entity);
    self::assertFalse($this->container->get('marketplace_order.sales')->canShip($order));
    $finance = $this->container->get('marketplace_finance.stripe_reconciliation');
    self::assertSame('matched', $finance->reconcile($payment)['reconciliation_status']);
    $snapshot = $finance->reconcile($payment);
    self::assertSame(2600, (int) $snapshot['stripe_received']);
    self::assertSame(2300, (int) $snapshot['transfer_amount']);
    self::assertSame(90, (int) $snapshot['stripe_fee']);
    $reports = $this->container->get('marketplace_finance.seller_report');
    $dates = $reports->period('week');
    $totals = $reports->totals(...$dates);
    self::assertSame(2300, $totals['verified_transfers']);
    self::assertSame(500, $totals['shipment_rates']);
    self::assertSame(0, $totals['awaiting_verification']);
    $agreement = $this->container->get('marketplace_finance.transaction_manager')->loadByOrder($this->orderId);
    self::assertSame(2000, (int) $agreement['merchandise_amount']);
    self::assertSame(200, (int) $agreement['commission_amount']);
    self::assertSame(1800, (int) $agreement['seller_proceeds']);
    self::assertTrue($this->container->get('marketplace_order.sales')->canShip($order));
    self::assertSame(['bid_accepted', 'bid_accepted', 'fulfill', 'outbid', 'paid', 'published', 'review_ready', 'sold', 'won'], $this->notices());
    foreach (['marketplace_order_settlement', 'marketplace_auction_settlement', 'commerce_payment', 'marketplace_connect_payment_attempt', 'marketplace_finance_transaction', 'marketplace_finance_payment_snapshot'] as $table) {
      self::assertSame(1, (int) $this->container->get('database')->select($table)->countQuery()->execute()->fetchField());
    }
    $parcel = $order->get('shipments')->entity->getShippingProfile();
    $line = $parcel->get('address')->address_line1;
    $parcel->get('address')->address_line1 = 'Changed after collection';
    self::assertFalse($this->container->get('marketplace_order.sales')->canShip($order));
    $parcel->get('address')->address_line1 = $line;
    self::assertTrue($this->container->get('marketplace_order.sales')->canShip($order));
    $this->transfer--;
    self::assertSame('discrepancy', $finance->reconcile($payment)['reconciliation_status']);
    self::assertSame(0, $reports->totals(...$dates)['verified_transfers']);
    self::assertSame(1, $reports->totals(...$dates)['awaiting_verification']);
    $report = (new \Drupal\marketplace_autopay\Drush\Commands\WinnerCommands())->status();
    self::assertSame(1, $report['discrepancies']);
    self::assertSame(0, $report['active_sellers_without_test_account']);
    self::assertSame(1, $report['zero_balance_fulfillment_count']);
    self::assertEquals([$this->orderId], $report['oldest_zero_balance_fulfillment_ids']);
    self::assertSame(9, $report['notifications']['pending_due']);
    self::assertNull($report['notifications']['oldest_sending']);
    self::assertSame('check_reconciliation', $report['jobs'][0]['next_action']);
    self::assertFalse($this->container->get('marketplace_order.sales')->canShip($order));
    // Restore the fixture's observed transfer and finish this same sale.
    $this->transfer++;
    self::assertSame('matched', $finance->reconcile($payment)['reconciliation_status']);
    $sales = $this->container->get('marketplace_order.sales');
    $seller = Seller::load($this->seller)->get('user_id')->entity;
    $parcelId = (int) $order->get('shipments')->target_id;
    $sales->dispatch($seller, $this->orderId, $parcelId, 'UPS', 'BETA-TRACK');
    $this->container->get('module_handler')->invoke('marketplace_order', 'cron');
    $worker->run();
    $order = $this->entityTypeManager->getStorage('commerce_order')->loadUnchanged($this->orderId);
    self::assertSame('completed', $order->getState()->getId());
    self::assertSame(0, $this->container->get('marketplace_autopay.winner_report')->status()['zero_balance_fulfillment_count']);
    self::assertTrue($order->getBalance()->isZero());
    self::assertCount(1, $order->get('shipments'));
    self::assertSame('shipped', $order->get('shipments')->entity->getState()->getId());
    self::assertCount(3, $this->posts);
    self::assertSame(['bid_accepted', 'bid_accepted', 'fulfill', 'outbid', 'paid', 'published', 'review_ready', 'shipped', 'sold', 'won'], $this->notices());
    $this->setCurrentUser($order->getCustomer());
    $listing = new \Drupal\marketplace_order\Controller\AuctionWinsController();
    $row = $listing->listing()['wins']['#rows'][0];
    $items = $row[2]['data']['#items'];
    $actions = $row[3]['data']['#items'];
    self::assertSame('marketplace_notifications.contact', $actions[0]->getUrl()->getRouteName());
    self::assertSame('marketplace_order.review', $actions[1]->getUrl()->getRouteName());
    self::assertStringContainsString('UPS BETA-TRACK', implode(' ', $items));
  }

  public function testExplicitZeroTaxAndRestart(): void {
    $tax = TaxType::load('fixture');
    $config = $tax->getPluginConfiguration();
    $config['rates'][0]['percentage'] = '0.00';
    $tax->setPluginConfiguration($config)->save();
    $this->config('marketplace_autopay.settings')->set('tax_estimates.0.basis_points', 0)->save();
    $this->win();
    $worker = $this->container->get('marketplace_autopay.worker');
    $worker->run();
    self::assertSame('review', $this->job()['status']);
    $this->now += 3600;
    // Interrupt after claiming the review, before the coordinator can reserve.
    $other = new \Drupal\Core\Lock\DatabaseLockBackend($this->container->get('database'));
    $lock = 'marketplace_connect.payment_order.' . $this->orderId;
    self::assertTrue($other->acquire($lock, 300));
    $worker->run();
    self::assertSame('initiating', $this->job()['status']);
    self::assertSame('transient_error', $this->job()['reason']);
    $other->release($lock);
    $worker->run();
    self::assertSame([], $this->posts);
    $this->now += 300;
    $worker->run();
    self::assertSame('paid', $this->job()['status']);
    self::assertSame(2500, $this->intent['amount']);
    self::assertSame('0', $this->intent['metadata']['marketplace_tax']);
  }

  public function testLostCreationResponseReusesReservation(): void {
    $this->outcome = 'creation_timeout';
    $this->win();
    $worker = $this->container->get('marketplace_autopay.worker');
    $worker->run();
    $this->now += 3600;
    $worker->run();
    $attempts = $this->container->get('marketplace_connect.payment_attempt_manager');
    $reserved = $attempts->loadOutstanding($this->orderId);
    self::assertSame('preparing', $reserved['status']);
    self::assertSame('initiating', $this->job()['status']);
    self::assertCount(1, $this->posts);
    $this->now += 301;
    $worker->run();
    self::assertSame('paid', $this->job()['status']);
    self::assertCount(4, $this->posts);
    self::assertSame($this->posts[0][1], $this->posts[1][1]);
    foreach ([0, 1] as $index) {
      self::assertStringContainsString('Idempotency-Key: ' . $reserved['creation_key'], implode(' ', $this->posts[$index][2]));
    }
    self::assertSame($reserved['id'], $attempts->loadOutstanding($this->orderId)['id']);
  }

  public function testWithdrawalDuringRemotePreparation(): void {
    $this->outcome = 'withdraw';
    $this->win();
    $worker = $this->container->get('marketplace_autopay.worker');
    $worker->run();
    $this->now += 3600;
    $worker->run();
    self::assertSame('manual', $this->job()['status']);
    self::assertCount(2, $this->posts);
    self::assertSame('requires_payment_method', $this->intent['status']);
    self::assertFalse(Order::load($this->orderId)->isPaid());
  }

  public function testSellerLosesEligibilityAfterBinding(): void {
    $this->win();
    $worker = $this->container->get('marketplace_autopay.worker');
    $worker->run();
    $this->outcome = 'disable_after_binding';
    $this->now += 3600;
    $worker->run();
    $worker->run();
    self::assertSame('manual', $this->job()['status']);
    self::assertCount(2, $this->posts);
    self::assertSame('requires_payment_method', $this->intent['status']);
    self::assertFalse(Order::load($this->orderId)->isPaid());
    self::assertNotContains('fulfill', $this->notices());
  }

  public function testTimeoutAfterSuccessIsObservedOnce(): void {
    $this->outcome = 'timeout';
    $this->win('direct');
    $worker = $this->container->get('marketplace_autopay.worker');
    $worker->run();
    $this->now += 3600;
    $worker->run();
    self::assertSame('confirming', $this->job()['status']);
    self::assertSame('unknown_outcome', $this->job()['reason']);
    self::assertSame(1, (int) $this->job()['retries']);
    self::assertSame($this->now + 300, (int) $this->job()['due']);
    self::assertTrue($this->checkoutBlocked);
    $this->config('marketplace_autopay.settings')->set('automatic_charge_enabled', FALSE)->save();
    $this->config('marketplace_connect.settings')->set('payment_routing_enabled', FALSE)->save();
    $this->now += 301;
    $worker->run();
    self::assertSame('paid', $this->job()['status']);
    self::assertCount(3, $this->posts);
    self::assertTrue(Order::load($this->orderId)->isPaid());
  }

  public function testInterruptionDoesNotReplayOrUnlock(): void {
    $this->outcome = 'interrupted';
    $this->win();
    $worker = $this->container->get('marketplace_autopay.worker');
    $worker->run();
    $this->now += 3600;
    $worker->run();
    foreach (['requires_payment_method', 'processing', 'requires_action', 'canceled'] as $status) {
      $this->intent['status'] = $status;
      $this->now += 3600;
      $worker->run();
      self::assertSame('confirming', $this->job()['status']);
      self::assertSame('pi_winner', $this->job()['intent_id']);
      self::assertCount(3, $this->posts);
    }
    self::assertSame('canceled_unreleased', $this->job()['reason']);
    $this->container->get('marketplace_connect.payment_intent_cancellation_service')
      ->cancelAndRelease($this->orderId, 'pi_winner', alreadyCanceledOnly: TRUE);
    self::assertSame('manual', $this->job()['status']);
    self::assertSame('canceled', $this->job()['reason']);
    self::assertFalse(Order::load($this->orderId)->isPaid());
  }

  public static function recoveryCases(): array {
    return [['authentication_required'], ['card_declined'], ['insufficient_funds']];
  }

  #[\PHPUnit\Framework\Attributes\DataProvider('recoveryCases')]
  public function testBuyerRecoveryReusesOriginalIntent(string $outcome): void {
    $this->outcome = $outcome;
    $this->win();
    $worker = $this->container->get('marketplace_autopay.worker');
    $worker->run();
    $this->now += 3600;
    $worker->run();
    self::assertSame('manual', $this->job()['status']);
    self::assertSame($outcome !== 'authentication_required' ? 'declined' : $outcome, $this->job()['reason']);
    self::assertContains($outcome !== 'authentication_required' ? 'payment_required' : 'authenticate', $this->notices());
    self::assertNotContains('fulfill', $this->notices());
    $before = $this->posts;
    $this->config('marketplace_notifications.settings')->set('payment_reminder_hours', 2)->save();
    $delivery = $this->container->get('marketplace_notifications.delivery');
    $delivery->collectSales();
    self::assertNotContains('payment_reminder', $this->notices());
    $this->now += 7200;
    $delivery->collectSales();
    $delivery->collectSales();
    self::assertSame(1, array_count_values($this->notices())['payment_reminder']);
    self::assertSame($before, $this->posts);
    $order = Order::load($this->orderId);
    $gateway = PaymentGateway::load('fixture')->getPlugin();
    self::assertSame('pi_winner', $gateway->createPaymentIntent($order)->id);
    $this->intent = ['status' => 'succeeded', 'payment_method' => 'pm_manual',
      'amount_received' => $this->intent['amount'], 'latest_charge' => 'ch_fixture'] + $this->intent;
    self::assertSame('complete', $gateway->completeOwnedIntent($this->orderId, 'pi_winner'));
    $worker->run();
    self::assertSame('paid', $this->job()['status']);
    self::assertCount(3, $this->posts);
    self::assertTrue(Order::load($this->orderId)->isPaid());
  }

  public static function changeCases(): array {
    return [['manual'], ['withdraw'], ['address'], ['tax'], ['tax_increase'], ['card'], ['expired'], ['payouts_disabled'], ['disabled']];
  }

  #[\PHPUnit\Framework\Attributes\DataProvider('changeCases')]
  public function testReviewChangesStopCharging(string $change): void {
    $this->win('direct');
    $worker = $this->container->get('marketplace_autopay.worker');
    $worker->run();
    $enrollment = $this->container->get('marketplace_autopay.enrollment');
    switch ($change) {
      case 'manual':
        $this->container->get('module_handler')->invoke('marketplace_autopay', 'marketplace_manual_payment_start', [$this->orderId]);
        break;

      case 'withdraw':
        $enrollment->withdraw();
        break;

      case 'address':
        $profile = Profile::load($enrollment->status('active')['profile_id'])->createDuplicate();
        $profile->get('address')->address_line1 = '200 Main St';
        $profile->setDefault(TRUE)->save();
        break;

      case 'tax':
        $this->config('marketplace_autopay.settings')->set('tax_estimates', [])->save();
        break;

      case 'tax_increase':
        $tax = TaxType::load('fixture');
        $config = $tax->getPluginConfiguration();
        $config['rates'][0]['percentage'] = '0.09';
        $tax->setPluginConfiguration($config)->save();
        break;

      case 'card':
        $this->detached = TRUE;
        break;

      case 'expired':
      case 'payouts_disabled':
        $this->outcome = $change;
        break;

      case 'disabled':
        $this->config('marketplace_connect.settings')->set('payment_routing_enabled', FALSE)->save();
        break;
    }
    $this->now += 3600;
    $worker->run();
    $worker->run();
    self::assertSame('manual', $this->job()['status']);
    self::assertSame([], $this->posts);
    self::assertFalse(Order::load($this->orderId)->isPaid());
    self::assertNull($this->container->get('marketplace_connect.payment_attempt_manager')->loadOutstanding($this->orderId));
  }

}
