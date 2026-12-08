<?php

declare(strict_types=1);

namespace Drupal\Tests\marketplace_connect\Unit;

use Drupal\marketplace_connect\Service\PaymentIntentAttributesBuilder;
use Drupal\marketplace_connect\ValueObject\PaymentRoutingPlan;
use Drupal\marketplace_finance\ValueObject\PaymentAllocation;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests translation of marketplace allocations into Stripe attributes.
 */
#[Group('marketplace_connect')]
final class PaymentIntentAttributesBuilderTest extends UnitTestCase {

  #[DataProvider('allocationCases')]
  public function testBuild(
    int $merchandise,
    int $shipping,
    int $tax,
    int $commission,
    int $sellerProceeds,
    int $buyerTotal,
  ): void {

    $allocation = new PaymentAllocation(
      currency: 'USD',
      merchandise: $merchandise,
      shipping: $shipping,
      tax: $tax,
      commission: $commission,
      sellerProceeds: $sellerProceeds,
      buyerTotal: $buyerTotal,
    );

    $plan = new PaymentRoutingPlan(
      orderId: 3,
      agreementId: 4,
      sellerId: 1,
      platformAccountId: 'acct_platform',
      destinationAccountId: 'acct_seller',
      gatewayId: 'stripe_test',
      mode: 'test',
      allocation: $allocation,
    );

    $attributes = (new PaymentIntentAttributesBuilder())
      ->build($plan);

    self::assertSame($buyerTotal, $attributes['amount']);
    self::assertSame('usd', $attributes['currency']);

    self::assertSame([
      'destination' => 'acct_seller',
      'amount' => $sellerProceeds,
    ], $attributes['transfer_data']);

    self::assertSame([
      'marketplace_order_id' => '3',
      'marketplace_agreement_id' => '4',
      'marketplace_seller_id' => '1',
      'marketplace_commission' => (string) $commission,
      'marketplace_shipping' => (string) $shipping,
      'marketplace_tax' => (string) $tax,
      'marketplace_seller_proceeds' => (string) $sellerProceeds,
    ], $attributes['metadata']);

    self::assertArrayNotHasKey(
      'application_fee_amount',
      $attributes,
    );
  }

  public static function allocationCases(): array {
    return [
      'standard auction' => [
        5500, 0, 0, 550, 4950, 5500,
      ],
      'shipping and tax' => [
        10000, 1000, 825, 1000, 10000, 11825,
      ],
      'seller commission override' => [
        10000, 0, 0, 1500, 8500, 10000,
      ],
    ];
  }

}
