<?php

declare(strict_types=1);

namespace Drupal\Tests\marketplace_connect\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\marketplace_connect\Service\PaymentIntentConsistencyChecker;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests detection of inconsistent Stripe payment instructions.
 */
#[Group('marketplace_connect')]
final class PaymentIntentConsistencyCheckerTest extends UnitTestCase {

  #[DataProvider('cases')]
  public function testDiscrepancies(
    array $actual,
    array $wanted,
  ): void {
    $checker = new PaymentIntentConsistencyChecker();

    $this->assertSame(
      $wanted,
      $checker->discrepancies(self::expected(), $actual),
    );
  }

  private static function expected(): array {
    return [
      'amount' => 5500,
      'currency' => 'usd',
      'transfer_data' => [
        'destination' => 'acct_test_seller',
        'amount' => 4950,
      ],
      'metadata' => [
        'marketplace_order_id' => '3',
        'marketplace_commission' => '550',
      ],
    ];
  }

  public static function cases(): array {
    $base = self::expected();

    return [
      'correct payment' => [
        $base, [],
      ],
      'incorrect amount' => [
        array_replace($base, ['amount' => 7000]),
        ['amount mismatch'],
      ],
      'incorrect currency' => [
        array_replace($base, ['currency' => 'eur']),
        ['currency mismatch'],
      ],
      'incorrect seller' => [
        array_replace_recursive($base, [
          'transfer_data' => ['destination' => 'acct_wrong'],
        ]),
        ['transfer_data.destination mismatch'],
      ],
      'incorrect proceeds' => [
        array_replace_recursive($base, [
          'transfer_data' => ['amount' => 4000],
        ]),
        ['transfer_data.amount mismatch'],
      ],
      'incorrect commission' => [
        array_replace_recursive($base, [
          'metadata' => ['marketplace_commission' => '1000'],
        ]),
        ['metadata.marketplace_commission mismatch'],
      ],
      'missing transfer' => [
        array_replace($base, ['transfer_data' => NULL]),
        [
          'transfer_data.destination mismatch',
          'transfer_data.amount mismatch',
        ],
      ],
      'unexpected application fee' => [
        array_replace($base, ['application_fee_amount' => 100]),
        ['Unexpected application_fee_amount'],
      ],
      'unexpected settlement account' => [
        array_replace($base, ['on_behalf_of' => 'acct_other']),
        ['Unexpected on_behalf_of'],
      ],
      'additional metadata' => [
        array_replace_recursive($base, [
          'metadata' => ['unrelated_key' => 'value'],
        ]),
        [],
      ],
    ];
  }

}
