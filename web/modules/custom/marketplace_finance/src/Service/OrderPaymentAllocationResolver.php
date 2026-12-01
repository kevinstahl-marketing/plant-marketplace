<?php

declare(strict_types=1);

namespace Drupal\marketplace_finance\Service;

use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_price\Price;
use Drupal\marketplace_finance\ValueObject\PaymentAllocation;

/**
 * Resolves a marketplace order into a validated financial allocation.
 */
final class OrderPaymentAllocationResolver {

  public function __construct(
    private readonly FinancialTransactionManager $transactions,
    private readonly PaymentAllocationCalculator $calculator,
  ) {}

  /**
   * Resolves the full commercial allocation, independently of payment state.
   *
   * This operation is read-only and does not authorize money movement.
   */
  public function resolve(OrderInterface $order): PaymentAllocation {
    if ($order->isNew() || $order->bundle() !== 'auction_order') {
      throw new \DomainException('Unsupported marketplace order.');
    }

    $agreement = $this->transactions->loadByOrder(
      (int) $order->id(),
    );

    if (!$agreement) {
      throw new \DomainException(
        'Order has no locked financial agreement.'
      );
    }

    if ((int) $agreement['buyer_id'] !== (int) $order->getCustomerId()
      || (int) $agreement['seller_id'] <= 0) {
      throw new \DomainException('Financial agreement ownership mismatch.');
    }

    $items = $order->getItems();

    if (count($items) !== 1) {
      throw new \DomainException(
        'Auction orders must contain exactly one item.'
      );
    }

    $item = reset($items);

    if ($item->bundle() !== 'auction_purchase'
      || \Drupal\commerce_price\Calculator::compare(
        $item->getQuantity(),
        '1',
      ) !== 0
      || !$item->getUnitPrice()) {
      throw new \DomainException('Invalid auction order item.');
    }

    $merchandise = $this->toCents($item->getUnitPrice());

    if ($merchandise !== (int) $agreement['merchandise_amount']) {
      throw new \DomainException(
        'Order merchandise differs from locked agreement.'
      );
    }

    $shipping = 0;
    $tax = 0;

    foreach ($order->collectAdjustments() as $adjustment) {
      if ($adjustment->isIncluded()) {
        throw new \DomainException(
          'Included adjustments are not supported.'
        );
      }

      $amount = $this->toCents($adjustment->getAmount());

      switch ($adjustment->getType()) {
        case 'shipping':
          $shipping += $amount;
          break;

        case 'tax':
          $tax += $amount;
          break;

        default:
          throw new \DomainException(
            'Unsupported order adjustment: '
            . $adjustment->getType()
          );
      }
    }

    $total = $order->getTotalPrice();

    if (!$total) {
      throw new \DomainException('Order total is unavailable.');
    }

    return $this->calculator->calculate(
      $agreement,
      $shipping,
      $tax,
      $this->toCents($total),
    );
  }

  /**
   * Converts USD prices into exact integer cents.
   */
  private function toCents(Price $price): int {
    if ($price->getCurrencyCode() !== 'USD') {
      throw new \DomainException('Unsupported allocation currency.');
    }

    if (!preg_match(
      '/^([0-9]+)(?:\.([0-9]+))?$/D',
      $price->getNumber(),
      $matches,
    )) {
      throw new \DomainException('Invalid allocation amount.');
    }

    $fraction = $matches[2] ?? '';

    if (strlen($fraction) > 2
      && trim(substr($fraction, 2), '0') !== '') {
      throw new \DomainException(
        'Allocation amount exceeds cent precision.'
      );
    }

    return ((int) $matches[1] * 100)
      + (int) substr(str_pad($fraction, 2, '0'), 0, 2);
  }

}
