<?php

declare(strict_types=1);

use Drupal\commerce_payment\Entity\PaymentGateway;
use Drupal\commerce_shipping\Entity\ShippingMethod;
use Drupal\commerce_store\Entity\Store;
use Drupal\commerce_tax\Entity\TaxType;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;

// Drush php:script. Read only unless explicitly provisioning an empty rehearsal.
$check = static function (bool $ok, string $item): void {
  if (!$ok) {
    throw new RuntimeException("Preflight failed for $item");
  }
};
$check((bool) preg_match('/^rr-commerce-[a-f0-9]{2,12}$/D', (string) getenv('DDEV_PROJECT')), 'disposable project');
$check((getenv('RR_LABEL_PROVIDER') ?: 'local') === 'local'
  && !getenv('RR_EASYPOST_TEST_BUY') && !getenv('RR_EASYPOST_TEST_REFUND'), 'local labels only');
$check(Drupal::installProfile() === 'standard' && Drupal::config('system.site')->get('uuid') === Drupal::service('config.storage.sync')->read('system.site')['uuid'], 'site identity');
foreach ([
  'system.mail' => ['interface.default' => 'test_mail_collector'],
  'automated_cron.settings' => ['interval' => 0],
  'user.settings' => ['register' => 'admin_only'],
  'marketplace_order.settings' => ['worker_uuid' => ''],
  'marketplace_connect.settings' => ['mode' => 'test', 'payment_routing_enabled' => FALSE],
  'marketplace_notifications.settings' => ['delivery_enabled' => FALSE],
  'marketplace_autopay.settings' => ['enrollment_enabled' => FALSE, 'automatic_charge_enabled' => FALSE, 'require_bid_enrollment' => FALSE],
  'commerce_order.commerce_order_type.auction_order' => [
    'third_party_settings.commerce_checkout.checkout_flow' => 'auction_checkout',
    'third_party_settings.commerce_shipping.shipment_type' => 'default',
  ],
] as $name => $settings) {
  foreach ($settings as $key => $expected) {
    $check(Drupal::config($name)->get($key) === $expected, "$name.$key");
  }
}
$entities = Drupal::entityTypeManager();
$storeUuid = Drupal::config('marketplace_order.settings')->get('store_uuid');
if (($extra[0] ?? '') === 'provision') {
  foreach (['commerce_store', 'commerce_order', 'commerce_payment', 'commerce_shipping_method', 'marketplace_auction_settlement'] as $type) {
    $check(!$entities->getStorage($type)->getQuery()->accessCheck(FALSE)->count()->execute(), "empty $type");
  }
  $check($entities->getStorage('user')->getQuery()->accessCheck(FALSE)->count()->execute() <= 2, 'fresh accounts');
  Store::create([
    'type' => 'online', 'uuid' => $storeUuid, 'status' => 1, 'is_default' => TRUE,
    'name' => 'Disposable nursery', 'mail' => 'store@example.invalid',
    'default_currency' => 'USD', 'timezone' => 'America/Chicago',
    'address' => ['country_code' => 'US', 'administrative_area' => 'WI', 'locality' => 'Madison', 'postal_code' => '53703', 'address_line1' => '100 Example Street'],
    'shipping_countries' => ['US'], 'tax_registrations' => ['US'],
  ])->save();
  User::create([
    'name' => 'fixture_worker', 'mail' => 'worker@example.invalid', 'status' => 1,
    'pass' => bin2hex(random_bytes(32)), 'roles' => ['marketplace_order_worker'],
  ])->save();
  ShippingMethod::create([
    'name' => 'Fixture parcel', 'status' => 1, 'plugin' => [
      'target_plugin_id' => 'flat_rate', 'target_plugin_configuration' => [
        'rate_label' => 'Parcel', 'rate_amount' => ['number' => '8', 'currency_code' => 'USD'],
      ],
    ],
  ])->save();
  TaxType::create([
    'id' => 'fixture', 'status' => TRUE, 'label' => 'Test tax', 'plugin' => 'custom',
    'configuration' => [
      'display_inclusive' => FALSE, 'display_label' => 'Tax', 'round' => TRUE,
      'rates' => [['id' => 'fixture', 'label' => 'Fixture', 'percentage' => '0.05']],
      'territories' => [['country_code' => 'US', 'administrative_area' => 'WI', 'included_postal_codes' => '53703']],
    ],
  ])->save();
  Drupal::configFactory()->getEditable('marketplace_autopay.settings')->set('tax_estimates', [[
    'country' => 'US', 'region' => 'WI', 'postal_code' => '53703', 'tax_type' => 'fixture',
    'basis_points' => 500, 'tax_shipping' => FALSE,
  ]])->save();
  PaymentGateway::load('stripe_test')->disable()->save();
  PaymentGateway::create([
    'id' => 'marketplace_stripe_test', 'label' => 'Marketplace sandbox', 'plugin' => 'marketplace_stripe',
    'status' => FALSE, 'configuration' => ['mode' => 'test', 'payment_method_usage' => 'single_use'],
  ])->save();
  Drupal::configFactory()->getEditable('marketplace_connect.settings')->set('gateway_id', 'marketplace_stripe_test')->save();
  Drupal::configFactory()->getEditable('system.site')->set('page.front', '/auctions')->save();
}

$store = $entities->getStorage('commerce_store')->loadDefault();
$check($store && $store->uuid() === $storeUuid && $store->isPublished() && $store->getDefaultCurrencyCode() === 'USD', 'USD store');
$check(TaxType::load('fixture')?->status() && count($entities->getStorage('commerce_shipping_method')->loadByProperties(['status' => 1])) === 1, 'tax and shipping');
$tax = TaxType::load('fixture')->getPlugin();
$address = clone $store->getAddress();
$check(count($tax->getMatchingZones($address)) === 1, 'fixture tax destination');
$outside = clone $address;
$outside->postal_code = '53704';
$check(!$tax->getMatchingZones($outside), 'fixture tax postal boundary');
$gateway = PaymentGateway::load(Drupal::config('marketplace_connect.settings')->get('gateway_id'));
$check($gateway && !$gateway->status() && $gateway->getPluginId() === 'marketplace_stripe' && $gateway->getPlugin()->getMode() === 'test', 'disabled test gateway');
$check(!$entities->getStorage('commerce_payment_gateway')->loadByProperties(['status' => TRUE]), 'no active gateway');
foreach (['marketplace_buyer' => 'place marketplace bids', 'marketplace_seller' => 'manage own marketplace sales', 'marketplace_order_worker' => 'create auction_order commerce_order'] as $role => $permission) {
  $check(Role::load($role)?->hasPermission($permission) && !Role::load($role)->isAdmin(), $role);
}
$check(Role::load('administrator')->isAdmin() && user_load_by_name('fixture_worker')->hasRole('marketplace_order_worker'), 'administrator and worker');
foreach (['marketplace_autopay.worker', 'marketplace_connect.payment_completion', 'marketplace_connect.readiness_policy', 'marketplace_notifications.delivery', 'marketplace_finance.stripe_reconciliation', 'marketplace_order.sales'] as $service) {
  Drupal::service($service);
}
$names = preg_grep('/^marketplace_/', Drupal::service('config.storage')->listAll('marketplace_'));
$check(count($names) >= 7, 'marketplace settings');
foreach ($names as $name) {
  $check(count(Drupal::service('config.typed')->get($name)->validate()) === 0, $name);
}
$check(!Drupal::entityDefinitionUpdateManager()->getChangeList(), 'entity schema');
echo 'Restricted Commerce preflight passed with ' . count($names) . " schemas.\n";
