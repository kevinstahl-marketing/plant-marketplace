<?php

declare(strict_types=1);

namespace Drupal\Tests\marketplace_connect\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\marketplace_connect\Enum\PaymentIntentAction;
use Drupal\marketplace_connect\Service\PaymentIntentLifecyclePolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests conservative payment lifecycle decisions.
 */
#[Group('marketplace_connect')]
final class PaymentIntentLifecyclePolicyTest extends UnitTestCase {

  #[DataProvider('cases')]
  public function testDecision(
    string $status,
    array $discrepancies,
    PaymentIntentAction $expected,
  ): void {
    $policy = new PaymentIntentLifecyclePolicy();

    $this->assertSame(
      $expected,
      $policy->decide($status, $discrepancies),
    );
  }

  public static function cases(): array {
    $rules = [
      'requires_payment_method' => [
        PaymentIntentAction::REUSE,
        PaymentIntentAction::CANCEL_AND_REPLACE,
      ],
      'requires_confirmation' => [
        PaymentIntentAction::REUSE,
        PaymentIntentAction::CANCEL_AND_REPLACE,
      ],
      'requires_action' => [
        PaymentIntentAction::WAIT,
        PaymentIntentAction::BLOCK,
      ],
      'processing' => [
        PaymentIntentAction::WAIT,
        PaymentIntentAction::BLOCK,
      ],
      'requires_capture' => [
        PaymentIntentAction::RECONCILE_AUTHORIZATION,
        PaymentIntentAction::BLOCK,
      ],
      'succeeded' => [
        PaymentIntentAction::RECONCILE_PAYMENT,
        PaymentIntentAction::BLOCK,
      ],
      'canceled' => [
        PaymentIntentAction::REPLACE_CANCELED,
        PaymentIntentAction::REPLACE_CANCELED,
      ],
      'unknown' => [
        PaymentIntentAction::BLOCK,
        PaymentIntentAction::BLOCK,
      ],
    ];

    $cases = [];

    foreach ($rules as $status => [$correct, $incorrect]) {
      $cases[$status . ' matching'] = [
        $status,
        [],
        $correct,
      ];

      $cases[$status . ' mismatching'] = [
        $status,
        ['amount mismatch'],
        $incorrect,
      ];
    }

    return $cases;
  }

}
