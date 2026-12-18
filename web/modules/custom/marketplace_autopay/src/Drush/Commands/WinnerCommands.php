<?php

declare(strict_types=1);

namespace Drupal\marketplace_autopay\Drush\Commands;

use Consolidation\OutputFormatters\StructuredData\PropertyList;
use Drush\Attributes as CLI;
use Drush\Commands\DrushCommands;

/**
 * Reads worker and reconciliation evidence without loading or refreshing orders.
 */
final class WinnerCommands extends DrushCommands {

  /**
   * Inspect winner jobs and latest mismatches. Optionally scope to one order.
   */
  #[CLI\Command(name: 'marketplace:autopay-status')]
  #[CLI\Argument(name: 'orderId', description: 'Optional numeric order ID.')]
  public function status(?int $orderId = NULL): PropertyList {
    $db = \Drupal::database();
    $now = \Drupal::time()->getCurrentTime();
    $settings = \Drupal::config('marketplace_autopay.settings');
    $connect = \Drupal::config('marketplace_connect.settings');
    $enabled = $settings->get('automatic_charge_enabled') === TRUE
      && $connect->get('enabled') && $connect->get('payment_routing_enabled') && $connect->get('mode') === 'test';

    $jobs = $db->select('marketplace_autopay_review', 'r');
    if ($orderId !== NULL) {
      $jobs->condition('r.order_id', $orderId);
    }
    $counts = clone $jobs;
    $counts->fields('r', ['status', 'reason'])->groupBy('r.status')->groupBy('r.reason');
    $counts->addExpression('COUNT(*)', 'total');
    $groups = $counts->execute()->fetchAll(\PDO::FETCH_ASSOC);
    $jobs->leftJoin('marketplace_connect_payment_attempt', 'a', 'a.active_order_id = r.order_id');
    $jobs->leftJoin('commerce_payment', 'p', 'p.order_id = r.order_id AND p.remote_id = a.payment_intent_id');
    $jobs->leftJoin('marketplace_finance_payment_snapshot', 's', 's.commerce_payment_id = p.payment_id');
    $jobs->leftJoin('marketplace_finance_payment_snapshot', 'newer', 'newer.commerce_payment_id = p.payment_id AND newer.id > s.id');
    $jobs->isNull('newer.id');
    $jobs->fields('r', ['order_id', 'settlement_id', 'status', 'reason', 'due', 'review_until', 'changed', 'retries']);
    $jobs->addField('a', 'status', 'reservation');
    $jobs->addField('s', 'reconciliation_status', 'reconciliation');
    $mismatches = clone $jobs;
    $mismatches->condition('s.reconciliation_status', 'discrepancy');
    $mismatchCount = (int) $mismatches->countQuery()->execute()->fetchField();
    $mismatches->orderBy('r.order_id')->range(0, 25);
    if ($orderId === NULL) {
      $jobs->condition($jobs->orConditionGroup()->condition('r.status', 'paid', '<>')
        ->isNull('s.reconciliation_status')->condition('s.reconciliation_status', 'matched', '<>'));
    }
    $rows = $jobs->orderBy('r.due')->orderBy('r.order_id')->range(0, 25)->execute()->fetchAll(\PDO::FETCH_ASSOC);
    foreach ($rows as &$row) {
      $row['next_action'] = match ($row['status']) {
        'confirming' => 'retrieve_only',
        'manual' => $row['reservation'] === 'preparing' ? 'inspect_reservation' : 'buyer_checkout',
        'paid' => $row['reconciliation'] === 'matched' ? 'complete' : 'check_reconciliation',
        'prepare', 'initiating', 'review' => $enabled ? 'worker_revalidate' : 'disabled',
        default => 'operator_review',
      };
      $row['worker_due'] = in_array($row['next_action'], ['retrieve_only', 'worker_revalidate'], TRUE)
        && (int) $row['due'] <= $now;
    }
    unset($row);
    return new PropertyList([
      'charging_configured' => $enabled, 'review_minutes' => $settings->get('review_minutes'),
      'tax_destination_count' => count($settings->get('tax_estimates') ?? []),
      'counts' => $groups, 'jobs' => $rows, 'discrepancies' => $mismatchCount,
      'first_discrepant_order_ids' => $mismatches->execute()->fetchCol(),
    ]);
  }

}
