<?php

declare(strict_types=1);

use Drupal\commerce_payment\Entity\Payment;
use Drupal\commerce_payment\Entity\PaymentGateway;
use Drupal\commerce_price\Price;
use Drupal\marketplace_auction\Entity\Auction;
use Drupal\marketplace_autopay\Service\BuyerEnrollment;
use Drupal\marketplace_seller\Entity\Seller;
use Drupal\user\Entity\User;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;

// CLI only, in a new, preflighted disposable site. No Stripe API access.
if (PHP_SAPI !== 'cli' || !preg_match('/^rr-commerce-[a-f0-9]{12}$/D', (string) getenv('DDEV_PROJECT'))
  || ($extra[0] ?? '') !== 'local-fixture') {
  throw new RuntimeException('Expected an explicit local-fixture rehearsal.');
}
require __DIR__ . '/marketplace-preflight.php';
foreach (['marketplace_seller', 'marketplace_auction', 'marketplace_auction_settlement', 'commerce_order', 'commerce_payment'] as $type) {
  $check(!$entities->getStorage($type)->getQuery()->accessCheck(FALSE)->count()->execute(), "empty $type");
}
$db = Drupal::database();
$check(!$db->select('marketplace_connect_account', 'a')->countQuery()->execute()->fetchField(), 'empty accounts');
$check(Drupal::moduleHandler()->moduleExists('marketplace_labels'), 'sandbox labels');

// A process-local read-only transport exercises the normal publication policy.
ApiRequestor::setHttpClient(new class implements ClientInterface {
  public function request($method, $absUrl, $headers, $params, $hasFile) {
    if ($method !== 'get') {
      throw new LogicException('Unexpected provider mutation.');
    }
    $account = match (parse_url($absUrl, PHP_URL_PATH)) {
      '/v1/account' => ['id' => 'acct_fixture_platform'],
      '/v1/accounts/acct_fixture_seller' => [
        'id' => 'acct_fixture_seller', 'country' => 'US',
        'metadata' => ['marketplace_creation_key' => 'fixture', 'marketplace_seller_id' => '1'],
        'capabilities' => ['transfers' => 'active'], 'charges_enabled' => TRUE,
        'details_submitted' => TRUE, 'payouts_enabled' => TRUE,
      ],
      default => throw new LogicException('Unexpected fixture request.'),
    };
    return [json_encode(['object' => 'account'] + $account, JSON_THROW_ON_ERROR), 200, []];
  }
});
$name = 'commerce_payment.commerce_payment_gateway.marketplace_stripe_test';
$GLOBALS['config'][$name] = ['status' => TRUE, 'configuration' => ['secret_key' => 'sk_test_fixture']];
Drupal::configFactory()->reset($name);
$entities->getStorage('commerce_payment_gateway')->resetCache();

foreach (['seller', 'buyer', 'rival'] as $key) {
  $user = User::create([
    'name' => "parcel_$key", 'mail' => "parcel_$key@example.invalid", 'status' => 1,
    'pass' => bin2hex(random_bytes(32)), 'roles' => [$key === 'seller' ? 'marketplace_seller' : 'marketplace_buyer'],
  ]);
  $user->save();
  $users[$key] = $user;
}
$seller = Seller::create(['name' => 'Parcel nursery', 'user_id' => $users['seller']->id(), 'status' => Seller::STATUS_ACTIVE]);
$seller->save();
$check((int) $seller->id() === 1, 'first seller');
$db->insert('marketplace_connect_account')->fields([
  'seller_id' => $seller->id(), 'mode' => 'test', 'country' => 'US',
  'platform_account_id' => 'acct_fixture_platform', 'stripe_account_id' => 'acct_fixture_seller',
  'creation_key' => 'fixture', 'created' => time(), 'changed' => time(),
])->execute();

$ends = time() + 10;
$auction = Auction::create([
  'title' => 'Sandbox test plant', 'seller_id' => $users['seller']->id(), 'seller_profile_id' => $seller->id(),
  'status' => Auction::STATUS_OPEN, 'starting_price' => 1500, 'current_price' => 1500, 'bid_increment' => 100,
  'starts_at' => time() - 60, 'ends_at' => $ends, 'soft_close_window' => 0, 'soft_close_extension' => 0,
  'bidding_mode' => 'proxy', 'package_weight_g' => 250, 'package_length_mm' => 100,
  'package_width_mm' => 100, 'package_height_mm' => 100, 'handling_days' => 1,
  'flat_shipping_cents' => 500, 'shipping_destinations' => 'US',
]);
$auction->save();
$id = (int) $auction->id();
$switcher = Drupal::service('account_switcher');
foreach (['rival' => 1900, 'buyer' => 4000] as $key => $maximum) {
  $switcher->switchTo($users[$key]);
  try {
    Drupal::service('marketplace_auction.bid_manager')->placeBid($id, (int) $users[$key]->id(), $maximum);
  }
  finally {
    $switcher->switchBack();
  }
}
sleep(max(0, $ends - time() + 1));
$check(Drupal::service('marketplace_auction.lifecycle')->processAuction($id) === 'closed', 'auction close');
$sale = Drupal::service('marketplace_auction.settlement_manager')->getSettlement($id);
$check((int) $sale->get('final_price')->value === 2000 && $sale->get('winner_id')->target_id == $users['buyer']->id(), 'proxy outcome');
$switcher->switchTo(user_load_by_name('fixture_worker'));
try {
  $manager = Drupal::service('marketplace_order.auction_order_manager');
  $order = $manager->createOrder((int) $sale->id());
  $check($manager->createOrder((int) $sale->id())->id() == $order->id(), 'idempotent order');
  $profile = $entities->getStorage('profile')->create([
    'type' => 'customer', 'uid' => $users['buyer']->id(), 'address' => [
      'country_code' => 'US', 'given_name' => 'Fixture', 'family_name' => 'Buyer',
      'address_line1' => '100 Example St', 'locality' => 'Madison', 'administrative_area' => 'WI', 'postal_code' => '53703',
    ],
  ]);
  $profile->save();
  $profile = $entities->getStorage('profile')->loadUnchanged($profile->id());
  $address = BuyerEnrollment::addressValues($profile->get('address')->first()->getValue());
  // Exercise Commerce pricing without enrolling the buyer or queueing a charge.
  Drupal::service('marketplace_autopay.review')->price($order, [
    'final_price' => 2000, 'quote' => [
      'destination' => $address, 'billing' => $address, 'tax_type' => 'fixture', 'tax_bps' => 500,
      'tax_shipping' => FALSE, 'maximum' => 4000, 'shipping' => 500, 'total' => 4700,
    ],
  ], TRUE);
  $check($order->getTotalPrice()->equals(new Price('26.00', 'USD')), 'USD 20 merchandise, 5 shipping and 1 tax');
  PaymentGateway::create([
    'id' => 'manual_fixture', 'label' => 'Manual fixture', 'plugin' => 'manual',
    'status' => FALSE, 'configuration' => ['mode' => 'test'],
  ])->save();
  $order->getState()->applyTransitionById('place');
  $order->save();
  Payment::create([
    'payment_gateway' => 'manual_fixture', 'order_id' => $order->id(),
    'state' => 'completed', 'amount' => $order->getTotalPrice(),
  ])->save();
  Drupal::service('commerce_payment.order_updater')->updateOrder($order);
  $order->save();
}
finally {
  $switcher->switchBack();
}
$switcher->switchTo($users['seller']);
try {
  $check(Drupal::service('marketplace_order.sales')->canShip($order), 'seller shipment eligibility');
  foreach (['commerce_payment', 'marketplace_finance_transaction', 'marketplace_order_settlement'] as $table) {
    $check((int) $db->select($table, 't')->countQuery()->execute()->fetchField() === 1, "single $table");
  }
  $check(!$db->select('marketplace_autopay_review', 'r')->countQuery()->execute()->fetchField(), 'no automatic payment job');
  echo "Simulated USD 26 sale ready for parcel_seller at /seller/sales/" . $order->id() . PHP_EOL;
}
finally {
  $switcher->switchBack();
}
