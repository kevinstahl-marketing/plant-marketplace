<?php

declare(strict_types=1);

namespace Drupal\marketplace_autopay\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Link;
use Drupal\Core\Url;

/**
 * Operational counts without buyer details, private offers or Stripe references.
 */
final class OperationsController extends ControllerBase {

  public function overview(): array {
    $stage = \Drupal::request()->query->get('stage');
    $report = \Drupal::service('marketplace_autopay.winner_report')->status(NULL, $stage, TRUE);
    $sales = \Drupal::service('marketplace_order.settlement_report')->status();
    $flag = fn ($value) => $value ? $this->t('Enabled') : $this->t('Disabled');
    $date = fn ($time) => $time ? \Drupal::service('date.formatter')->format((int) $time, 'short') : $this->t('None recorded');
    $build = ['#cache' => ['max-age' => 0, 'contexts' => ['user.permissions']]];
    $build['summary'] = [
      '#type' => 'table',
      '#caption' => $this->t('Worker and enrollment checks'),
      '#rows' => [
        [$this->t('Last cron'), $date($sales['last_cron'])],
        [$this->t('Last winner worker run'), $date($report['last_worker_run'])],
        [$this->t('Auctions due to open'), $sales['due_to_open']],
        [$this->t('Auctions due to close'), $sales['due_to_close']],
        [$this->t('Oldest overdue close'), $date($sales['oldest_due_close'])],
        [$this->t('Published USD store'), $sales['published_usd_store'] ? $this->t('Ready') : $this->t('Unavailable')],
        [$this->t('Pending settlement IDs (first 25)'), implode(', ', $sales['first_pending_settlement_ids']) ?: '—'],
        [$this->t('Failed settlement IDs in last handoff'), implode(', ', $sales['last_order_batch']['failed_ids'] ?? []) ?: '—'],
        [$this->t('Failed auction IDs in last lifecycle run'), implode(', ', $sales['last_lifecycle_batch']['failed_ids'] ?? []) ?: '—'],
        [$this->t('Unpaid order IDs (oldest 25)'), implode(', ', $sales['oldest_outstanding_order_ids']) ?: '—'],
        [$this->t('Winner review period (minutes)'), $report['review_minutes']],
        [$this->t('Settlement worker'), $sales['worker']],
        [$this->t('Sold settlements awaiting orders'), $sales['pending_sold']],
        [$this->t('Orders with outstanding balances'), $sales['outstanding_balance_count']],
        [$this->t('Registration policy'), $report['registration']],
        [$this->t('Email verification'), $flag($report['verify_email'])],
        [$this->t('Missing buyer role permissions'), implode(', ', $report['missing_buyer_permissions']) ?: $this->t('None')],
        [$this->t('Card enrollment'), $flag($report['enrollment_enabled'])],
        [$this->t('Bid enrollment requirement'), $flag($report['bid_enrollment_required'])],
        [$this->t('Configured tax estimates'), $report['tax_destination_count']],
        [$this->t('Automatic test charging and routing'), $flag($report['charging_configured'])],
        [$this->t('Winner jobs due, including paused jobs'), $report['due_jobs']],
        [$this->t('Reconciliation queue items, including leased retries'), $report['finance_queue_items']],
        [$this->t('Active sellers without a linked test account'), $report['active_sellers_without_test_account']],
        [$this->t('Zero-balance orders awaiting fulfillment'), $report['zero_balance_fulfillment_count']],
        [$this->t('Oldest 25 awaiting fulfillment, subject to dispatch checks'), implode(', ', $report['oldest_zero_balance_fulfillment_ids']) ?: '—'],
        [$this->t('Reconciliation discrepancies'), $report['discrepancies']],
      ],
    ];
    $build['counts'] = [
      '#type' => 'table', '#caption' => $this->t('All winner jobs'),
      '#header' => [$this->t('Stage'), $this->t('Reason'), $this->t('Count')],
      '#rows' => array_map(static fn (array $row) => array_values($row), $report['counts']),
      '#empty' => $this->t('No winner jobs recorded.'),
    ];
    $filters = [Link::createFromRoute($this->t('All unresolved stages'), 'marketplace_autopay.operations')];
    foreach (array_unique(array_column($report['counts'], 'status')) as $status) {
      $filters[] = $stage === $status ? $status : Link::createFromRoute($status, 'marketplace_autopay.operations', [],
        ['query' => ['stage' => $status]]);
    }
    $build['filters'] = ['#theme' => 'item_list', '#title' => $this->t('Filter unresolved orders'), '#items' => $filters];
    $build['jobs'] = [
      '#type' => 'table', '#caption' => $this->t('Unresolved orders'),
      '#header' => [$this->t('Order'), $this->t('Stage'), $this->t('Reason'), $this->t('Next action'),
        $this->t('Next worker check'), $this->t('Time since last change'), $this->t('Retries'), $this->t('Reconciliation')],
      '#empty' => $this->t('No outstanding winner jobs.'),
      '#rows' => [],
    ];
    foreach ($report['jobs'] as $row) {
      $scheduled = in_array($row['next_action'], ['retrieve_only', 'worker_revalidate'], TRUE);
      $build['jobs']['#rows'][] = [
        $row['order_id'], $row['status'], $row['reason'], $row['next_action'],
        $scheduled ? ($row['worker_due'] ? $this->t('Due') : $date($row['due'])) : '—',
        $row['unchanged_seconds'] === NULL ? '—' : \Drupal::service('date.formatter')->formatInterval($row['unchanged_seconds']),
        $row['retries'], $row['reconciliation'] ?: '—',
      ];
    }
    $build['pager'] = ['#type' => 'pager'];
    if ($report['notifications']) {
      $counts = $report['notifications']['counts'];
      $build['notices'] = [
        '#type' => 'table', '#caption' => $this->t('Notifications'),
        '#rows' => [
          [$this->t('External delivery'), $flag($report['notifications']['delivery_enabled'])],
          [$this->t('Pending'), $counts['pending'] ?? 0],
          [$this->t('Pending and due'), $report['notifications']['pending_due']],
          [$this->t('Urgent notices due'), $report['notifications']['urgent_due']],
          [$this->t('Oldest pending deadline'), $date($report['notifications']['oldest_due'])],
          [$this->t('Oldest delivery still in progress'), $date($report['notifications']['oldest_sending'])],
          [$this->t('Delivery failures'), $counts['failed'] ?? 0],
          [$this->t('Uncertain delivery'), $counts['review'] ?? 0],
          [$this->t('In progress'), $counts['sending'] ?? 0],
        ],
      ];
    }
    $links = [];
    foreach ([
      'marketplace_notifications.reports' => $this->t('Reported conversations'),
      'marketplace_order.reviews' => $this->t('Moderate grower reviews'),
      'entity.commerce_order.collection' => $this->t('Manage orders'),
      'marketplace_finance.overview' => $this->t('Review marketplace finances'),
    ] as $route => $label) {
      $url = Url::fromRoute($route);
      if ($url->access()) {
        $links[] = Link::fromTextAndUrl($label, $url);
      }
    }
    if ($links) {
      $build['links'] = ['#theme' => 'item_list', '#items' => $links];
    }
    return $build;
  }

}
