<?php

declare(strict_types=1);

namespace Drupal\marketplace_connect\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Lock\LockBackendInterface;

/**
 * Processes verified test-mode Connect account events.
 */
final class ConnectEventProcessor {

  private const TABLE = 'marketplace_connect_event';

  public function __construct(
    private readonly Connection $database,
    private readonly LockBackendInterface $lock,
    private readonly TimeInterface $time,
    private readonly ConnectedAccountManager $accounts,
  ) {}

  public function processAccountUpdate(
    string $eventId,
    string $accountId,
  ): string {

    if (!str_starts_with($eventId, 'evt_')
      || strlen($eventId) > 128
      || !str_starts_with($accountId, 'acct_')
      || strlen($accountId) > 128) {
      throw new \InvalidArgumentException(
        'Invalid Connect event identity.'
      );
    }

    $lockName = 'marketplace_connect.event.'
      . hash('sha256', 'test:' . $eventId);

    if (!$this->lock->acquire($lockName, 120.0)) {
      throw new \RuntimeException(
        'Event processing is already running.'
      );
    }

    try {
      $record = $this->database
        ->select(self::TABLE, 'e')
        ->fields('e')
        ->condition('event_id', $eventId)
        ->condition('mode', 'test')
        ->execute()
        ->fetchAssoc();

      if ($record && (
        $record['stripe_account_id'] !== $accountId
        || $record['event_type'] !== 'account.updated'
      )) {
        throw new \RuntimeException(
          'Event identity mismatch.'
        );
      }

      if ($record && in_array(
        $record['status'],
        ['processed', 'ignored'],
        TRUE,
      )) {
        return 'duplicate';
      }

      $now = $this->time->getCurrentTime();

      if (!$record) {
        $this->database->insert(self::TABLE)
          ->fields([
            'event_id' => $eventId,
            'event_type' => 'account.updated',
            'stripe_account_id' => $accountId,
            'mode' => 'test',
            'status' => 'pending',
            'attempts' => 0,
            'received' => $now,
            'changed' => $now,
          ])
          ->execute();
      }

      $this->database->update(self::TABLE)
        ->fields([
          'status' => 'processing',
          'changed' => $now,
        ])
        ->expression('attempts', 'attempts + 1')
        ->condition('event_id', $eventId)
        ->condition('mode', 'test')
        ->execute();

      try {
        $result = $this->accounts
          ->synchronizeExistingAccount($accountId);

        $status = $result === NULL
          ? 'ignored'
          : 'processed';

        $this->setStatus(
          $eventId,
          $status,
          $this->time->getCurrentTime(),
        );

        return $status;
      }
      catch (\Exception $exception) {
        $this->setStatus($eventId, 'failed');
        throw $exception;
      }
    }
    finally {
      $this->lock->release($lockName);
    }
  }

  private function setStatus(
    string $eventId,
    string $status,
    ?int $processed = NULL,
  ): void {
    $this->database->update(self::TABLE)
      ->fields([
        'status' => $status,
        'changed' => $this->time->getCurrentTime(),
        'processed' => $processed,
      ])
      ->condition('event_id', $eventId)
      ->condition('mode', 'test')
      ->execute();
  }

}
