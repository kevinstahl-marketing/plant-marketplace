<?php

declare(strict_types=1);

namespace Drupal\Tests\marketplace_connect\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\marketplace_connect\Service\PaymentAllocationFingerprint;
use Drupal\marketplace_finance\ValueObject\PaymentAllocation;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests deterministic financial allocation fingerprints.
 */
#[Group('marketplace_connect')]
final class PaymentAllocationFingerprintTest extends UnitTestCase {

  public function testIdenticalAllocations(): void {
    $service = new PaymentAllocationFingerprint();

    $a = new PaymentAllocation(
      'USD', 5500, 1000, 500, 550, 5950, 7000,
    );

    $b = new PaymentAllocation(
      'USD', 5500, 1000, 500, 550, 5950, 7000,
    );

    $this->assertSame(
      $service->generate($a),
      $service->generate($b),
    );
  }

  public function testChangedDistribution(): void {
    $service = new PaymentAllocationFingerprint();

    $a = new PaymentAllocation(
      'USD', 5500, 1000, 500, 550, 5950, 7000,
    );

    $b = new PaymentAllocation(
      'USD', 5500, 500, 1000, 550, 5450, 7000,
    );

    $this->assertSame($a->buyerTotal, $b->buyerTotal);

    $this->assertNotSame(
      $service->generate($a),
      $service->generate($b),
    );
  }

  public function testChangedCommission(): void {
    $service = new PaymentAllocationFingerprint();

    $a = new PaymentAllocation(
      'USD', 5500, 0, 0, 550, 4950, 5500,
    );

    $b = new PaymentAllocation(
      'USD', 5500, 0, 0, 825, 4675, 5500,
    );

    $this->assertNotSame(
      $service->generate($a),
      $service->generate($b),
    );
  }

  public function testChangedTotal(): void {
    $service = new PaymentAllocationFingerprint();

    $a = new PaymentAllocation(
      'USD', 5500, 0, 0, 550, 4950, 5500,
    );

    $b = new PaymentAllocation(
      'USD', 5500, 1500, 0, 550, 6450, 7000,
    );

    $this->assertNotSame(
      $service->generate($a),
      $service->generate($b),
    );
  }

}
