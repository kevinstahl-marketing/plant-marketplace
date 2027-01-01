<?php

declare(strict_types=1);

namespace Drupal\marketplace_labels;

use Drupal\marketplace_auction\ValueObject\ShippingSpecification;
use GuzzleHttp\ClientInterface;

/** Test-only EasyPost v2 adapter. Never follows provider or document redirects. */
final class EasyPostProvider implements LabelProvider {

  private const HTTP = [
    'allow_redirects' => FALSE, 'connect_timeout' => 3, 'timeout' => 8,
    'http_errors' => FALSE, 'verify' => TRUE, 'cookies' => FALSE,
  ];

  public function __construct(
    private readonly ClientInterface $client,
    #[\SensitiveParameter] private readonly string $key,
    private readonly bool $buyEnabled,
    private readonly bool $refundEnabled,
  ) {}

  public static function create(ClientInterface $client): LabelProvider {
    $provider = getenv('RR_LABEL_PROVIDER') ?: 'local';
    if ($provider === 'local') {
      return new LocalProvider();
    }
    if ($provider !== 'easypost_test') {
      throw new \LogicException('Unknown sandbox label provider.');
    }
    return new self($client, (string) getenv('RR_EASYPOST_TEST_KEY'),
      getenv('RR_EASYPOST_TEST_BUY') === '1', getenv('RR_EASYPOST_TEST_REFUND') === '1');
  }

  public function purchasing(): bool {
    return $this->buyEnabled && $this->configured();
  }

  public function refunds(): bool {
    return $this->refundEnabled && $this->configured();
  }

  private function configured(): bool {
    return (bool) preg_match('/^EZTK[A-Za-z0-9_-]{16,}$/D', $this->key);
  }

  private function request(string $path, ?array $payload = NULL): array {
    if (!$this->configured()) {
      throw new \DomainException('EasyPost test credentials are unavailable.');
    }
    try {
      $options = self::HTTP + ['auth' => [$this->key, '']];
      if ($payload) {
        $options['json'] = $payload;
      }
      $response = $this->client->request($payload === NULL ? 'GET' : 'POST', 'https://api.easypost.com/v2/' . $path, $options);
      $data = json_decode((string) $response->getBody(), TRUE, 64, JSON_THROW_ON_ERROR);
      if (!in_array($response->getStatusCode(), [200, 201], TRUE) || ($data['mode'] ?? '') !== 'test') {
        throw new \UnexpectedValueException();
      }
      return $data;
    }
    catch (\Throwable) {
      // Transport exceptions may contain addresses, API responses or headers.
      throw new \DomainException('EasyPost could not verify the sandbox request.');
    }
  }

  private function address(array $address): array {
    $result = [
      'name' => trim(($address['given_name'] ?? '') . ' ' . ($address['family_name'] ?? '')),
      'street1' => $address['address_line1'] ?? '', 'street2' => $address['address_line2'] ?? '',
      'city' => $address['locality'] ?? '', 'state' => $address['administrative_area'] ?? '',
      'zip' => $address['postal_code'] ?? '', 'country' => $address['country_code'] ?? '',
      'company' => $address['organization'] ?? '',
    ];
    if ($result['country'] !== 'US' || !$result['name'] || !$result['street1'] || !$result['city']
      || !preg_match('/^[A-Z]{2}$/D', $result['state']) || !preg_match('/^\d{5}(-\d{4})?$/D', $result['zip'])
      || !empty($address['address_line3'])) {
      throw new \DomainException('Check the US origin and destination, including name, state and ZIP code.');
    }
    return $result;
  }

  private function cents(array $rate): ?int {
    if (($rate['currency'] ?? '') !== 'USD' || ($rate['mode'] ?? '') !== 'test'
      || !preg_match('/^(\d{1,6})\.(\d{2})$/D', (string) ($rate['rate'] ?? ''), $parts)) {
      return NULL;
    }
    return (int) $parts[1] * 100 + (int) $parts[2];
  }

  public function rates(ShippingSpecification $package, array $destination, array $origin, string $operation): array {
    $from = $this->address($origin);
    $to = $this->address($destination);
    $shipment = $this->request('shipments', ['shipment' => [
      'reference' => $operation, 'from_address' => $from, 'return_address' => $from,
      'to_address' => $to, 'options' => ['label_format' => 'PDF'],
      'parcel' => [
        'weight' => ceil($package->weightGrams / 28.349523125 * 100) / 100,
        'length' => ceil($package->lengthMm / 25.4 * 100) / 100,
        'width' => ceil($package->widthMm / 25.4 * 100) / 100,
        'height' => ceil($package->heightMm / 25.4 * 100) / 100,
      ],
    ]]);
    $id = $shipment['id'] ?? '';
    if (!preg_match('/^shp_[A-Za-z0-9]{1,48}$/D', $id) || ($shipment['reference'] ?? '') !== $operation || !empty($shipment['postage_label'])) {
      throw new \DomainException('Unexpected sandbox shipment. Request new rates.');
    }
    $rates = $ids = [];
    foreach ($shipment['rates'] ?? [] as $rate) {
      $price = $this->cents($rate);
      if (!$price || ($rate['shipment_id'] ?? '') !== $id || !in_array($rate['carrier'] ?? '', ['USPS', 'UPS'], TRUE)
        || !preg_match('/^rate_[A-Za-z0-9]{1,48}$/D', $rate['id'] ?? '')
        || !preg_match('/^[A-Za-z0-9 ._-]{1,48}$/D', $rate['service'] ?? '')) {
        continue;
      }
      $name = $rate['carrier'] . ' ' . $rate['service'];
      if (!isset($rates[$name]) || $price < $rates[$name]) {
        $rates[$name] = $price;
        $ids[$name] = $rate['id'];
      }
    }
    if (!$rates) {
      throw new \DomainException('No eligible USPS or UPS test rates. Check both addresses and the package.');
    }
    asort($rates);
    return ['rates' => $rates, 'ids' => $ids, 'shipment' => $id, 'provider' => 'easypost_test'];
  }

  public function purchase(string $operation, string $service, int $cents, array $quote, array $destination): ?array {
    $id = $quote['shipment'] ?? '';
    $rate = $quote['ids'][$service] ?? '';
    if (!$this->purchasing() || ($quote['provider'] ?? '') !== 'easypost_test'
      || !preg_match('/^shp_[A-Za-z0-9]{1,48}$/D', $id) || !preg_match('/^rate_[A-Za-z0-9]{1,48}$/D', $rate)) {
      return NULL;
    }
    $shipment = $this->request("shipments/$id/buy", ['rate' => ['id' => $rate]]);
    $selected = $shipment['selected_rate'] ?? [];
    $tracker = $shipment['tracker'] ?? [];
    $tracking = $shipment['tracking_code'] ?? '';
    if (($shipment['id'] ?? '') !== $id || ($shipment['reference'] ?? '') !== $operation
      || ($selected['id'] ?? '') !== $rate || ($selected['shipment_id'] ?? '') !== $id
      || ($selected['carrier'] ?? '') . ' ' . ($selected['service'] ?? '') !== $service
      || $this->cents($selected) !== $cents || !$tracking || ($tracker['tracking_code'] ?? '') !== $tracking
      || ($tracker['mode'] ?? '') !== 'test' || ($tracker['shipment_id'] ?? '') !== $id
      || !preg_match('/^trk_[A-Za-z0-9]{1,48}$/D', $tracker['id'] ?? '')) {
      throw new \UnexpectedValueException('Purchase requires provider review.');
    }
    $label = $shipment['postage_label'] ?? [];
    $url = $label['label_pdf_url'] ?? $label['label_url'] ?? '';
    if (!preg_match('~^https://easypost-files\.s3[.-]us-west-2\.amazonaws\.com/files/postage_label/[A-Za-z0-9/_-]+\.pdf(?:\?[^\s#]*)?$~D', $url)) {
      throw new \UnexpectedValueException('Document requires provider review.');
    }
    // Separate unauthenticated request. Never forward Basic auth to storage.
    $response = $this->client->request('GET', $url, self::HTTP + ['stream' => TRUE]);
    $body = $response->getBody();
    $pdf = \GuzzleHttp\Psr7\Utils::copyToString($body, 4194305);
    if ($response->getStatusCode() !== 200 || strlen($pdf) > 4194304 || !str_starts_with($pdf, '%PDF-') || !str_ends_with(rtrim($pdf), '%%EOF')) {
      throw new \UnexpectedValueException('PDF requires provider review.');
    }
    return ['tracking' => $tracking, 'tracker' => $tracker['id'], 'pdf' => $pdf];
  }

  public function refundStatus(string $shipment, string $operation, bool $submit): string {
    if (!preg_match('/^shp_[A-Za-z0-9]{1,48}$/D', $shipment) || ($submit && !$this->refunds())) {
      throw new \DomainException('Refund requests are disabled.');
    }
    $response = $submit ? $this->request("shipments/$shipment/refund", []) : $this->request("shipments/$shipment");
    if (($response['id'] ?? '') !== $shipment || ($response['reference'] ?? '') !== $operation) {
      throw new \UnexpectedValueException();
    }
    return match ($response['refund_status'] ?? '') {
      'submitted' => 'refund_pending',
      'refunded' => 'refunded',
      'rejected', 'not_applicable' => 'refund_rejected',
      default => 'refund_uncertain',
    };
  }

}
