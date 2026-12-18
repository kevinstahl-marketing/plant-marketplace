<?php

declare(strict_types=1);

namespace Drupal\marketplace_autopay\Service;

/**
 * Calculates disclosed beta estimates and checks the final allocation in cents.
 */
final class BidEstimate {

  public static function tax(int $price, int $shipping, int $bps, bool $taxShipping): int {
    if ($price <= 0 || $price > 2147483647 || $shipping < 0 || $shipping > 2147483647 || $bps < 0 || $bps > 10000) {
      throw new \DomainException('Invalid quote terms.');
    }
    $base = $price + ($taxShipping ? $shipping : 0);
    return intdiv($base * $bps + 5000, 10000);
  }

  public static function covers(array $quote, int $winningPrice, int $shipping, int $tax): bool {
    if ($winningPrice < 1 || $winningPrice > $quote['maximum'] || $shipping < 0 || $shipping > $quote['shipping'] || $tax < 0) {
      return FALSE;
    }
    return $tax <= self::tax($winningPrice, $shipping, $quote['tax_bps'], $quote['tax_shipping'])
      && $winningPrice + $shipping + $tax <= $quote['total'];
  }

  public static function dollars(int $cents): string {
    return sprintf('%d.%02d', intdiv($cents, 100), $cents % 100);
  }

}
