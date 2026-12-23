<?php

declare(strict_types=1);

namespace Drupal\marketplace_order\Service;

use Drupal\Core\Database\Connection;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\State\StateInterface;
use Drupal\Core\Entity\EntityRepositoryInterface;

use Drupal\marketplace_auction\Entity\Auction;
use Drupal\marketplace_auction\Entity\AuctionSettlement;

/**
 * Reads local auction operations without refreshing orders or calling Stripe.
 */
final class SettlementReport {

  public function __construct(
    private readonly Connection $database,
    private readonly TimeInterface $time,
    private readonly ConfigFactoryInterface $config,
    private readonly StateInterface $state,
    private readonly EntityRepositoryInterface $repository,
  ) {}

  public function status(): array {
    $db = $this->database;
    $now = $this->time->getCurrentTime();
    $due = $db->select('marketplace_auction', 'a')->condition('status', [Auction::STATUS_OPEN, Auction::STATUS_SCHEDULED], 'IN')
      ->condition('ends_at', $now, '<=');
    $opening = $db->select('marketplace_auction', 'a')->condition('status', Auction::STATUS_SCHEDULED)
      ->condition('starts_at', $now, '<=')->condition('ends_at', $now, '>');
    $pending = $db->select('marketplace_auction_settlement', 's');
    $pending->leftJoin('marketplace_order_settlement', 'm', 'm.settlement_id = s.id');
    $pending->condition('s.outcome', AuctionSettlement::OUTCOME_SOLD)->isNull('m.settlement_id');

    // Only count mapped sales with a recorded outstanding Commerce balance.
    $unpaid = $db->select('marketplace_order_settlement', 'm');
    $unpaid->join('marketplace_auction_settlement', 's', 's.id = m.settlement_id');
    $unpaid->join('commerce_order', 'o', 'o.order_id = m.order_id AND o.uid = s.winner_id');
    $unpaid->condition('s.outcome', AuctionSettlement::OUTCOME_SOLD)
      ->condition('o.type', 'auction_order')
      ->condition('o.state', 'canceled', '<>')
      ->where('o.balance__currency_code = s.currency')
      ->condition('o.balance__number', 0, '>');

    $settings = $this->config->get('marketplace_order.settings');
    $repo = $this->repository;
    $uuid = $settings->get('worker_uuid');
    $worker = $uuid ? $repo->loadEntityByUuid('user', $uuid) : NULL;
    $storeId = $settings->get('store_uuid');
    $store = $storeId ? $repo->loadEntityByUuid('commerce_store', $storeId) : NULL;
    $workerReady = $worker && $worker->isActive() && (int) $worker->id() !== 1 && $worker->hasRole('marketplace_order_worker');
    $state = $this->state;
    return [
      'automated_cron_interval' => $this->config->get('automated_cron.settings')->get('interval'),
      'last_cron' => $state->get('system.cron_last'),
      'worker' => $uuid ? ($workerReady ? 'ready' : 'invalid') : 'disabled',
      'published_usd_store' => $store && $store->isPublished() && $store->getDefaultCurrencyCode() === 'USD',
      'due_to_open' => (int) $opening->countQuery()->execute()->fetchField(),
      'due_to_close' => (int) $due->countQuery()->execute()->fetchField(),
      'oldest_due_close' => $due->fields('a', ['ends_at'])->orderBy('ends_at')->range(0, 1)->execute()->fetchField() ?: NULL,
      'pending_sold' => (int) $pending->countQuery()->execute()->fetchField(),
      'first_pending_settlement_ids' => $pending->fields('s', ['id'])->orderBy('id')->range(0, 25)->execute()->fetchCol(),
      'outstanding_balance_count' => (int) $unpaid->countQuery()->execute()->fetchField(),
      'oldest_outstanding_order_ids' => $unpaid->fields('m', ['order_id'])
        ->orderBy('m.created')->orderBy('m.order_id')->range(0, 25)->execute()->fetchCol(),
      'last_lifecycle_batch' => $state->get('marketplace_auction.last_batch'),
      'last_order_batch' => $state->get('marketplace_order.last_batch'),
    ];
  }

}
