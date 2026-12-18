<?php

declare(strict_types=1);

namespace Drupal\Tests\marketplace_autopay\Kernel;

use Drupal\commerce_payment\Entity\PaymentGateway;
use Drupal\profile\Entity\Profile;
use Drupal\Tests\marketplace_order\Kernel\SaleKernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;

/**
 * Exercises the two hosted setup requests and the resulting consent history.
 */
#[Group('marketplace_autopay')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(FALSE)]
final class BuyerEnrollmentTest extends SaleKernelTestBase {

  protected static $modules = ['marketplace_connect', 'commerce_tax', 'marketplace_autopay'];

  protected function tearDown(): void {
    ApiRequestor::setHttpClient(NULL);
    parent::tearDown();
  }

  public function testHostedSetupAndReplacement(): void {
    $this->installSchema('marketplace_autopay', ['marketplace_autopay_consent']);
    $this->installConfig(['commerce_shipping', 'commerce_payment', 'marketplace_autopay']);
    $this->container->get('router.builder')->rebuild();
    $this->config('system.site')->set('uuid', $this->container->get('uuid')->generate())->save();
    $this->config('marketplace_order.settings')->set('store_uuid', $this->store->uuid())->save();
    $this->config('marketplace_connect.settings')->set('enabled', TRUE)->set('mode', 'test')->set('gateway_id', 'fixture')->save();
    $this->config('marketplace_autopay.settings')->set('enrollment_enabled', TRUE)->save();
    PaymentGateway::create([
      'id' => 'fixture', 'label' => 'Test', 'plugin' => 'marketplace_stripe', 'status' => TRUE,
      'configuration' => ['mode' => 'test', 'secret_key' => 'sk_test_fixture', 'publishable_key' => 'pk_test_fixture'],
    ])->save();
    $buyer = $this->createUser(['place marketplace bids']);
    $other = $this->createUser(['place marketplace bids']);
    $profiles = [];
    foreach ([$buyer, $other] as $owner) {
      $profile = Profile::create(['type' => 'customer', 'uid' => $owner->id(), 'address' => [
        'country_code' => 'US', 'administrative_area' => 'WI', 'postal_code' => '53703',
        'locality' => 'Madison', 'address_line1' => '100 Main St', 'given_name' => 'Casey', 'family_name' => 'Buyer',
      ]]);
      $profile->save();
      $profiles[] = (int) $profile->id();
    }
    $this->setCurrentUser($buyer);
    $service = $this->container->get('marketplace_autopay.enrollment');
    $uid = (string) $buyer->id();
    $sessionNumber = 0;
    $customerCount = 0;
    $cardOwner = 'cus_buyer';
    $metadata = [];
    $transport = $this->createMock(ClientInterface::class);
    $transport->method('request')->willReturnCallback(function ($verb, $url, $headers, $params) use ($uid, &$metadata, &$sessionNumber, &$customerCount, &$cardOwner) {
      $path = parse_url($url, PHP_URL_PATH);
      if ($path === '/v1/account' && $verb === 'get') {
        $object = ['object' => 'account', 'id' => 'acct_test'];
      }
      elseif ($path === '/v1/customers' && $verb === 'post') {
        $customerCount++;
        $metadata = $params['metadata'];
        self::assertSame($uid, $metadata['marketplace_buyer_id']);
        $object = ['object' => 'customer', 'id' => 'cus_buyer', 'metadata' => $metadata];
      }
      elseif ($path === '/v1/customers/cus_buyer' && $verb === 'get') {
        $object = ['object' => 'customer', 'id' => 'cus_buyer', 'metadata' => $metadata];
      }
      elseif ($path === '/v1/checkout/sessions' && $verb === 'post') {
        self::assertSame('setup', $params['mode']);
        self::assertSame('cus_buyer', $params['customer']);
        self::assertSame($metadata, $params['setup_intent_data']['metadata']);
        $sessionNumber++;
        $object = ['object' => 'checkout.session', 'id' => "cs_$sessionNumber", 'customer' => 'cus_buyer', 'url' => 'https://checkout.stripe.com/setup'];
      }
      elseif ($path === "/v1/checkout/sessions/cs_$sessionNumber" && $verb === 'get') {
        $object = ['object' => 'checkout.session', 'id' => "cs_$sessionNumber", 'customer' => 'cus_buyer', 'mode' => 'setup',
          'client_reference_id' => $uid, 'status' => 'complete', 'setup_intent' => "seti_$sessionNumber"];
      }
      elseif ($path === "/v1/setup_intents/seti_$sessionNumber" && $verb === 'get') {
        $object = ['object' => 'setup_intent', 'id' => "seti_$sessionNumber", 'customer' => 'cus_buyer', 'metadata' => $metadata,
          'status' => 'succeeded', 'usage' => 'off_session', 'payment_method' => "pm_$sessionNumber"];
      }
      elseif ($path === "/v1/payment_methods/pm_$sessionNumber" && $verb === 'get') {
        $object = ['object' => 'payment_method', 'id' => "pm_$sessionNumber", 'customer' => $cardOwner, 'type' => 'card',
          'card' => ['exp_month' => 12, 'exp_year' => (int) gmdate('Y') + 2]];
      }
      else {
        self::fail("Unexpected local Stripe fixture request $verb $path");
      }
      return [json_encode($object + ['livemode' => FALSE], JSON_THROW_ON_ERROR), 200, []];
    });
    ApiRequestor::setHttpClient($transport);

    try {
      $service->start(TRUE, $profiles[1]);
      self::fail('Another buyer’s billing address was accepted.');
    }
    catch (\DomainException $e) {
      self::assertStringContainsString('billing address', $e->getMessage());
    }
    self::assertSame(0, $customerCount);
    self::assertSame('https://checkout.stripe.com/setup', $service->start(TRUE, $profiles[0]));
    $first = (int) $service->status('pending')['id'];
    $this->setCurrentUser($other);
    self::assertNull($service->status('pending'));
    try {
      $service->finish($first);
      self::fail('Another buyer completed setup.');
    }
    catch (\DomainException $e) {
      self::assertStringContainsString('Start a new card setup', $e->getMessage());
    }
    $this->setCurrentUser($buyer);
    $service->finish($first);
    self::assertSame($first, $service->verifyBidder((int) $buyer->id()));
    $service->start(TRUE, $profiles[0]);
    $second = (int) $service->status('pending')['id'];
    $cardOwner = 'cus_foreign';
    try {
      $service->finish($second);
      self::fail('A card attached to another customer was accepted.');
    }
    catch (\DomainException $e) {
      self::assertSame($first, (int) $service->status('active')['id']);
    }
    $cardOwner = 'cus_buyer';
    $service->finish($second);
    self::assertSame(1, $customerCount);
    self::assertSame($first, (int) $service->status('revoked')['id']);
    self::assertSame('pm_2', $service->status('active')['method_id']);
    $service->withdraw();
    self::assertNull($service->status('active'));
    self::assertSame($second, (int) $service->status('revoked')['id']);
    $this->expectException(\DomainException::class);
    $service->verifyBidder((int) $buyer->id());
  }

}
