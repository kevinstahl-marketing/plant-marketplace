<?php

declare(strict_types=1);

namespace Drupal\Tests\marketplace_auction\Unit;

use Drupal\marketplace_auction\ValueObject\ShippingSpecification;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

#[Group('marketplace_auction')]
final class ShippingSpecificationTest extends UnitTestCase {

  public function testOptionalUsRestrictions(): void {
    self::assertTrue(ShippingSpecification::servesRegion(NULL, 'US', NULL));
    self::assertTrue(ShippingSpecification::servesRegion('CA,TX', 'CA', 'ON'));
    self::assertTrue(ShippingSpecification::servesRegion('CA,TX', 'US', 'WI'));
    self::assertFalse(ShippingSpecification::servesRegion('CA,TX', 'US', 'ca'));
    self::assertFalse(ShippingSpecification::servesRegion('CA,TX', 'US', NULL));
    $this->expectException(\DomainException::class);
    new ShippingSpecification(250, 100, 200, 300, 2, 500, 'GB', 'CA');
  }

  public function testFlatShippingIsExplicit(): void {
    $package = [250, 100, 200, 300, 2];
    $legacy = new ShippingSpecification(...$package);
    self::assertArrayNotHasKey('flat_shipping_cents', $legacy->toFieldValues());
    $free = new ShippingSpecification(...[...$package, 0, 'CA,US']);
    self::assertSame(0, $free->toFieldValues()['flat_shipping_cents']);
    self::assertSame('CA,US', $free->toFieldValues()['shipping_destinations']);
    foreach ([[NULL, 'US'], [0, NULL], [-1, 'US'], [500, ''], [500, 'us'], [500, 'US,']] as $invalid) {
      try {
        new ShippingSpecification(...[...$package, ...$invalid]);
        self::fail('Incomplete or invalid delivery terms were accepted.');
      }
      catch (\DomainException $e) {
        self::assertStringContainsString('shipping terms', $e->getMessage());
      }
    }
  }

}
