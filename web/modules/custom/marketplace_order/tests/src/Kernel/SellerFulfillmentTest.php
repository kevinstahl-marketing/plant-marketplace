<?php

declare(strict_types=1);

namespace Drupal\Tests\marketplace_order\Kernel;

use Drupal\Core\Url;
use Drupal\commerce_order\Entity\Order;
use Drupal\marketplace_order\Controller\AuctionWinsController;
use Drupal\marketplace_seller\Entity\Seller;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

#[Group('marketplace_order')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(FALSE)]
final class SellerFulfillmentTest extends SaleKernelTestBase {

  public static function parcelCases(): array {
    return [['checkout'], ['new']];
  }

  #[\PHPUnit\Framework\Attributes\DataProvider('parcelCases')]
  public function testFulfillment(string $source): void {
    [$settlement, $seller, $buyer, $worker] = $this->soldFixture();
    $worker->addRole('marketplace_order_worker');
    $worker->save();
    $this->setCurrentUser($worker);
    $this->config('marketplace_order.settings')->set('store_uuid', $this->store->uuid())->save();
    $order = $this->container->get('marketplace_order.auction_order_manager')->createOrder((int) $settlement->id());
    $id = (int) $order->id();
    $sales = $this->container->get('marketplace_order.sales');
    $other = $this->createUser(['manage own marketplace sales']);
    Seller::create(['name' => 'Other grower', 'user_id' => $other->id(), 'status' => Seller::STATUS_ACTIVE])->save();
    $this->container->get('router.builder')->rebuild();
    $url = Url::fromRoute('marketplace_order.sale', ['sale' => $id]);
    self::assertTrue($url->access($seller));
    self::assertFalse($url->access($other));
    self::assertFalse($url->access($buyer));
    self::assertSame([], $sales->orders($other));
    self::assertArrayHasKey($id, $sales->orders($seller));
    $order->set('state', 'fulfillment')->save();
    self::assertFalse($order->getState()->isTransitionAllowed('fulfill'));
    try {
      $sales->dispatch($seller, $id, 0, 'UPS', 'TEST1');
      self::fail('Unpaid dispatch succeeded.');
    }
    catch (\DomainException $e) {
      self::assertStringContainsString('paid', $e->getMessage());
    }
    $order = Order::load($id);
    $order->setTotalPaid($order->getTotalPrice());
    $order->save();
    try {
      $sales->dispatch($other, $id, 0, 'UPS', 'TEST1');
      self::fail('Cross-seller dispatch succeeded.');
    }
    catch (AccessDeniedHttpException) {
      self::assertTrue(Order::load($id)->get('shipments')->isEmpty());
    }
    $agreement = $this->container->get('marketplace_finance.transaction_manager');
    $before = $agreement->loadByOrder($id);
    $total = $order->getTotalPrice();
    $address = [
      'country_code' => 'US', 'given_name' => 'Buyer', 'family_name' => 'Test',
      'address_line1' => '123 Main St', 'locality' => 'Portland',
      'administrative_area' => 'OR', 'postal_code' => '97201',
    ];
    $parcel = 0;
    if ($source === 'checkout') {
      $shipping = $this->container->get('commerce_shipping.order_manager');
      $profile = $shipping->createProfile($order, ['address' => $address]);
      $profile->save();
      [$prepared] = $shipping->pack($order, $profile);
      $prepared->save();
      $order->set('shipments', [$prepared])->save();
      $parcel = (int) $prepared->id();
    }
    $this->setCurrentUser($seller);
    $form = $this->container->get('form_builder')->getForm(\Drupal\marketplace_order\Form\SellerShipmentForm::class, (string) $id);
    self::assertArrayHasKey('UPS', $form['carrier']['#options']);
    self::assertArrayHasKey($parcel, $form['parcel']['#options']);
    self::assertSame($source === 'new', isset($form['address']));
    $sales->dispatch($seller, $id, $parcel, 'UPS', 'TEST1', $address);
    $order = Order::load($id);
    if ($parcel) {
      self::assertEquals($parcel, $order->get('shipments')->target_id);
    }
    self::assertTrue($total->equals($order->getTotalPrice()));
    self::assertTrue($order->getBalance()->isZero());
    self::assertSame($before, $agreement->loadByOrder($id));
    self::assertSame('completed', $order->getState()->getId());
    $shipment = $order->get('shipments')->entity;
    self::assertSame('shipped', $shipment->getState()->getId());
    self::assertSame('UPS', $shipment->getData('marketplace_carrier'));
    self::assertSame('TEST1', $shipment->getTrackingCode());
    $this->setCurrentUser($buyer);
    $wins = new AuctionWinsController();
    $status = $wins->listing()['wins']['#rows'][0][2]['data']['#items'];
    self::assertStringContainsString('UPS TEST1', (string) $status[1]);
    $this->setCurrentUser($other);
    self::assertSame([], $wins->listing()['wins']['#rows']);
    try {
      $sales->dispatch($seller, $id, 0, 'UPS', 'RETRY');
      self::fail('Duplicate dispatch succeeded.');
    }
    catch (\DomainException) {
      self::assertCount(1, Order::load($id)->get('shipments'));
    }
  }

}
