<?php

declare(strict_types=1);

use Drupal\marketplace_connect\Plugin\Commerce\PaymentGateway\GuardedStripePaymentElement;
use Symfony\Component\HttpFoundation\Request;

// In-memory configuration only. Never create or confirm an intent.
$config = \Drupal::config('marketplace_connect.settings');
if (!$config->get('enabled') || $config->get('mode') !== 'test' || $config->get('payment_routing_enabled')) {
  throw new RuntimeException('Requires disabled routing and Stripe test mode.');
}
$id = 'marketplace_stripe_test';
$settings = $config->getRawData();
$settings['gateway_id'] = $id;
$settings['payment_routing_enabled'] = TRUE;
$config->setModuleOverride($settings);
$gatewayConfig = \Drupal::config('commerce_payment.commerce_payment_gateway.' . $id);
$override = $gatewayConfig->getRawData();
$override['status'] = TRUE;
$secret = bin2hex(random_bytes(32));
$override['configuration']['webhook_signing_secret'] = $secret;
$gatewayConfig->setModuleOverride($override);
$entities = \Drupal::entityTypeManager();
$order = $entities->getStorage('commerce_order')->load(3);
$storage = $entities->getStorage('commerce_payment_gateway');
$storage->resetCache();
$gateways = $storage->loadMultipleForOrder($order);
if (array_keys($gateways) !== [$id]) {
  throw new RuntimeException('Incorrect checkout gateway list.');
}
$gateway = $gateways[$id]->getPlugin();
$native = $storage->load('stripe_test')->getPlugin();
if (!$native instanceof GuardedStripePaymentElement) {
  throw new RuntimeException('Native gateway guard missing.');
}
echo "PASS: Commerce offers only the dedicated test gateway.\n";

$payload = json_encode([
  'id' => 'evt_fixture', 'object' => 'event', 'livemode' => FALSE,
  'type' => 'payment_intent.succeeded',
  'data' => ['object' => ['object' => 'payment_intent', 'id' => 'pi_fixture',
    'metadata' => ['order_id' => '3']]],
], JSON_THROW_ON_ERROR);
$request = Request::create('/', 'POST', [], [], [], [], $payload);
if ($gateway->onNotify($request)->getStatusCode() !== 400) {
  throw new RuntimeException('Unsigned event accepted.');
}
$time = time();
$signature = hash_hmac('sha256', "$time.$payload", $secret);
$request->headers->set('Stripe-Signature', "t=$time,v1=$signature");
if ($gateway->onNotify($request)->getStatusCode() !== 200) {
  throw new RuntimeException('Signed unrelated event failed.');
}
$event = \Stripe\Event::constructFrom(json_decode($payload, TRUE));
$event->data->object->metadata['marketplace_order_id'] = '3';
if ($native->processWebHook(NULL, $event)?->getStatusCode() !== 200) {
  throw new RuntimeException('Native gateway did not skip marketplace intent.');
}
echo "PASS: Unsigned request rejected and cross-gateway events skipped.\n";
