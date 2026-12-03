<?php

declare(strict_types=1);

namespace Drupal\Tests\marketplace_connect\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\marketplace_connect\Enum\PaymentProtectionState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests allowed payment protection state transitions.
 */
#[Group('marketplace_connect')]
final class PaymentProtectionStateTest extends UnitTestCase {

  #[DataProvider('transitionProvider')]
  public function testTransition(
    PaymentProtectionState $from,
    PaymentProtectionState $to,
    bool $allowed,
  ): void {
    $this->assertSame(
      $allowed,
      $from->canTransitionTo($to),
    );
  }

  public static function transitionProvider(): array {
    $a = PaymentProtectionState::ACTIVE;
    $c = PaymentProtectionState::CANCELED;
    $s = PaymentProtectionState::SETTLED;

    return [
      'active remains active' => [$a, $a, TRUE],
      'active canceled' => [$a, $c, TRUE],
      'active settled' => [$a, $s, TRUE],
      'canceled reactivated' => [$c, $a, FALSE],
      'canceled remains canceled' => [$c, $c, TRUE],
      'canceled settled' => [$c, $s, FALSE],
      'settled reactivated' => [$s, $a, FALSE],
      'settled canceled' => [$s, $c, FALSE],
      'settled remains settled' => [$s, $s, TRUE],
    ];
  }

}
