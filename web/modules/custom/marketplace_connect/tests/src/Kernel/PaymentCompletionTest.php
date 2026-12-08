<?php

declare(strict_types=1);

namespace Drupal\Tests\marketplace_connect\Kernel;

use Drupal\commerce\Response\NeedsRedirectException;
use Drupal\commerce_order\Entity\{Order, OrderItem, OrderItemType, OrderType};
use Drupal\commerce_payment\Entity\PaymentGateway;
use Drupal\commerce_price\Price;
use Drupal\marketplace_connect\Plugin\Commerce\PaymentGateway\MarketplaceStripeGateway;
use Drupal\marketplace_connect\ValueObject\PaymentRoutingPlan;
use Drupal\marketplace_finance\ValueObject\PaymentAllocation;
use Drupal\Tests\commerce_order\Kernel\OrderKernelTestBase;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;
use Symfony\Component\HttpFoundation\Request;
use PHPUnit\Framework\Attributes\Group;

/**
 * Exercises real Commerce entities and locks with an in-memory Stripe transport.
 */
#[Group('marketplace_connect')]
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
#[\PHPUnit\Framework\Attributes\PreserveGlobalState(FALSE)]
final class PaymentCompletionTest extends OrderKernelTestBase {

  protected static $modules = [
    'commerce_cart', 'commerce_checkout', 'commerce_payment', 'commerce_stripe',
    'marketplace_seller', 'marketplace_connect', 'marketplace_finance',
  ];

  private MarketplaceStripeGateway $gateway;
  private int $orderId;
  private array $intent;
  private string $secret;
  private int $transferAmount = 900;
  private bool $unavailable = FALSE;

  public function register(\Drupal\Core\DependencyInjection\ContainerBuilder $container) {
    parent::register($container);
    $container->register('lock', \Drupal\Core\Lock\DatabaseLockBackend::class)
      ->addArgument(new \Symfony\Component\DependencyInjection\Reference('database'));
  }

  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('commerce_payment');
    $this->installEntitySchema('commerce_payment_method');
    $this->installSchema('marketplace_connect', ['marketplace_connect_payment_attempt', 'marketplace_connect_refund_proposal']);
    $this->installSchema('marketplace_finance', ['marketplace_finance_transaction', 'marketplace_finance_payment_snapshot']);
    $this->installConfig(['commerce_checkout', 'commerce_payment']);
    $this->config('marketplace_connect.settings')->set('enabled', TRUE)
      ->set('mode', 'test')->set('payment_routing_enabled', FALSE)
      ->set('gateway_id', 'another_gateway')->save();
    $this->secret = bin2hex(random_bytes(24));
    $gateway = PaymentGateway::create([
      'id' => 'fixture', 'label' => 'Fixture', 'plugin' => 'marketplace_stripe',
      'status' => FALSE, 'configuration' => [
        'mode' => 'test', 'secret_key' => 'sk_test_fixture', 'publishable_key' => 'pk_test_fixture',
        'webhook_signing_secret' => $this->secret,
      ],
    ]);
    $gateway->save();
    $this->gateway = $gateway->getPlugin();
    OrderType::create(['id' => 'auction_order', 'label' => 'Fixture', 'workflow' => 'order_default'])->save();
    OrderItemType::create(['id' => 'auction_purchase', 'label' => 'Fixture', 'orderType' => 'auction_order'])->save();
    $item = OrderItem::create(['type' => 'auction_purchase', 'quantity' => 1, 'unit_price' => new Price('10', 'USD')]);
    $item->save();
    $order = Order::create([
      'type' => 'auction_order', 'store_id' => $this->store, 'uid' => $this->createUser(),
      'order_items' => [$item], 'payment_gateway' => $gateway,
      'checkout_flow' => 'default', 'checkout_step' => 'review',
    ]);
    $order->save();
    $this->orderId = (int) $order->id();
    $agreement = $this->container->get('database')->insert('marketplace_finance_transaction')->fields([
      'auction_id' => 1, 'settlement_id' => 1, 'seller_id' => 1, 'buyer_id' => $order->getCustomerId(),
      'order_id' => $this->orderId, 'currency' => 'USD', 'merchandise_amount' => 1000,
      'commission_bps' => 1000, 'commission_amount' => 100, 'seller_proceeds' => 900,
      'commission_source' => 'fixture', 'created' => time(),
    ])->execute();
    $plan = new PaymentRoutingPlan($this->orderId, (int) $agreement, 1, 'acct_platform', 'acct_seller',
      'fixture', 'test', new PaymentAllocation('USD', 1000, 0, 0, 100, 900, 1000));
    $attempts = $this->container->get('marketplace_connect.payment_attempt_manager');
    $attempt = $attempts->reserve($plan);
    $this->intent = json_decode($attempt['request_json'], TRUE, flags: JSON_THROW_ON_ERROR) + [
      'object' => 'payment_intent', 'id' => 'pi_fixture1', 'livemode' => FALSE,
      'amount_received' => 1000, 'status' => 'succeeded', 'latest_charge' => 'ch_fixture', 'payment_method' => 'pm_fixture',
    ];
    $transport = $this->createMock(ClientInterface::class);
    $transport->method('request')->willReturnCallback(function ($method, $url, $headers, $params) {
      self::assertSame('get', $method);
      if ($this->unavailable) {
        throw new \Stripe\Exception\ApiConnectionException('Simulated outage');
      }
      $response = match (parse_url($url, PHP_URL_PATH)) {
        '/v1/account' => ['object' => 'account', 'id' => 'acct_platform'],
        '/v1/payment_intents/pi_fixture1' => $this->intent,
        '/v1/charges/ch_fixture' => ['object' => 'charge', 'id' => 'ch_fixture', 'payment_intent' => 'pi_fixture1',
          'livemode' => FALSE, 'paid' => TRUE, 'captured' => TRUE, 'amount' => 1000, 'amount_refunded' => 0,
          'currency' => 'usd', 'disputed' => FALSE],
      };
      if (!empty($params['expand'])) {
        $response['latest_charge'] = [
          'object' => 'charge', 'id' => 'ch_fixture', 'currency' => 'usd', 'paid' => TRUE,
          'captured' => TRUE, 'disputed' => FALSE, 'amount_refunded' => 0, 'payment_intent' => 'pi_fixture1',
          'transfer' => ['object' => 'transfer', 'id' => 'tr_fixture', 'destination' => 'acct_seller',
            'source_transaction' => 'ch_fixture', 'amount' => $this->transferAmount, 'currency' => 'usd',
            'livemode' => FALSE, 'amount_reversed' => 0],
          'balance_transaction' => ['object' => 'balance_transaction', 'id' => 'txn_fixture', 'amount' => 1000,
            'fee' => 60, 'net' => 940, 'currency' => 'usd', 'status' => 'available'],
        ];
      }
      return [json_encode($response, JSON_THROW_ON_ERROR), 200, []];
    });
    ApiRequestor::setHttpClient($transport);
  }

  private function bindFixture(bool $attach = TRUE): void {
    $attempts = $this->container->get('marketplace_connect.payment_attempt_manager');
    $attempt = $attempts->loadOutstanding($this->orderId);
    $order = Order::load($this->orderId);
    $attempts->bindVerifiedIntent((int) $attempt['id'], 'pi_fixture1');
    if (!$attach) {
      return;
    }
    $order->setData('stripe_intent', 'pi_fixture1')
      ->setData('marketplace_payment_managed', TRUE)
      ->setData('marketplace_payment_fingerprint', $attempt['fingerprint'])->save();
  }

  public function testAuctionGatewaySelectionAndStaleInitiation(): void {
    $native = PaymentGateway::create(['id' => 'native', 'label' => 'Native', 'plugin' => 'stripe_payment_element',
      'status' => TRUE, 'configuration' => ['mode' => 'test', 'secret_key' => 'sk_test_fixture']]);
    $native->save();
    $order = Order::load($this->orderId);
    $ordinary = Order::create(['type' => 'default', 'store_id' => $this->store]);
    $storage = $this->container->get('entity_type.manager')->getStorage('commerce_payment_gateway');
    $offered = static fn ($o) => array_keys($storage->loadMultipleForOrder($o));
    self::assertSame([], $offered($order));
    self::assertContains('native', $offered($ordinary));
    $settings = $this->config('marketplace_connect.settings');
    $settings->set('payment_routing_enabled', TRUE)->set('gateway_id', 'fixture')->save();
    self::assertSame([], $offered($order));
    $gateway = PaymentGateway::load('fixture');
    $gateway->enable()->save();
    self::assertSame(['fixture'], $offered($order));
    $config = $gateway->getPluginConfiguration();
    $config['webhook_signing_secret'] = '';
    $gateway->setPluginConfiguration($config)->save();
    self::assertSame([], $offered($order));
    self::assertContains('native', $offered($ordinary));

    $dispatcher = $this->container->get('event_dispatcher');
    foreach ([TRUE, FALSE] as $routing) {
      $settings->set('payment_routing_enabled', $routing)->save();
      $event = new \Drupal\commerce_stripe\Event\PaymentIntentCreateEvent($ordinary, []);
      $dispatcher->dispatch($event, \Drupal\commerce_stripe\Event\StripeEvents::PAYMENT_INTENT_CREATE);
      try {
        $dispatcher->dispatch(new \Drupal\commerce_stripe\Event\PaymentIntentCreateEvent($order, []),
          \Drupal\commerce_stripe\Event\StripeEvents::PAYMENT_INTENT_CREATE);
        self::fail('Native auction intent creation was accepted.');
      }
      catch (\DomainException $e) {
        self::assertStringContainsString('require the marketplace', $e->getMessage());
      }
    }
    // A stale checkout may still hold the previously selected ordinary gateway.
    $order->set('payment_gateway', $native)->setData('stripe_intent', 'pi_stale');
    $flow = $order->get('checkout_flow')->entity->getPlugin()->setOrder($order);
    $form = ['actions' => ['next' => []]];
    $pane = $flow->getPane('stripe_review')->buildPaneForm([], new \Drupal\Core\Form\FormState(), $form);
    self::assertArrayHasKey('marketplace_payment_notice', $pane);
    self::assertTrue($form['actions']['next']['#disabled']);
    self::assertArrayNotHasKey('#attached', $pane);

    $payment = \Drupal\commerce_payment\Entity\Payment::create(['order_id' => $order->id(),
      'amount' => $order->getBalance(), 'payment_gateway' => 'native']);
    $this->expectException(\Drupal\commerce_payment\Exception\PaymentGatewayException::class);
    $native->getPlugin()->createPayment($payment);
  }

  public function testNativeInFlightSettlement(): void {
    $gateway = PaymentGateway::create(['id' => 'native', 'label' => 'Native', 'plugin' => 'stripe_payment_element',
      'status' => TRUE, 'configuration' => ['mode' => 'test', 'secret_key' => 'sk_test_fixture']]);
    $gateway->save();
    $item = OrderItem::create(['type' => 'auction_purchase', 'quantity' => 1, 'unit_price' => new Price('10', 'USD')]);
    $item->save();
    $order = Order::create(['type' => 'auction_order', 'store_id' => $this->store, 'uid' => $this->createUser(),
      'order_items' => [$item], 'checkout_flow' => 'default', 'checkout_step' => 'review']);
    $order->set('payment_gateway', $gateway)->setData('stripe_intent', 'pi_legacy')->save();
    $method = \Drupal\commerce_payment\Entity\PaymentMethod::create(['type' => 'stripe_default',
      'payment_gateway' => 'native', 'remote_id' => 'pm_fixture', 'uid' => $order->getCustomerId()]);
    $method->save();
    $payment = \Drupal\commerce_payment\Entity\Payment::create(['order_id' => $order->id(),
      'payment_gateway' => 'native', 'amount' => $order->getBalance(), 'payment_method' => $method]);
    $intent = ['id' => 'pi_legacy', 'object' => 'payment_intent', 'amount' => 1000, 'amount_received' => 1000,
      'currency' => 'usd', 'livemode' => FALSE, 'capture_method' => 'automatic', 'latest_charge' => 'ch_fixture',
      'metadata' => ['order_id' => (string) $order->id()], 'status' => 'requires_confirmation'];
    $transport = $this->createMock(ClientInterface::class);
    $transport->method('request')->willReturnCallback(function ($verb, $url, $headers, $params) use (&$intent) {
      self::assertSame('/v1/payment_intents/pi_legacy', parse_url($url, PHP_URL_PATH));
      if ($verb !== 'get') {
        self::assertSame('post', $verb);
        self::assertSame(['metadata'], array_keys($params));
      }
      return [json_encode($intent, JSON_THROW_ON_ERROR), 200, []];
    });
    ApiRequestor::setHttpClient($transport);
    try {
      $gateway->getPlugin()->createPayment($payment);
      self::fail('Native settlement tried to initiate confirmation.');
    }
    catch (\Drupal\commerce_payment\Exception\PaymentGatewayException $e) {
      self::assertTrue($payment->isNew());
    }
    $intent['status'] = 'succeeded';
    $gateway->getPlugin()->createPayment($payment);
    self::assertSame('completed', $payment->getState()->getId());
    self::assertSame('pi_legacy', $payment->getRemoteId());
  }

  public function testDisabledRoutingPreparingRecovery(): void {
    $coordinator = $this->container->get('marketplace_connect.payment_coordinator');
    $this->intent['amount'] = 999;
    try {
      $coordinator->recoverPreparing($this->orderId, 'pi_fixture1');
      self::fail('Accepted a different amount.');
    }
    catch (\RuntimeException $e) {
      self::assertStringContainsString('consistency', $e->getMessage());
    }
    $this->intent['amount'] = 1000;
    $attempt = $coordinator->recoverPreparing($this->orderId, 'pi_fixture1');
    self::assertSame('active', $attempt['status']);
    self::assertSame(200, $this->notify());
    $this->assertSettlement(TRUE);
  }

  public function testSuccessfulBoundButUnattached(): void {
    $this->bindFixture(FALSE);
    $this->intent['transfer_data']['destination'] = 'acct_wrong';
    self::assertSame(503, $this->notify());
    self::assertNull(Order::load($this->orderId)->getData('stripe_intent'));
    $this->intent['transfer_data']['destination'] = 'acct_seller';
    self::assertSame('complete', $this->gateway->completeOwnedIntent($this->orderId, 'pi_fixture1'));
    self::assertSame(200, $this->notify());
    $this->assertSettlement(TRUE);
  }

  protected function tearDown(): void {
    ApiRequestor::setHttpClient(NULL);
    parent::tearDown();
  }

  private function notify(string $type = 'payment_intent.succeeded', ?string $key = NULL, ?int $orderId = NULL, ?MarketplaceStripeGateway $listener = NULL, string $intentId = 'pi_fixture1'): int {
    $body = json_encode(['type' => $type, 'object' => 'event', 'id' => 'evt_fixture', 'livemode' => FALSE,
      'data' => ['object' => ['id' => $intentId, 'object' => 'payment_intent',
        'metadata' => ['marketplace_order_id' => (string) ($orderId ?? $this->orderId)]]]], JSON_THROW_ON_ERROR);
    $request = Request::create('/', 'POST', content: $body);
    $ts = time();
    if ($key !== '') {
      $mac = hash_hmac('sha256', "$ts.$body", $key ?? $this->secret);
      $request->headers->set('Stripe-Signature', "t=$ts,v1=$mac");
    }
    return ($listener ?? $this->gateway)->onNotify($request)->getStatusCode();
  }

  private function browserReturn(): void {
    $storage = $this->container->get('entity_type.manager')->getStorage('commerce_order');
    $order = $storage->loadForUpdate($this->orderId);
    try {
      $this->gateway->onReturn($order, Request::create('/', 'GET', ['payment_intent' => 'pi_fixture1']));
      self::fail('Expected checkout redirect.');
    }
    catch (NeedsRedirectException $e) {
      self::assertStringContainsString('/complete', $e->getResponse()->getTargetUrl());
    }
    finally {
      $storage->releaseLock($this->orderId);
    }
  }

  private function assertSettlement(bool $paid): void {
    $order = Order::load($this->orderId);
    $payments = $this->container->get('entity_type.manager')->getStorage('commerce_payment')->loadMultipleByOrder($order);
    self::assertCount((int) $paid, $payments);
    self::assertSame($paid, $order->getBalance()->isZero());
    $attempt = $this->container->get('marketplace_connect.payment_attempt_manager')->loadOutstanding($this->orderId);
    self::assertSame($paid ? 'settled' : 'active', $attempt['status']);
    self::assertSame(900, (int) $attempt['seller_proceeds']);
    if ($paid) {
      self::assertSame('completed', reset($payments)->getState()->getId());
      self::assertSame('complete', $order->get('checkout_step')->value);
    }
  }

  public function testOverlappingReturnAndNotification(): void {
    $this->bindFixture();
    // Give the listener its own request-scoped storage and lock owner. Yield
    // exactly when Commerce observes the browser's database semaphore.
    $manager = $this->container->get('entity_type.manager');
    $orders = $manager->getStorage('commerce_order');
    $listenerOrders = clone $orders;
    $backend = new class($this->container->get('database')) extends \Drupal\Core\Lock\DatabaseLockBackend {
      public function wait($name, $delay = 30) {
        \Fiber::suspend($name);
        return !$this->lockMayBeAvailable($name);
      }
    };
    (new \ReflectionProperty($listenerOrders, 'lockBackend'))->setValue($listenerOrders, $backend);
    $listenerManager = $this->createMock(\Drupal\Core\Entity\EntityTypeManagerInterface::class);
    $listenerManager->method('getStorage')->with('commerce_order')->willReturn($listenerOrders);
    $listener = clone $this->gateway;
    (new \ReflectionProperty($listener, 'entityTypeManager'))->setValue($listener, $listenerManager);
    $notification = new \Fiber(fn () => $this->notify(listener: $listener));

    $order = $orders->loadForUpdate($this->orderId);
    try {
      self::assertSame('commerce_order_update:' . $this->orderId, $notification->start());
      $this->gateway->onReturn($order, Request::create('/', 'GET', ['payment_intent' => 'pi_fixture1']));
      self::fail('Expected checkout redirect.');
    }
    catch (NeedsRedirectException $e) {
      self::assertStringContainsString('/complete', $e->getResponse()->getTargetUrl());
    }
    finally {
      $orders->releaseLock($this->orderId);
    }
    // Entity storage also yields to batch loads when called in a Fiber.
    while ($notification->isSuspended()) {
      $notification->resume();
    }
    self::assertSame(200, $notification->getReturn());
    $this->assertSettlement(TRUE);
  }

  public function testReleaseRequiresVerifiedCancellation(): void {
    $this->bindFixture();
    $service = $this->container->get('marketplace_connect.payment_intent_cancellation_service');
    $this->intent['status'] = 'requires_payment_method';
    $this->intent['amount_received'] = 0;
    try {
      $service->cancelAndRelease($this->orderId, 'pi_fixture1', alreadyCanceledOnly: TRUE);
      self::fail('Reusable intent released.');
    }
    catch (\DomainException $e) {
      self::assertStringContainsString('manual resolution', $e->getMessage());
    }
    $this->assertSettlement(FALSE);
    $this->intent['status'] = 'canceled';
    $result = $service->cancelAndRelease($this->orderId, 'pi_fixture1', alreadyCanceledOnly: TRUE);
    self::assertSame('canceled', $result['status']);
    self::assertNull($result['active_order_id']);
    self::assertNull(Order::load($this->orderId)->getData('stripe_intent'));
  }

  public function testAmbiguousCreation(): void {
    $this->bindFixture();
    $this->config('marketplace_connect.settings')->set('gateway_id', 'fixture')
      ->set('payment_routing_enabled', TRUE)->save();
    $gateway = PaymentGateway::load('fixture');
    $gateway->enable()->save();
    $manager = $this->container->get('marketplace_connect.payment_attempt_manager');
    $plan = new PaymentRoutingPlan(999, 888, 1, 'acct_platform', 'acct_seller',
      'fixture', 'test', new PaymentAllocation('USD', 1000, 0, 0, 100, 900, 1000));
    $attempt = $manager->reserve($plan);
    $expected = json_decode($attempt['request_json'], TRUE, flags: JSON_THROW_ON_ERROR);
    $remote = $expected + ['id' => 'pi_recovered', 'object' => 'payment_intent',
      'livemode' => FALSE, 'status' => 'requires_payment_method'];
    $posts = 0;
    $transport = $this->createMock(ClientInterface::class);
    $transport->method('request')->willReturnCallback(function ($method, $url, $headers, $params) use ($attempt, $expected, $remote, &$posts) {
      if ($method === 'post') {
        self::assertSame('/v1/payment_intents', parse_url($url, PHP_URL_PATH));
        self::assertSame(array_replace($expected, ['confirm' => 'false']), $params);
        self::assertContains('Idempotency-Key: ' . $attempt['creation_key'], $headers);
        if (++$posts === 1) {
          throw new \Stripe\Exception\ApiConnectionException('Simulated lost response');
        }
      }
      $body = str_ends_with($url, '/v1/account') ? ['object' => 'account', 'id' => 'acct_platform'] : $remote;
      return [json_encode($body, JSON_THROW_ON_ERROR), 200, []];
    });
    ApiRequestor::setHttpClient($transport);
    $executor = $this->container->get('marketplace_connect.payment_attempt_executor');
    $id = (int) $attempt['id'];
    try {
      $executor->execute($id);
      self::fail('Expected ambiguous creation.');
    }
    catch (\Stripe\Exception\ApiConnectionException) {
      self::assertSame('preparing', $manager->load($id)['status']);
    }
    self::assertSame('pi_recovered', $executor->execute($id)['intent_id']);
    $this->container->get('database')->update('marketplace_connect_payment_attempt')
      ->fields(['created' => time() - 7200])->condition('id', $id)->execute();
    try {
      $executor->execute($id);
      self::fail('Stale creation key replayed.');
    }
    catch (\DomainException $e) {
      self::assertStringContainsString('manual recovery', $e->getMessage());
    }
    self::assertSame('pi_recovered', $executor->execute($id, 'pi_recovered')['intent_id']);
    self::assertSame(2, $posts);
  }

  public function testOperatorRecovery(): void {
    $commands = new \Drupal\marketplace_connect\Drush\Commands\MarketplacePaymentCommands();
    $this->container->get('current_user')->setAccount(new \Drupal\Core\Session\AnonymousUserSession());
    $before = $commands->status($this->orderId)->getArrayCopy();
    self::assertSame('preparing', $before['reservation_state']);
    try {
      $commands->recover($this->orderId, 'pi_fixture1');
      self::fail('Anonymous operator could recover payment.');
    }
    catch (\Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException) {
      self::assertSame($before, $commands->status($this->orderId)->getArrayCopy());
    }
    $actor = $this->createUser(['recover marketplace payments']);
    $this->container->get('current_user')->setAccount($actor);
    $commands->recover($this->orderId, 'pi_fixture1');
    $commands->recover($this->orderId, 'pi_fixture1');
    self::assertSame(1, $commands->status($this->orderId)->getArrayCopy()['payment_count']);
    $this->assertSettlement(TRUE);
  }

  public function testReconciliationScanAndRetry(): void {
    $this->bindFixture();
    self::assertSame(200, $this->notify());
    $db = $this->container->get('database');
    $row = $db->select('commerce_payment', 'p')->fields('p')->execute()->fetchAssoc();
    $first = (int) $row['payment_id'];
    unset($row['payment_id']);
    for ($i = 1; $i <= 50; $i++) {
      $row['uuid'] = $this->container->get('uuid')->generate();
      $row['remote_id'] = 'pi_scan' . $i;
      $last = (int) $db->insert('commerce_payment')->fields($row)->execute();
    }
    $queue = \Drupal::queue('marketplace_finance_reconciliation');
    // Drain the payment insert notification before exercising the cron scan.
    $queue->deleteItem($queue->claimItem());
    marketplace_finance_cron();
    self::assertSame(50, (int) $queue->numberOfItems());
    $item = $queue->claimItem();
    self::assertSame($first, $item->data['payment_id']);
    $worker = $this->container->get('plugin.manager.queue_worker')->createInstance('marketplace_finance_reconciliation');
    $this->unavailable = TRUE;
    for ($i = 0; $i < 2; $i++) {
      try {
        $worker->processItem($item->data);
        self::fail('Expected delayed reconciliation.');
      }
      catch (\Drupal\Core\Queue\DelayedRequeueException $e) {
        self::assertSame(300, $e->getDelay());
      }
      marketplace_finance_cron();
      self::assertSame(50, (int) $queue->numberOfItems());
    }
    $item->data['retry_until'] = 0;
    $worker->processItem($item->data);
    $queue->deleteItem($item);
    while ($item = $queue->claimItem()) {
      $queue->deleteItem($item);
    }
    marketplace_finance_cron();
    self::assertSame(1, (int) $queue->numberOfItems());
    $item = $queue->claimItem();
    self::assertSame($last, $item->data['payment_id']);
    $queue->deleteItem($item);
    marketplace_finance_cron();
    self::assertSame(0, (int) $queue->numberOfItems());
    self::assertSame(0, $this->container->get('state')->get('marketplace_finance.scan_cursor'));
  }

  public function testInterruptedCompletion(): void {
    $this->bindFixture();
    $dispatcher = $this->container->get('event_dispatcher');
    $interrupt = static function (): void {
      throw new \RuntimeException('Simulate local payment insert interruption.');
    };
    $event = \Drupal\commerce_payment\Event\PaymentEvents::PAYMENT_INSERT;
    $dispatcher->addListener($event, $interrupt);
    self::assertSame(503, $this->notify());
    $this->assertSettlement(FALSE);
    $dispatcher->removeListener($event, $interrupt);
    self::assertSame(200, $this->notify());
    $this->assertSettlement(TRUE);
  }

  public function testReconciliationAndRefundPlanning(): void {
    $this->bindFixture();
    self::assertSame(200, $this->notify());
    $payment = $this->container->get('entity_type.manager')->getStorage('commerce_payment')
      ->loadByProperties(['order_id' => $this->orderId]);
    $id = (int) reset($payment)->id();
    self::assertFalse($this->gateway->canRefundPayment(reset($payment)));
    $manager = $this->container->get('marketplace_finance.stripe_reconciliation');
    $this->transferAmount = 899;
    self::assertSame('discrepancy', $manager->reconcile($id)['reconciliation_status']);
    $this->transferAmount = 900;
    $snapshot = $manager->reconcile($id);
    self::assertSame('matched', $snapshot['reconciliation_status']);
    self::assertEquals($snapshot['id'], $manager->reconcile($id)['id']);
    $proposals = $this->container->get('marketplace_connect.refund_proposals');
    $key = $this->container->get('uuid')->generate();
    $this->container->get('current_user')->setAccount(new \Drupal\Core\Session\AnonymousUserSession());
    try {
      $proposals->propose($id, $key, 'fixture', 400, 0, 0, 360, 40);
      self::fail('Anonymous proposal accepted.');
    }
    catch (\Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException) {
    }
    $user = $this->createUser(['plan marketplace refunds']);
    $this->container->get('current_user')->setAccount($user);
    $first = $proposals->propose($id, $key, 'fixture', 400, 0, 0, 360, 40);
    self::assertSame($first, $proposals->propose($id, $key, 'fixture', 400, 0, 0, 360, 40));
    try {
      $proposals->propose($id, $key, 'different request', 399, 0, 0, 360, 39);
      self::fail('Conflicting idempotency key accepted.');
    }
    catch (\DomainException $e) {
      self::assertStringContainsString('different proposal', $e->getMessage());
    }
    $second = $proposals->propose($id, $this->container->get('uuid')->generate(), 'remainder', 600, 0, 0, 540, 60);
    self::assertNotSame($first, $second);
    try {
      $proposals->propose($id, $this->container->get('uuid')->generate(), 'excess', 1, 0, 0, 1, 0);
      self::fail('Excess proposal accepted.');
    }
    catch (\DomainException $e) {
      self::assertStringContainsString('exceed', $e->getMessage());
    }
    $proposals->withdraw($first);
    $proposals->withdraw($second);
    $proposals->propose($id, $this->container->get('uuid')->generate(), 'full', 1000, 0, 0, 900, 100);
    $this->assertSettlement(TRUE);
  }

  public function testReturnFirst(): void {
    $this->bindFixture();
    $this->browserReturn();
    self::assertSame(200, $this->notify());
    self::assertSame(200, $this->notify('payment_intent.payment_failed'));
    $this->assertSettlement(TRUE);
  }

  public function testWebhookRecovery(): void {
    $this->bindFixture();
    self::assertSame(400, $this->notify(key: ''));
    self::assertSame(400, $this->notify(key: 'incorrect'));
    self::assertSame(200, $this->notify(orderId: $this->orderId + 1));
    // Hold the same durable lock as an independent completion request.
    $other = new \Drupal\Core\Lock\DatabaseLockBackend($this->container->get('database'));
    $name = 'marketplace_connect.payment_order.' . $this->orderId;
    self::assertTrue($other->acquire($name));
    try {
      self::assertSame(503, $this->notify());
      $this->assertSettlement(FALSE);
    }
    finally {
      $other->release($name);
    }
    self::assertSame(200, $this->notify(intentId: 'pi_unrelated'));
    $this->unavailable = TRUE;
    self::assertSame(503, $this->notify());
    $this->unavailable = FALSE;
    foreach (['amount' => 900, 'currency' => 'eur', 'transfer_data' => ['destination' => 'acct_other', 'amount' => 900],
      'metadata' => [], 'status' => 'requires_payment_method'] as $field => $wrong) {
      $original = $this->intent[$field];
      $this->intent[$field] = $wrong;
      self::assertSame(503, $this->notify());
      $this->intent[$field] = $original;
    }
    $this->assertSettlement(FALSE);
    self::assertSame(200, $this->notify());
    $this->browserReturn();
    self::assertSame(200, $this->notify());
    $this->assertSettlement(TRUE);
  }

}
