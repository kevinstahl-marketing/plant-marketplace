<?php

declare(strict_types=1);

namespace Drupal\Tests\marketplace_labels\Unit;

use Drupal\marketplace_auction\ValueObject\ShippingSpecification;
use Drupal\marketplace_labels\EasyPostProvider;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('marketplace_labels')]
final class EasyPostProviderTest extends TestCase {

  private const ADDRESS = [
    'given_name' => 'Test', 'family_name' => 'Buyer', 'country_code' => 'US',
    'locality' => 'Madison', 'administrative_area' => 'WI', 'postal_code' => '53703', 'address_line1' => '100 Example St',
  ];

  public function testNoExternalPurchaseWithoutSeparateOptIn(): void {
    $client = $this->createMock(ClientInterface::class);
    $client->expects(self::never())->method('request');
    foreach (['', 'EZAK' . bin2hex(random_bytes(20)), 'EZTK' . bin2hex(random_bytes(20))] as $key) {
      $enabled = !str_starts_with($key, 'EZTK');
      $adapter = new EasyPostProvider($client, $key, $enabled, $enabled);
      self::assertFalse($adapter->purchasing());
      self::assertFalse($adapter->refunds());
      self::assertNull($adapter->purchase('key', 'UPS Ground', 470, [
        'provider' => 'easypost_test', 'shipment' => 'shp_test', 'ids' => ['UPS Ground' => 'rate_1'],
      ], []));
    }
  }

  public static function badResponses(): array {
    return [
      ['production', 'key', 'USD'], ['test', 'wrong', 'USD'], ['test', 'key', 'CAD'],
    ];
  }

  #[DataProvider('badResponses')]
  public function testRejectWrongModeReferenceOrCurrency(string $mode, string $reference, string $currency): void {
    $client = $this->createMock(ClientInterface::class);
    $client->expects(self::once())->method('request')->willReturn(new Response(201, [], json_encode([
      'mode' => $mode, 'id' => 'shp_test', 'reference' => $reference, 'rates' => [[
        'id' => 'rate_test', 'mode' => 'test', 'shipment_id' => 'shp_test', 'currency' => $currency,
        'rate' => '4.00', 'carrier' => 'UPS', 'service' => 'Ground',
      ]],
    ], JSON_THROW_ON_ERROR)));
    $this->expectException(\DomainException::class);
    (new EasyPostProvider($client, 'EZTK' . bin2hex(random_bytes(20)), FALSE, FALSE))
      ->rates(new ShippingSpecification(100, 100, 100, 100, 1), self::ADDRESS, self::ADDRESS, 'key');
  }

  public function testNoArbitraryDocumentFetch(): void {
    $client = $this->createMock(ClientInterface::class);
    $client->expects(self::once())->method('request')->willReturn(new Response(200, [], json_encode([
      'mode' => 'test', 'id' => 'shp_test', 'reference' => 'key', 'selected_rate' => [
        'id' => 'rate_test', 'mode' => 'test', 'shipment_id' => 'shp_test', 'currency' => 'USD',
        'rate' => '4.00', 'carrier' => 'UPS', 'service' => 'Ground',
      ],
      'tracking_code' => 'TEST', 'tracker' => [
        'id' => 'trk_abc', 'shipment_id' => 'shp_test', 'mode' => 'test', 'tracking_code' => 'TEST',
      ],
      'postage_label' => ['label_pdf_url' => 'https://example.invalid/label.pdf'],
    ], JSON_THROW_ON_ERROR)));
    $this->expectException(\UnexpectedValueException::class);
    $this->expectExceptionMessage('Document requires provider review.');
    (new EasyPostProvider($client, 'EZTK' . bin2hex(random_bytes(20)), TRUE, FALSE))
      ->purchase('key', 'UPS Ground', 400, [
        'provider' => 'easypost_test', 'shipment' => 'shp_test', 'ids' => ['UPS Ground' => 'rate_test'],
      ], []);
  }

}
