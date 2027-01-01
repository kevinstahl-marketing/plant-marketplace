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
    return [['purchased'], ['uncertain'], ['failed']];
  }

  #[DataProvider('outcomes')]
  public function testParcel(string $outcome): void {
    $this->installSchema('marketplace_labels', ['marketplace_label']);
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
    if ($outcome !== 'purchased') {
      $provider = $this->createMock(LabelProvider::class);
      $provider->method('rates')->willReturn(['Ground' => 475]);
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
    $this->container->get('router.builder')->rebuild();
    $download = Url::fromRoute('marketplace_labels.download', compact('sale', 'parcel'));
    self::assertTrue($download->access($seller));
    self::assertFalse($download->access($buyer));
    $forms = $this->container->get('form_builder');
    $form = $forms->getForm(SellerShipmentForm::class, (string) $sale);
    self::assertArrayHasKey('label_link', $form['parcels'][$parcel]);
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
    $this->setCurrentUser($buyer);
    $this->expectException(AccessDeniedHttpException::class);
    $labels->document($sale, $parcel);
  }

}
