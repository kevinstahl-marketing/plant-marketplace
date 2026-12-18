<?php

declare(strict_types=1);

namespace Drupal\marketplace_setup_test;

use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Isolates both HTTP and PHP requests from Stripe. Rejects all payment calls.
 */
final class SetupTransport implements EventSubscriberInterface, ClientInterface {

  public static function getSubscribedEvents(): array {
    return [KernelEvents::REQUEST => ['install', 500]];
  }

  public function install(): void {
    ApiRequestor::setHttpClient($this);
  }

  public function request($method, $absUrl, $headers, $params, $hasFile): array {
    $uid = (string) \Drupal::currentUser()->id();
    $data = match ($method . ' ' . parse_url($absUrl, PHP_URL_PATH)) {
      'get /v1/account' => ['object' => 'account', 'id' => 'acct_platform'],
      'get /v1/accounts/acct_grower' => [
        'object' => 'account', 'id' => 'acct_grower', 'country' => 'US',
        'metadata' => ['marketplace_creation_key' => 'fixture', 'marketplace_seller_id' => '1'],
        'details_submitted' => TRUE, 'charges_enabled' => TRUE, 'payouts_enabled' => TRUE,
        'capabilities' => ['transfers' => 'active'], 'requirements' => ['currently_due' => []],
      ],
      'post /v1/customers' => ['object' => 'customer', 'id' => 'cus_fixture', 'metadata' => $params['metadata']],
      'post /v1/checkout/sessions' => ['object' => 'checkout.session', 'id' => 'cs_fixture', 'customer' => 'cus_fixture',
        'url' => 'https://checkout.stripe.com/setup'],
      'get /v1/checkout/sessions/cs_fixture' => ['object' => 'checkout.session', 'id' => 'cs_fixture', 'customer' => 'cus_fixture',
        'client_reference_id' => $uid, 'mode' => 'setup', 'status' => 'complete', 'setup_intent' => 'seti_fixture'],
      'get /v1/setup_intents/seti_fixture' => ['object' => 'setup_intent', 'id' => 'seti_fixture', 'customer' => 'cus_fixture',
        'metadata' => ['marketplace_buyer_id' => $uid, 'marketplace_site' => \Drupal::config('system.site')->get('uuid')],
        'status' => 'succeeded', 'usage' => 'off_session', 'payment_method' => 'pm_fixture'],
      'get /v1/payment_methods/pm_fixture' => ['object' => 'payment_method', 'id' => 'pm_fixture', 'type' => 'card',
        'customer' => 'cus_fixture', 'card' => ['exp_year' => (int) gmdate('Y') + 3, 'exp_month' => 12]],
      default => throw new \LogicException('Unexpected Stripe request in browser fixture.'),
    };
    return [json_encode($data + ['livemode' => FALSE], JSON_THROW_ON_ERROR), 200, []];
  }

}
