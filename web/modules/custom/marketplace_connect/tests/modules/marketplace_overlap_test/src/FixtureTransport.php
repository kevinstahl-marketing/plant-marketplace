<?php

declare(strict_types=1);

namespace Drupal\marketplace_overlap_test;

use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Serves only the local Stripe retrievals expected for the reserved order.
 */
final class FixtureTransport implements EventSubscriberInterface, ClientInterface {

  public static function getSubscribedEvents(): array {
    return [KernelEvents::REQUEST => ['install', 500]];
  }

  public function install(): void {
    ApiRequestor::setHttpClient($this);
  }

  public function request($method, $absUrl, $headers, $params, $hasFile): array {
    if ($method !== 'get') {
      throw new \LogicException('Unexpected Stripe mutation in the HTTP fixture.');
    }
    $data = match (parse_url($absUrl, PHP_URL_PATH)) {
      '/v1/account' => ['object' => 'account', 'id' => 'acct_platform'],
      '/v1/payment_intents/pi_fixture1' => \Drupal::state()->get('overlap.intent'),
      '/v1/charges/ch_fixture' => [
        'object' => 'charge', 'id' => 'ch_fixture', 'payment_intent' => 'pi_fixture1',
        'livemode' => FALSE, 'paid' => TRUE, 'captured' => TRUE, 'amount' => 1000,
        'amount_refunded' => 0, 'currency' => 'usd', 'disputed' => FALSE,
      ],
    };
    return [json_encode($data, JSON_THROW_ON_ERROR), 200, []];
  }

}
