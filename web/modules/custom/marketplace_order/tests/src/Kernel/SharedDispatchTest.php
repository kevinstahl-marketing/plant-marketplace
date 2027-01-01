<?php

declare(strict_types=1);

namespace Drupal\Tests\marketplace_order\Kernel;

use Drupal\Core\Site\Settings;
use Drupal\Core\Url;
use Drupal\commerce_payment\Entity\Payment;
use Drupal\commerce_payment\Entity\PaymentGateway;
use Drupal\commerce_price\Price;
use Drupal\marketplace_auction\ValueObject\ShippingSpecification;
use Drupal\marketplace_order\Form\SharedDispatchForm;
use Drupal\marketplace_seller\Entity\Seller;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

#[Group('marketplace_order')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(FALSE)]
final class SharedDispatchTest extends SaleKernelTestBase {

  public function testSharedDispatch(): void {
    $this->createUser([], 'reserved_admin');
    [$first, $seller, $buyer, $worker] = $this->soldFixture();
    $profile = Seller::load($first->get('seller_profile_id')->target_id);
    $second = $this->settledLot($profile, $seller, $buyer);
    $other = $this->settledLot($profile, $seller, $this->createUser());
    $worker->addRole('marketplace_order_worker');
    $worker->save();
    $this->setCurrentUser($worker);
    $this->config('marketplace_order.settings')->set('store_uuid', $this->store->uuid())->save();
    $this->config('marketplace_order.fulfillment')->set('carriers', ['USPS'])->save();
    PaymentGateway::create(['id' => 'fixture', 'label' => 'Fixture', 'plugin' => 'manual', 'configuration' => ['mode' => 'test']])->save();
    $sales = $this->container->get('marketplace_order.sales');
    $shipping = $this->container->get('commerce_shipping.order_manager');
    $ids = [];
    foreach ([$first, $second, $other] as $index => $settlement) {
      $order = $this->container->get('marketplace_order.auction_order_manager')->createOrder((int) $settlement->id());
      $ids[] = (int) $order->id();
      $address = $shipping->createProfile($order, ['address' => [
        'country_code' => 'US', 'given_name' => 'Buyer', 'family_name' => 'Test',
        'address_line1' => $index ? '123 main st' : '123 Main St', 'locality' => 'Portland',
        'administrative_area' => 'OR', 'postal_code' => '97201',
      ]]);
      $address->save();
      $addresses[] = $address;
      [$shipment] = $shipping->pack($order, $address);
      $shipment->setAmount(new Price('8.00', 'USD'))->save();
      $order->set('state', 'fulfillment')->set('shipments', [$shipment])->save();
      $price = $order->getTotalPrice();
      $order->setTotalPaid($price);
      $order->save();
      Payment::create(['payment_gateway' => 'fixture', 'order_id' => $order->id(), 'state' => 'completed', 'amount' => $price])->save();
    }
    $this->setCurrentUser($seller);
    $this->container->get('router.builder')->rebuild();
    $route = Url::fromRoute('marketplace_order.pack');
    self::assertFalse($route->access($seller));
    new Settings(['marketplace_shared_packing_hours' => 48] + Settings::getAll());
    self::assertTrue($route->access($seller));
    self::assertFalse($route->access($buyer));
    $form = $this->container->get('form_builder')->getForm(SharedDispatchForm::class);
    self::assertCount(2, $form['orders']['#options']);
    $box = ShippingSpecification::fromImperial(1, 0, 8, 8, 8, 1);
    $dispatch = static fn ($actor, $group) => $sales->dispatchTogether($actor, $group, 'USPS', 'TEST-BOX', $box);
    [$a, $b, $c] = $ids;
    $storage = $this->entityTypeManager->getStorage('commerce_order');
    try {
      $dispatch($buyer, [$a, $b]);
      self::fail('Wrong owner.');
    }
    catch (AccessDeniedHttpException) {
      self::assertFalse($sales->owns($buyer, $a));
    }
    $addresses[1]->get('address')->address_line2 = 'Unit 9';
    $addresses[1]->save();
    foreach ([[$a, $a], [$a, $c], [$a, $b]] as $invalid) {
      try {
        $dispatch($seller, $invalid);
        self::fail('Incompatible box.');
      }
      catch (\DomainException) {
        self::assertSame('fulfillment', $storage->loadUnchanged($a)->getState()->getId());
      }
    }
    $addresses[1]->get('address')->address_line2 = '';
    $addresses[1]->save();
    $dispatch($seller, [$b, $a]);
    foreach ([$a, $b] as $id) {
      $order = $storage->loadUnchanged($id);
      self::assertSame('completed', $order->getState()->getId());
      $shipment = $order->get('shipments')->entity;
      self::assertSame('TEST-BOX', $shipment->getTrackingCode());
      self::assertSame([$a, $b], $shipment->getData('marketplace_shared_box')['orders']);
      self::assertTrue($shipment->getAmount()->equals(new Price('8.00', 'USD')));
    }
    self::assertSame('fulfillment', $storage->loadUnchanged($c)->getState()->getId());
    $this->expectException(\DomainException::class);
    $dispatch($seller, [$a, $b]);
  }

}
