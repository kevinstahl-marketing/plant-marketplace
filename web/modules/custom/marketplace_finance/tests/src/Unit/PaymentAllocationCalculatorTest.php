<?php

declare(strict_types=1);

namespace Drupal\Tests\marketplace_finance\Unit;

use Drupal\marketplace_finance\Service\PaymentAllocationCalculator;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests marketplace payment allocation invariants.
 */
#[Group('marketplace_finance')]
final class PaymentAllocationCalculatorTest extends UnitTestCase {

  private function agreement(): array {
    return [
      'currency' => 'USD',
      'merchandise_amount' => 10000,
      'commission_amount' => 1000,
      'seller_proceeds' => 9000,
    ];
  }

  public function testMerchandiseOnly(): void {
    $allocation = (new PaymentAllocationCalculator())->calculate(
      $this->agreement(), 0, 0, 10000,
    );

    self::assertSame(9000, $allocation->sellerProceeds);
    self::assertSame(1000, $allocation->platformRetained());
  }

  public function testShippingAndTax(): void {
    $allocation = (new PaymentAllocationCalculator())->calculate(
      $this->agreement(), 1000, 825, 11825,
    );

    self::assertSame(10000, $allocation->sellerProceeds);
    self::assertSame(1000, $allocation->commission);
    self::assertSame(825, $allocation->tax);
    self::assertSame(1825, $allocation->platformRetained());
    self::assertSame(11825, $allocation->buyerTotal);
  }

  public function testLockedCommission(): void {
    $agreement = $this->agreement();
    $agreement['commission_amount'] = 1500;
    $agreement['seller_proceeds'] = 8500;

    $allocation = (new PaymentAllocationCalculator())->calculate(
      $agreement, 1000, 0, 11000,
    );

    self::assertSame(9500, $allocation->sellerProceeds);
    self::assertSame(1500, $allocation->commission);
  }

  #[DataProvider('invalidAllocations')]
  public function testInvalidAllocation(
    array $overrides,
    int $shipping,
    int $tax,
    int $total,
  ): void {
    $this->expectException(\DomainException::class);

    (new PaymentAllocationCalculator())->calculate(
      array_replace($this->agreement(), $overrides),
      $shipping,
      $tax,
      $total,
    );
  }

  public static function invalidAllocations(): array {
    return [
      'unbalanced total' => [[], 1000, 0, 99999],
      'negative shipping' => [[], -100, 0, 9900],
      'negative tax' => [[], 0, -100, 9900],
      'invalid currency' => [['currency' => 'EUR'], 0, 0, 10000],
      'unbalanced agreement' => [['seller_proceeds' => 8000], 0, 0, 10000],
      'fractional cents' => [['commission_amount' => '1000.5'], 0, 0, 10000],
      'negative commission' => [['commission_amount' => -1000], 0, 0, 10000],
      'missing agreement value' => [['seller_proceeds' => NULL], 0, 0, 10000],
    ];
  }

}
