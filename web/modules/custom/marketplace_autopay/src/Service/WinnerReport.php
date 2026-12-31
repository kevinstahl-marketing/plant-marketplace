<?php

declare(strict_types=1);

namespace Drupal\marketplace_autopay\Service;

use Drupal\Core\Database\Connection;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\State\StateInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Queue\QueueFactory;
use Drupal\marketplace_seller\Entity\Seller;

/**
 * Reads local auction operations without refreshing orders or calling Stripe.
 */
final class WinnerReport {

  public function __construct(
    private readonly Connection $database,
    private readonly TimeInterface $time,
    private readonly ConfigFactoryInterface $config,
    private readonly StateInterface $state,
    private readonly EntityTypeManagerInterface $entities,
    private readonly ModuleHandlerInterface $modules,
    private readonly QueueFactory $queues,
  ) {}

  public function status(?int $orderId = NULL, ?string $stage = NULL, bool $paginate = FALSE): array {
    $db = $this->database;
    $now = $this->time->getCurrentTime();
    $settings = $this->config->get('marketplace_autopay.settings');
    $connect = $this->config->get('marketplace_connect.settings');
    $enabled = $settings->get('automatic_charge_enabled') === TRUE
      && $connect->get('enabled') && $connect->get('payment_routing_enabled') && $connect->get('mode') === 'test';

    $jobs = $db->select('marketplace_autopay_review', 'r');
    if ($orderId !== NULL) {
      $jobs->condition('r.order_id', $orderId);
    }
    $due = clone $jobs;
    $due->condition('r.status', ['prepare', 'review', 'initiating', 'confirming'], 'IN')
      ->condition('r.due', $now, '<=');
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
    if ($stage !== NULL) {
      $jobs->condition('r.status', $stage);
    }
    $jobs->orderBy('r.due')->orderBy('r.order_id');
    $page = $paginate ? $jobs->extend(\Drupal\Core\Database\Query\PagerSelectExtender::class)->limit(25) : $jobs->range(0, 25);
    $rows = $page->execute()->fetchAll(\PDO::FETCH_ASSOC);
    foreach ($rows as &$row) {
      $row['unchanged_seconds'] = $row['changed'] ? max(0, $now - (int) $row['changed']) : NULL;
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
    $user = $this->config->get('user.settings');
    $buyer = $this->entities->getStorage('user_role')->load('marketplace_buyer');
    $permissions = $buyer ? $buyer->getPermissions() : [];
    $missing = array_values(array_diff([
      'place marketplace bids', 'create customer profile', 'view own customer profile', 'update own customer profile',
    ], $permissions));
    $state = $this->state;
    $notices = NULL;
    if ($this->modules->moduleExists('marketplace_notifications')) {
      $query = $db->select('marketplace_notice', 'n')->fields('n', ['status'])->groupBy('status');
      $query->addExpression('COUNT(*)', 'total');
      $notices = [
        'delivery_enabled' => $this->config->get('marketplace_notifications.settings')->get('delivery_enabled') === TRUE,
        'counts' => $query->execute()->fetchAllKeyed(),
        'pending_due' => (int) $db->select('marketplace_notice', 'n')
          ->condition('status', 'pending')->condition('available', $now, '<=')
          ->countQuery()->execute()->fetchField(),
        'oldest_due' => $db->select('marketplace_notice', 'n')->fields('n', ['available'])
          ->condition('status', 'pending')->condition('available', $now, '<=')
          ->orderBy('available')->range(0, 1)->execute()->fetchField() ?: NULL,
        'urgent_due' => (int) $db->select('marketplace_notice', 'n')->condition('status', 'pending')
          ->condition('priority', 1)->condition('available', $now, '<=')->countQuery()->execute()->fetchField(),
        'oldest_sending' => $db->select('marketplace_notice', 'n')->fields('n', ['available'])
          ->condition('status', 'sending')->orderBy('available')->range(0, 1)->execute()->fetchField() ?: NULL,
      ];
    }
    // Reporting is local. An account on file does not prove current Stripe
    // eligibility, and a zero balance does not authorize dispatch.
    $missingAccount = $db->select('marketplace_seller', 'g');
    $missingAccount->leftJoin('marketplace_connect_account', 'c',
      'c.seller_id = g.id AND c.mode = :mode AND c.stripe_account_id IS NOT NULL', [':mode' => 'test']);
    $missingAccount->condition('g.status', Seller::STATUS_ACTIVE)->isNull('c.id');
    $unshipped = $db->select('marketplace_order_settlement', 'm');
    $unshipped->join('marketplace_auction_settlement', 's', 's.id = m.settlement_id');
    $unshipped->join('commerce_order', 'o', 'o.order_id = m.order_id AND o.uid = s.winner_id');
    $unshipped->condition('s.outcome', 'sold')->condition('o.type', 'auction_order')
      ->condition('o.state', 'fulfillment')->condition('o.balance__number', 0)
      ->where('o.balance__currency_code = s.currency');
    return [
      'due_jobs' => (int) $due->countQuery()->execute()->fetchField(),
      'finance_queue_items' => $this->queues->get('marketplace_finance_reconciliation')->numberOfItems(),
      'active_sellers_without_test_account' => (int) $missingAccount->countQuery()->execute()->fetchField(),
      'zero_balance_fulfillment_count' => (int) $unshipped->countQuery()->execute()->fetchField(),
      'oldest_zero_balance_fulfillment_ids' => $unshipped->fields('m', ['order_id'])
        ->orderBy('m.created')->orderBy('m.order_id')->range(0, 25)->execute()->fetchCol(),
      'registration' => $user->get('register'), 'verify_email' => $user->get('verify_mail'),
      'missing_buyer_permissions' => $missing, 'enrollment_enabled' => $settings->get('enrollment_enabled'),
      'bid_enrollment_required' => $settings->get('require_bid_enrollment'),
      'last_worker_run' => $state->get('marketplace_autopay.last_worker_run'),
      'notifications' => $notices,
      'charging_configured' => $enabled, 'review_minutes' => $settings->get('review_minutes'),
      'tax_destination_count' => count($settings->get('tax_estimates') ?? []),
      'counts' => $groups, 'jobs' => $rows, 'discrepancies' => $mismatchCount,
      'first_discrepant_order_ids' => $mismatches->execute()->fetchCol(),
    ];
  }

}
