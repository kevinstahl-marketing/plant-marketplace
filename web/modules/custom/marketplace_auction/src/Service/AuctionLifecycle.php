<?php

declare(strict_types=1);

namespace Drupal\marketplace_auction\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\marketplace_auction\Entity\Auction;

/**
 * Manages automatic auction status transitions.
 */
final class AuctionLifecycle {

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly Connection $database,
    private readonly TimeInterface $time,
    private readonly AuctionSettlementManager $settlementManager,
  ) {}

  /**
   * Processes auctions whose scheduled transitions are due.
   */
  public function processDueAuctions(int $limit = 100): array {

    $now = $this->time->getCurrentTime();
    $closing = $this->dueBatch('ends_at', $now, $limit);
    $opening = $this->dueBatch('starts_at', $now, $limit);
    $failed = [];

    $results = [
      'opened' => 0,
      'closed' => 0,
      'unchanged' => 0,
    ];

    foreach (array_unique(array_merge(
      array_keys($closing),
      array_keys($opening)
    )) as $id) {
      try {
        $result = $this->processAuction((int) $id);
        $results[$result]++;
      }
      catch (\Exception $e) {
        $failed[] = (int) $id;
        \Drupal::logger('marketplace_auction')->error('Auction @id could not transition (@type).', [
          '@id' => $id, '@type' => get_class($e),
        ]);
      }
    }

    $state = \Drupal::state();
    foreach (['ends_at' => $closing, 'starts_at' => $opening] as $field => $rows) {
      $last = array_key_last($rows);
      $state->set('marketplace_auction.cursor.' . $field, $last !== NULL && count($rows) === $limit
        ? ['time' => (int) $rows[$last], 'id' => (int) $last] : NULL);
    }
    $state->set('marketplace_auction.last_batch', ['time' => $now, 'failed_ids' => $failed] + $results);
    return $results;
  }

  /**
   * Pages through due transitions so a full batch of failures cannot block later IDs.
   */
  private function dueBatch(string $field, int $now, int $limit): array {
    $query = $this->database->select('marketplace_auction', 'a')->fields('a', ['id', $field]);
    if ($field === 'starts_at') {
      $query->condition('status', Auction::STATUS_SCHEDULED)->condition('ends_at', $now, '>');
    }
    else {
      $query->condition('status', [Auction::STATUS_OPEN, Auction::STATUS_SCHEDULED], 'IN');
    }
    $cursor = \Drupal::state()->get('marketplace_auction.cursor.' . $field);
    if ($cursor) {
      $after = $query->andConditionGroup()->condition($field, $cursor['time'])->condition('id', $cursor['id'], '>');
      $query->condition($query->orConditionGroup()->condition($field, $cursor['time'], '>')->condition($after));
    }
    return $query->condition($field, $now, '<=')->orderBy($field)->orderBy('id')
      ->range(0, $limit)->execute()->fetchAllKeyed();
  }

  /**
   * Safely processes one auction.
   */
  public function processAuction(int $auctionId): string {

    $storage = $this->entityTypeManager
      ->getStorage('marketplace_auction');

    $transaction = $this->database->startTransaction();

    try {
      // Use the same row lock as BidManager.
      $exists = $this->database
        ->select('marketplace_auction', 'a')
        ->fields('a', ['id'])
        ->condition('id', $auctionId)
        ->forUpdate()
        ->execute()
        ->fetchField();

      if (!$exists) {
        unset($transaction);
        return 'unchanged';
      }

      $storage->resetCache([$auctionId]);
      $auction = $storage->load($auctionId);

      if (!$auction instanceof Auction) {
        unset($transaction);
        return 'unchanged';
      }

      $now = $this->time->getCurrentTime();
      $status = $auction->get('status')->value;
      $starts = (int) $auction->get('starts_at')->value;
      $ends = (int) $auction->get('ends_at')->value;

      $result = 'unchanged';

      if (in_array($status, [
        Auction::STATUS_OPEN,
        Auction::STATUS_SCHEDULED,
      ], TRUE) && $now >= $ends) {

        // Record the final outcome within the same locked transaction.
        $this->settlementManager->settle($auction, $now);

        $auction->set('status', Auction::STATUS_CLOSED);
        $auction->save();

        $result = 'closed';
      }
      elseif (
        $status === Auction::STATUS_SCHEDULED
        && $now >= $starts
        && $now < $ends
      ) {
        $auction->set('status', Auction::STATUS_OPEN);
        $auction->save();

        $result = 'opened';
      }

      unset($transaction);

      return $result;
    }
    catch (\Throwable $exception) {
      if (isset($transaction)) {
        $transaction->rollBack();
      }

      $storage->resetCache([$auctionId]);

      $this->entityTypeManager
        ->getStorage('marketplace_auction_settlement')
        ->resetCache();

      throw $exception;
    }
  }

}
