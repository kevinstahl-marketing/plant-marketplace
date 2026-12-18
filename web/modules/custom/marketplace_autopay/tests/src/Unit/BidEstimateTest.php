<?php

declare(strict_types=1);

namespace Drupal\Tests\marketplace_autopay\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\marketplace_autopay\Service\BidEstimate;
use PHPUnit\Framework\Attributes\Group;

#[Group('marketplace_autopay')]
final class BidEstimateTest extends UnitTestCase {

  public function testComponentLimitsAtTheWinningPrice(): void {
    $quote = ['maximum' => 10000, 'shipping' => 500, 'tax_bps' => 825, 'tax_shipping' => TRUE, 'total' => 11366];
    self::assertSame(866, BidEstimate::tax(10000, 500, 825, TRUE));
    self::assertSame(825, BidEstimate::tax(10000, 500, 825, FALSE));
    self::assertSame(413, BidEstimate::tax(4500, 500, 825, TRUE));
    self::assertTrue(BidEstimate::covers($quote, 4500, 500, 413));
    self::assertFalse(BidEstimate::covers($quote, 4500, 500, 414));
    self::assertFalse(BidEstimate::covers($quote, 4500, 501, 0));
    self::assertFalse(BidEstimate::covers($quote, 10001, 0, 0));
    self::assertFalse(BidEstimate::covers($quote, 0, 500, 0));
    $quote['total'] = 5412;
    self::assertFalse(BidEstimate::covers($quote, 4500, 500, 413));
  }

}
