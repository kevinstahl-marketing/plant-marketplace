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

/**
 * Exercises real Commerce entities and locks with an in-memory Stripe transport.
 *
 * @group marketplace_connect
 */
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
    $this->installSchema('marketplace_connect', ['marketplace_connect_payment_attempt']);
    $this->installSchema('marketplace_finance', ['marketplace_finance_transaction']);
    $this->installConfig(['commerce_checkout', 'commerce_payment']);
    $this->config('marketplace_connect.settings')->set('enabled', TRUE)
      ->set('mode', 'test')->set('payment_routing_enabled', FALSE)
      ->set('gateway_id', 'another_gateway')->save();
    $this->secret = bin2hex(random_bytes(24));
    $gateway = PaymentGateway::create([
      'id' => 'fixture', 'label' => 'Fixture', 'plugin' => 'marketplace_stripe',
      'status' => FALSE, 'configuration' => [
        'mode' => 'test', 'secret_key' => 'sk_test_fixture',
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
    $attempts->bindVerifiedIntent((int) $attempt['id'], 'pi_fixture1');
    $order->setData('stripe_intent', 'pi_fixture1')
      ->setData('marketplace_payment_managed', TRUE)
      ->setData('marketplace_payment_fingerprint', $attempt['fingerprint'])->save();
    $this->intent = json_decode($attempt['request_json'], TRUE, flags: JSON_THROW_ON_ERROR) + [
      'object' => 'payment_intent', 'id' => 'pi_fixture1', 'livemode' => FALSE,
      'amount_received' => 1000, 'status' => 'succeeded', 'latest_charge' => 'ch_fixture', 'payment_method' => 'pm_fixture',
    ];
    $transport = $this->createMock(ClientInterface::class);
    $transport->method('request')->willReturnCallback(function ($method, $url) {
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
      return [json_encode($response, JSON_THROW_ON_ERROR), 200, []];
    });
    ApiRequestor::setHttpClient($transport);
  }

  protected function tearDown(): void {
    ApiRequestor::setHttpClient(NULL);
    parent::tearDown();
  }

  private function notify(string $type = 'payment_intent.succeeded', ?string $key = NULL, ?int $orderId = NULL, ?MarketplaceStripeGateway $listener = NULL): int {
    $body = json_encode(['type' => $type, 'object' => 'event', 'id' => 'evt_fixture', 'livemode' => FALSE,
      'data' => ['object' => ['id' => 'pi_fixture1', 'object' => 'payment_intent',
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

  public function testReturnFirst(): void {
    $this->browserReturn();
    self::assertSame(200, $this->notify());
    self::assertSame(200, $this->notify('payment_intent.payment_failed'));
    $this->assertSettlement(TRUE);
  }

  public function testWebhookRecovery(): void {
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
