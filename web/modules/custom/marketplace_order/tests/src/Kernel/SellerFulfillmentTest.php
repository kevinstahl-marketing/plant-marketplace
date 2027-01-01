<?php

declare(strict_types=1);

namespace Drupal\Tests\marketplace_order\Kernel;

use Drupal\Core\Form\FormState;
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
    $this->createUser([], 'reserved_admin');
    [$settlement, $seller, $buyer, $worker] = $this->soldFixture();
    $worker->addRole('marketplace_order_worker');
    $worker->save();
    $this->setCurrentUser($worker);
    $this->config('marketplace_order.settings')->set('store_uuid', $this->store->uuid())->save();
    $order = $this->container->get('marketplace_order.auction_order_manager')->createOrder((int) $settlement->id());
    $id = (int) $order->id();
    $reviews = $this->container->get('marketplace_order.reviews');
    $this->setCurrentUser($buyer);
    try {
      $reviews->submit($id, 5, 'Unpaid');
      self::fail('Unfulfilled purchase accepted.');
    }
    catch (AccessDeniedHttpException) {
      $this->setCurrentUser($worker);
    }
    $sales = $this->container->get('marketplace_order.sales');
    $other = $this->createUser(['manage own marketplace sales', 'view marketplace sellers']);
    Seller::create(['name' => 'Other grower', 'user_id' => $other->id(), 'status' => Seller::STATUS_ACTIVE])->save();
    $this->container->get('router.builder')->rebuild();
    $url = Url::fromRoute('marketplace_order.sale', ['sale' => $id]);
    self::assertTrue($url->access($seller));
    self::assertFalse($url->access($other));
    self::assertFalse($url->access($buyer));
    self::assertSame([], $sales->orders($other));
    self::assertArrayHasKey($id, $sales->orders($seller));
    self::assertArrayHasKey($id, $sales->orders($seller, 'draft'));
    self::assertSame([], $sales->orders($seller, 'fulfillment'));
    self::assertSame([], $sales->orders($other, 'draft'));
    $this->setCurrentUser($seller);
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
    self::assertFalse($sales->canShip($order), 'The order total alone cannot authorize dispatch.');
    \Drupal\commerce_payment\Entity\PaymentGateway::create([
      'id' => 'fulfillment_test', 'label' => 'Fixture', 'plugin' => 'manual',
      'configuration' => ['mode' => 'test'],
    ])->save();
    $payment = \Drupal\commerce_payment\Entity\Payment::create([
      'payment_gateway' => 'fulfillment_test', 'order_id' => $id,
      'state' => 'completed', 'amount' => $order->getTotalPrice(),
    ]);
    $payment->save();
    self::assertTrue($sales->canShip($order));
    self::assertArrayHasKey($id, $sales->orders($seller, 'fulfillment'));
    self::assertSame([], $sales->orders($other, 'fulfillment'));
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
      $prepared->getState()->applyTransitionById('finalize');
      $prepared->save();
      $this->setCurrentUser($other);
      self::assertFalse($prepared->getState()->isTransitionAllowed('ship'));
      self::assertFalse($order->getState()->isTransitionAllowed('fulfill'));
      $this->setCurrentUser($buyer);
      self::assertFalse($prepared->getState()->isTransitionAllowed('ship'));
      $parcel = (int) $prepared->id();
    }
    $this->setCurrentUser($seller);
    $form = $this->container->get('form_builder')->getForm(\Drupal\marketplace_order\Form\SellerShipmentForm::class, (string) $id);
    $agreementItems = array_map('strval', $form['agreement']['#items']);
    self::assertContains('Gross merchandise sale: USD 15.00', $agreementItems);
    self::assertContains('Marketplace commission: USD 1.50', $agreementItems);
    self::assertContains('Seller merchandise proceeds: USD 13.50', $agreementItems);
    self::assertContains('Stripe transfer awaiting verification', $agreementItems);
    self::assertArrayHasKey('UPS', $form['carrier']['#options']);
    self::assertArrayHasKey($parcel, $form['parcel']['#options']);
    self::assertSame($source === 'new', isset($form['address']));
    $submission = new FormState();
    $submission->setValues(['carrier' => 'UPS', 'tracking' => 'TEST1', 'parcel' => (string) $parcel, 'address' => $address]);
    $this->container->get('form_builder')->submitForm(\Drupal\marketplace_order\Form\SellerShipmentForm::class, $submission, (string) $id);
    self::assertEquals([], $submission->getErrors());
    $order = Order::load($id);
    if ($parcel) {
      self::assertEquals($parcel, $order->get('shipments')->target_id);
    }
    $report = (new \Drupal\marketplace_order\Drush\Commands\SettlementCommands())->status();
    self::assertSame(0, $report['outstanding_balance_count']);
    self::assertSame([], $report['oldest_outstanding_order_ids']);
    self::assertTrue($total->equals($order->getTotalPrice()));
    self::assertTrue($order->getBalance()->isZero());
    self::assertSame($before, $agreement->loadByOrder($id));
    self::assertSame('completed', $order->getState()->getId());
    self::assertSame([], $sales->orders($seller, 'fulfillment'));
    self::assertArrayHasKey($id, $sales->orders($seller, 'completed'));
    $reportUrl = Url::fromRoute('marketplace_finance.seller_csv');
    self::assertTrue($reportUrl->access($seller));
    self::assertFalse($reportUrl->access($buyer));
    $reports = $this->container->get('marketplace_finance.seller_report');
    $dates = $reports->period('today');
    $numbers = $reports->totals(...$dates);
    self::assertSame(1, $numbers['sales']);
    self::assertSame(1500, $numbers['merchandise_amount']);
    self::assertSame(150, $numbers['commission_amount']);
    self::assertSame(1350, $numbers['seller_proceeds']);
    self::assertSame(1, $numbers['awaiting_verification']);
    self::assertSame(0, $numbers['verified_transfers']);
    self::assertSame(0, $reports->totals(...$reports->period('previous'))['sales']);
    $controller = new \Drupal\marketplace_finance\Controller\SellerReportController($reports);
    $request = new \Symfony\Component\HttpFoundation\Request();
    self::assertStringContainsString('15.00,1.50,13.50', $controller->csv($request)->getContent());
    self::assertCount(10, $controller->overview($request)['totals']['#rows']);
    $this->setCurrentUser($other);
    self::assertSame(0, $reports->totals(...$dates)['sales']);
    $this->setCurrentUser($seller);
    $shipment = $order->get('shipments')->entity;
    self::assertSame('shipped', $shipment->getState()->getId());
    self::assertSame('UPS', $shipment->getData('marketplace_carrier'));
    self::assertSame('TEST1', $shipment->getTrackingCode());
    $this->setCurrentUser($buyer);
    $wins = new AuctionWinsController();
    $action = $wins->listing()['wins']['#rows'][0][1];
    self::assertSame('entity.commerce_order.user_view', $action->getUrl()->getRouteName());
    self::assertFalse($action->getUrl()->access($other));
    $status = $wins->listing()['wins']['#rows'][0][2]['data']['#items'];
    self::assertStringContainsString('UPS TEST1', (string) $status[1]);
    $profile = $settlement->get('seller_profile_id')->entity;
    $public = fn () => \Drupal\marketplace_order\Controller\ReviewController::storefront($profile)['list'];
    self::assertTrue($reviews->submit($id, 4, '<script>plant</script>'));
    self::assertFalse($reviews->submit($id, 5, 'Overwrite'));
    self::assertEmpty($public()['#items']);
    $review = (int) $this->container->get('database')->select('marketplace_review', 'r')->fields('r', ['id'])->execute()->fetchField();
    foreach ([$seller, $other] as $outsider) {
      $this->setCurrentUser($outsider);
      try {
        $reviews->eligible($id);
        self::fail('Unrelated account eligible.');
      }
      catch (AccessDeniedHttpException) {
        self::assertFalse(Url::fromRoute('marketplace_order.reviews')->access($outsider));
      }
    }
    $moderator = $this->createUser(['moderate marketplace reviews']);
    $this->setCurrentUser($moderator);
    self::assertTrue(Url::fromRoute('marketplace_order.reviews')->access($moderator));
    $reviews->decide($review, 'published', 'pending');
    self::assertStringContainsString('4.0/5', (string) $public()['#title']);
    self::assertCount(1, $public()['#items']);
    $output = $public();
    $html = (string) $this->container->get('renderer')->renderRoot($output);
    self::assertStringContainsString('&lt;script&gt;plant&lt;/script&gt;', $html);
    self::assertStringNotContainsString($buyer->getEmail(), $html);
    $this->setCurrentUser($other);
    $reviews->decide($review, 'reported', 'published');
    self::assertCount(1, $public()['#items'], 'Reporting cannot remove a verified rating.');
    $this->setCurrentUser($moderator);
    $reviews->decide($review, 'hidden', 'reported');
    self::assertEmpty($public()['#items']);
    $reviews->decide($review, 'rejected', 'hidden');
    self::assertEmpty($public()['#items']);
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
