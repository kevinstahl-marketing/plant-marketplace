<?php

declare(strict_types=1);

namespace Drupal\Tests\marketplace_labels\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\Core\Url;
use Drupal\Tests\marketplace_order\Kernel\SaleKernelTestBase;
use Drupal\commerce_payment\Entity\Payment;
use Drupal\commerce_payment\Entity\PaymentGateway;
use Drupal\commerce_price\Price;
use Drupal\marketplace_auction\ValueObject\ShippingSpecification;
use Drupal\marketplace_labels\LabelForm;
use Drupal\marketplace_labels\LabelProvider;
use Drupal\marketplace_order\Form\SellerShipmentForm;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

#[Group('marketplace_labels')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(FALSE)]
final class LabelTest extends SaleKernelTestBase {

  protected static $modules = ['marketplace_labels'];

  public static function outcomes(): array {
    return [['purchased'], ['uncertain'], ['failed'], ['easypost']];
  }

  #[DataProvider('outcomes')]
  public function testParcel(string $outcome): void {
    $this->installSchema('marketplace_labels', ['marketplace_label', 'marketplace_label_entry']);
    $this->createUser([], 'reserved_admin');
    [$settlement, $seller, $buyer, $worker] = $this->soldFixture();
    $worker->addRole('marketplace_order_worker');
    $worker->save();
    $this->setCurrentUser($worker);
    $this->config('marketplace_order.settings')->set('store_uuid', $this->store->uuid())->save();
    $order = $this->container->get('marketplace_order.auction_order_manager')->createOrder((int) $settlement->id());
    $sale = (int) $order->id();
    $shipping = $this->container->get('commerce_shipping.order_manager');
    $profile = $shipping->createProfile($order, ['address' => [
      'country_code' => 'US', 'given_name' => 'Buyer', 'family_name' => 'Test',
      'address_line1' => '123 Main St', 'locality' => 'Portland',
      'administrative_area' => 'OR', 'postal_code' => '97201',
    ]]);
    $profile->save();
    [$shipment] = $shipping->pack($order, $profile);
    $shipment->setAmount(new Price('8.00', 'USD'))->save();
    $parcel = (int) $shipment->id();
    $order->set('state', 'fulfillment')->set('shipments', [$shipment])->save();
    $this->setCurrentUser($seller);
    if ($outcome === 'easypost') {
      $this->easyPostFixture();
    }
    elseif ($outcome !== 'purchased') {
      $provider = $this->createMock(LabelProvider::class);
      $provider->method('rates')->willReturn(['provider' => 'local', 'rates' => ['Ground' => 475]]);
      $call = $provider->expects(self::once())->method('purchase');
      if ($outcome === 'uncertain') {
        $call->willThrowException(new \RuntimeException('Timeout'));
      }
      else {
        $call->willReturn(NULL);
      }
      $this->container->set('marketplace_labels.provider', $provider);
    }
    $labels = $this->container->get('marketplace_labels.manager');
    $package = ShippingSpecification::fromImperial(1, 0, 5, 5, 5, 1);
    try {
      $labels->quote($sale, $parcel, $package);
      self::fail('Unpaid quote accepted.');
    }
    catch (\DomainException) {
      self::assertNull($labels->record($sale, $parcel));
    }
    PaymentGateway::create(['id' => 'fixture', 'label' => 'Fixture', 'plugin' => 'manual', 'configuration' => ['mode' => 'test']])->save();
    $price = $order->getTotalPrice();
    $order->setTotalPaid($price);
    $order->save();
    Payment::create(['payment_gateway' => 'fixture', 'order_id' => $sale, 'state' => 'completed', 'amount' => $price])->save();
    if ($outcome === 'easypost') {
      $this->verifyProviderFlow($sale, $parcel, $package);
      return;
    }
    $this->container->get('router.builder')->rebuild();
    $download = Url::fromRoute('marketplace_labels.download', compact('sale', 'parcel'));
    self::assertTrue($download->access($seller));
    self::assertFalse($download->access($buyer));
    $forms = $this->container->get('form_builder');
    $form = $forms->getForm(SellerShipmentForm::class, (string) $sale);
    self::assertArrayHasKey('label_link', $form['parcels'][$parcel]);
    $presets = $this->container->get('marketplace_labels.packages');
    $presetUrl = Url::fromRoute('marketplace_labels.packages');
    self::assertTrue($presetUrl->access($seller));
    self::assertFalse($presetUrl->access($buyer));
    $box = ['name' => 'Small', 'pounds' => 1, 'ounces' => 0, 'length' => 5, 'width' => 5, 'height' => 5];
    $state = new FormState();
    $state->setValues(['packages' => [1 => $box, 2 => ['name' => 'Tall', 'height' => 12] + $box]]);
    $forms->submitForm(\Drupal\marketplace_labels\PackageForm::class, $state);
    self::assertSame([], $state->getErrors());
    self::assertCount(2, $presets->load());
    $initial = $forms->getForm(LabelForm::class, (string) $sale, (string) $parcel);
    self::assertEquals(5, $initial['measurements']['length']['#default_value']);
    try {
      $presets->save([1 => ['height' => 0] + $box]);
      self::fail('Invalid preset saved.');
    }
    catch (\DomainException) {
      self::assertCount(2, $presets->load());
    }
    $labels->quote($sale, $parcel, $package);
    $old = $labels->record($sale, $parcel)['operation'];
    $this->container->get('database')->update('marketplace_label')->fields(['expires' => 1])->condition('parcel', $parcel)->execute();
    try {
      $labels->purchase($sale, $parcel, $old, 'Ground');
      self::fail('Expired quote accepted.');
    }
    catch (\DomainException) {
      self::assertSame('quoted', $labels->record($sale, $parcel)['state']);
    }
    $labels->quote($sale, $parcel, $package);
    $quote = $labels->record($sale, $parcel);
    self::assertNotSame($old, $quote['operation']);
    foreach ([[$old, 'Ground'], [$quote['operation'], 'Forged']] as [$operation, $service]) {
      try {
        $labels->purchase($sale, $parcel, $operation, $service);
        self::fail('Invalid selection accepted.');
      }
      catch (\DomainException) {
        self::assertSame('quoted', $labels->record($sale, $parcel)['state']);
      }
    }
    $form = $forms->getForm(LabelForm::class, (string) $sale, (string) $parcel);
    self::assertArrayHasKey('Ground', $form['service']['#options']);
    $state = new FormState();
    $state->setTriggeringElement($form['buy']);
    $state->setValues(['operation' => $quote['operation'], 'service' => 'Ground', 'confirm' => 1]);
    $forms->submitForm(LabelForm::class, $state, (string) $sale, (string) $parcel);
    self::assertSame([], $state->getErrors());
    $row = $labels->record($sale, $parcel);
    self::assertSame($outcome, $row['state']);
    self::assertSame(800, (int) $row['collected']);
    self::assertSame(475, (int) $row['cost']);
    try {
      $labels->purchase($sale, $parcel, $quote['operation'], 'Ground');
      self::fail('Duplicate accepted.');
    }
    catch (\DomainException) {
      self::assertSame($row, $labels->record($sale, $parcel));
    }
    self::assertSame('fulfillment', $order->getState()->getId());
    self::assertTrue($price->equals($order->getTotalPrice()));
    if ($outcome === 'purchased') {
      $pdf = $labels->document($sale, $parcel);
      self::assertStringStartsWith('%PDF-', $pdf);
      self::assertStringContainsString('NO POSTAGE', $pdf);
      self::assertStringNotContainsString('123 Main', $pdf);
      $this->container->get('marketplace_order.sales')->dispatch($seller, $sale, $parcel, 'UPS', 'TEST1');
      self::assertSame($pdf, $labels->document($sale, $parcel));
    }
    $ops = Url::fromRoute('marketplace_labels.operations');
    self::assertFalse($ops->access($seller));
    $admin = $this->createUser(['review marketplace label operations']);
    self::assertTrue($ops->access($admin));
    self::assertFalse($download->access($admin));
    $this->setCurrentUser($admin);
    $view = (new \Drupal\marketplace_labels\LabelOperations())->report();
    self::assertCount($outcome === 'purchased' ? 0 : 1, $view['records']['#rows']);
    $this->setCurrentUser($seller);
    $presets->save([]);
    self::assertSame([], $presets->load());
    $this->setCurrentUser($buyer);
    self::assertFalse(Url::fromRoute('marketplace_labels.expenses')->access($buyer));
    self::assertFalse(Url::fromRoute('marketplace_labels.origin')->access($buyer));
    try {
      $presets->save([1 => $box]);
      self::fail('Buyer wrote package settings.');
    }
    catch (AccessDeniedHttpException) {
      self::assertFalse($presetUrl->access($buyer));
    }
    $this->expectException(AccessDeniedHttpException::class);
    $labels->document($sale, $parcel);
  }

  private function easyPostFixture(): void {
    $client = $this->createMock(\GuzzleHttp\ClientInterface::class);
    $shipment = ['id' => 'shp_fixture', 'mode' => 'test'];
    $rate = ['id' => 'rate_ground', 'shipment_id' => 'shp_fixture', 'mode' => 'test',
      'rate' => '4.75', 'currency' => 'USD', 'service' => 'Ground', 'carrier' => 'UPS'];
    $url = 'https://easypost-files.s3.us-west-2.amazonaws.com/files/postage_label/20270101/test.pdf';
    $client->expects(self::exactly(5))->method('request')->willReturnCallback(function ($verb, $uri, $options) use (&$shipment, $rate, $url) {
      self::assertFalse($options['allow_redirects']);
      if ($uri === $url) {
        self::assertArrayNotHasKey('auth', $options);
        return new \GuzzleHttp\Psr7\Response(200, [], "%PDF-1.4\nTEST ONLY\n%%EOF");
      }
      $payload = $options['json'] ?? [];
      $endpoint = $verb . ' ' . $uri;
      $data = match ($endpoint) {
        'POST https://api.easypost.com/v2/shipments' => (function () use (&$shipment, $payload, $rate) {
          $shipment['reference'] = $payload['shipment']['reference'];
          self::assertSame('PDF', $payload['shipment']['options']['label_format']);
          self::assertSame('Madison', $payload['shipment']['from_address']['city']);
          self::assertSame('Portland', $payload['shipment']['to_address']['city']);
          self::assertGreaterThan(16, $payload['shipment']['parcel']['weight']);
          return $shipment + ['rates' => [
            ['mode' => 'production'] + $rate, ['currency' => 'EUR'] + $rate,
            ['carrier' => 'Other'] + $rate, $rate,
          ]];
        })(),
        'POST https://api.easypost.com/v2/shipments/shp_fixture/buy' => $shipment + [
          'selected_rate' => $rate, 'tracking_code' => 'TEST123',
          'tracker' => ['id' => 'trk_fixture', 'mode' => 'test', 'tracking_code' => 'TEST123', 'shipment_id' => 'shp_fixture'],
          'postage_label' => ['label_pdf_url' => $url],
        ],
        'POST https://api.easypost.com/v2/shipments/shp_fixture/refund' => $shipment + ['refund_status' => 'submitted'],
        'GET https://api.easypost.com/v2/shipments/shp_fixture' => $shipment + ['refund_status' => 'refunded'],
      };
      if (str_ends_with($uri, '/buy')) {
        self::assertSame(['rate' => ['id' => 'rate_ground']], $payload);
      }
      return new \GuzzleHttp\Psr7\Response(200, [], json_encode($data, JSON_THROW_ON_ERROR));
    });
    $this->container->set('marketplace_labels.provider', new \Drupal\marketplace_labels\EasyPostProvider(
      $client, 'EZTK' . bin2hex(random_bytes(20)), TRUE, TRUE,
    ));
  }

  private function verifyProviderFlow(int $sale, int $parcel, ShippingSpecification $package): void {
    $packages = $this->container->get('marketplace_labels.packages');
    $packages->saveOrigin([
      'country_code' => 'US', 'given_name' => 'Fixture', 'family_name' => 'Grower',
      'address_line1' => '100 Example St', 'locality' => 'Madison',
      'administrative_area' => 'WI', 'postal_code' => '53703',
    ]);
    $labels = $this->container->get('marketplace_labels.manager');
    $labels->quote($sale, $parcel, $package);
    $row = $labels->record($sale, $parcel);
    self::assertSame(['UPS Ground' => 475], $row['quote']['rates']);
    self::assertStringNotContainsString('Example St', json_encode($row));
    $operation = $row['operation'];
    $labels->purchase($sale, $parcel, $operation, 'UPS Ground');
    self::assertSame('purchased', $labels->record($sale, $parcel)['state']);
    self::assertStringStartsWith('%PDF-', $labels->document($sale, $parcel));
    $db = $this->container->get('database');
    $secret = bin2hex(random_bytes(25));
    $controller = new \Drupal\marketplace_labels\TrackingController($db, $secret);
    $notify = static function (int $offset, string $status, bool $valid = TRUE, string $tracker = 'trk_fixture') use ($controller, $secret): int {
      $body = json_encode([
        'id' => 'evt_' . (100 + $offset), 'mode' => 'test', 'description' => 'tracker.updated',
        'result' => ['id' => $tracker, 'object' => 'Tracker', 'mode' => 'test', 'shipment_id' => 'shp_fixture',
          'tracking_code' => 'TEST123', 'updated_at' => gmdate('c', 1700000000 + $offset), 'status' => $status],
      ], JSON_THROW_ON_ERROR);
      $request = \Symfony\Component\HttpFoundation\Request::create('/', 'POST', [], [], [], [
        'HTTP_X_HMAC_SIGNATURE' => 'hmac-sha256-hex=' . hash_hmac('sha256', $body, $valid ? $secret : 'wrong'),
      ], $body);
      return $controller->receive($request)->getStatusCode();
    };
    self::assertSame(403, $notify(2, 'delivered', FALSE));
    self::assertSame(204, $notify(2, 'delivered', TRUE, 'trk_other'));
    self::assertSame(204, $notify(1, 'pre_transit'));
    self::assertSame(204, $notify(1, 'pre_transit'));
    self::assertSame(204, $notify(0, 'unknown'));
    self::assertSame('pre_transit', $labels->record($sale, $parcel)['tracking_status']);
    $labels->refund($sale, $parcel, $operation, TRUE);
    self::assertSame('refund_pending', $labels->record($sale, $parcel)['state']);
    try {
      $labels->refund($sale, $parcel, $operation, TRUE);
      self::fail('Duplicate refund submitted.');
    }
    catch (\DomainException) {
      $labels->refund($sale, $parcel, $operation, FALSE);
    }
    self::assertSame('refunded', $labels->record($sale, $parcel)['state']);
    $entries = $db->select('marketplace_label_entry', 'e')->fields('e', ['stage', 'expense'])
      ->condition('operation', $operation)->execute()->fetchAllKeyed();
    self::assertCount(4, $entries);
    self::assertSame(475, (int) $entries['purchased']);
    self::assertSame(-475, (int) $entries['refunded']);
    self::assertSame(0, array_sum($entries));
    $view = (new \Drupal\marketplace_labels\LabelOperations())->expenses();
    self::assertSame(['easypost_test', '4.75', '4.75', '0.00'], $view['summary']['#rows'][0]);
    self::assertContains('3.25', array_column($view['entries']['#rows'], 6));
    self::assertSame('fulfillment', $this->entityTypeManager->getStorage('commerce_order')->loadUnchanged($sale)->getState()->getId());
    $this->expectException(AccessDeniedHttpException::class);
    $labels->document($sale, $parcel);
  }

}
