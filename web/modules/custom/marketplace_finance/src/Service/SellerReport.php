<?php

declare(strict_types=1);

namespace Drupal\marketplace_finance\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Session\AccountInterface;
use Drupal\marketplace_order\Service\SellerSales;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

final class SellerReport {

  public function __construct(
    private readonly Connection $db,
    private readonly AccountInterface $actor,
    private readonly SellerSales $sales,
    private readonly TimeInterface $clock,
  ) {}

  public function period(string $period, string $from = '', string $to = ''): array {
    $today = (new \DateTimeImmutable('@' . $this->clock->getRequestTime()))->setTime(0, 0);
    $month = $today->modify('first day of this month');
    if ($period === 'custom') {
      $dates = [];
      foreach ([$from, $to] as $input) {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $input)) {
          throw new BadRequestHttpException('Use dates in YYYY-MM-DD format.');
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $input, new \DateTimeZone('UTC'));
        if (!$date || $date->format('Y-m-d') !== $input) {
          throw new BadRequestHttpException('Use dates in YYYY-MM-DD format.');
        }
        $dates[] = $date;
      }
      if ($dates[1] < $dates[0] || $dates[0]->diff($dates[1])->days >= 366) {
        throw new BadRequestHttpException('Choose an ordered range of up to 366 days.');
      }
      return $dates;
    }
    return match ($period) {
      'today' => [$today, $today],
      'week' => [$today->modify('-6 days'), $today],
      'month' => [$month, $today],
      'previous' => [$month->modify('-1 month'), $month->modify('-1 day')],
      '30' => [$today->modify('-29 days'), $today],
      default => throw new BadRequestHttpException('Choose an available reporting period.'),
    };
  }

  /** Cohort by agreement creation. Keep shipment and payment joins independent. */
  public function totals(\DateTimeImmutable $start, \DateTimeImmutable $end): array {
    $seller = $this->sales->sellerId($this->actor);
    if (!$seller) {
      throw new AccessDeniedHttpException();
    }
    $base = $this->db->select('marketplace_finance_transaction', 'f');
    $base->join('marketplace_order_settlement', 'm', 'm.order_id = f.order_id AND m.settlement_id = f.settlement_id');
    $base->join('marketplace_auction_settlement', 's', 's.id = m.settlement_id AND s.seller_profile_id = f.seller_id AND s.winner_id = f.buyer_id');
    $base->join('commerce_order', 'o', 'o.order_id = f.order_id AND o.uid = f.buyer_id');
    $base->condition('f.seller_id', $seller)->condition('f.currency', 'USD')
      ->condition('f.created', $start->getTimestamp(), '>=')
      ->condition('f.created', $end->modify('+1 day')->getTimestamp(), '<')
      ->condition('o.type', 'auction_order')->condition('o.state', 'canceled', '<>');
    $unpaid = clone $base;
    $result = ['outstanding' => (int) $unpaid->condition('o.balance__number', 0, '>')->countQuery()->execute()->fetchField()];
    $paid = clone $base;
    $paid->condition('o.state', ['fulfillment', 'completed'], 'IN')
      ->condition('o.balance__number', 0, '<=')->condition('o.balance__currency_code', 'USD')
      ->condition('o.total_price__number', 0, '>');
    $summary = clone $paid;
    $summary->addExpression('COUNT(*)', 'sales');
    foreach (['merchandise_amount', 'commission_amount', 'seller_proceeds'] as $field) {
      $summary->addExpression("SUM(f.$field)", $field);
    }
    $result += array_map('intval', $summary->execute()->fetchAssoc());
    $result['average'] = $result['sales'] ? (int) round($result['merchandise_amount'] / $result['sales']) : NULL;
    $rates = clone $paid;
    $rates->join('commerce_shipment', 'sh', 'sh.order_id = o.order_id');
    $rates->condition('sh.amount__currency_code', 'USD')->condition('sh.state', 'canceled', '<>');
    $rates->addExpression('SUM(ROUND(sh.amount__number * 100))');
    $result['shipment_rates'] = (int) $rates->execute()->fetchField();

    // Count a transfer only once, and only for a single unambiguous payment.
    $latest = clone $base;
    $latest->join('marketplace_finance_payment_snapshot', 'h', 'h.transaction_id = f.id');
    $latest->addExpression('MAX(h.id)', 'latest_id');
    $latest->groupBy('f.id')->having('COUNT(DISTINCT h.commerce_payment_id) = 1');
    $verified = $this->db->select('marketplace_finance_payment_snapshot', 'p');
    $verified->join($latest, 'last_seen', 'last_seen.latest_id = p.id');
    $verified->condition('p.reconciliation_status', 'matched')->condition('p.currency', 'USD')
      ->isNotNull('p.transfer_amount')->isNotNull('p.transfer_id')->condition('p.transfer_reversed', 0);
    $verifiedIds = clone $verified;
    $verifiedIds->addField('p', 'transaction_id');
    $verified->addExpression('SUM(p.transfer_amount)', 'verified_transfers');
    $verified->addExpression('SUM(p.stripe_refunded)', 'observed_refunds');
    $result += array_map('intval', $verified->execute()->fetchAssoc());
    $pending = clone $paid;
    $pending->leftJoin($verifiedIds, 'matched', 'matched.transaction_id = f.id');
    $pending->isNull('matched.transaction_id');
    $result['awaiting_verification'] = (int) $pending->countQuery()->execute()->fetchField();
    return $result;
  }

}
