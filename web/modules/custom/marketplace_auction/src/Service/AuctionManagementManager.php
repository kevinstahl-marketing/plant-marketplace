<?php

declare(strict_types=1);

namespace Drupal\marketplace_auction\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\marketplace_auction\Entity\Auction;
use Drupal\marketplace_auction\ValueObject\ShippingSpecification;

/**
 * Performs controlled auction management operations.
 */
final class AuctionManagementManager {

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly Connection $database,
    private readonly TimeInterface $time,
    private readonly AuctionAccessPolicy $accessPolicy,
  ) {}

  public function canCopy(Auction $source): bool {
    $actor = \Drupal::currentUser();
    if (!$actor->isAuthenticated() || !$actor->hasPermission('create marketplace auctions')
      || $source->getSellerId() !== (int) $actor->id() || !$source->hasEligibleSeller()
      || !$this->accessPolicy->manage($source, $actor)->isAllowed()) {
      return FALSE;
    }
    $state = $source->get('status')->value;
    if ($state === Auction::STATUS_CLOSED) {
      $settlement = $this->database->select('marketplace_auction_settlement', 'r')->fields('r', ['outcome'])
        ->condition('auction_id', $source->id())->condition('seller_profile_id', $source->getSellerProfile()->id())
        ->execute()->fetchField();
      return $settlement === \Drupal\marketplace_auction\Entity\AuctionSettlement::OUTCOME_UNSOLD;
    }
    return in_array($state, [Auction::STATUS_DRAFT, Auction::STATUS_SCHEDULED, Auction::STATUS_CANCELLED], TRUE)
      || $source->isOpen($this->time->getCurrentTime());
  }

  /**
   * Copy a whitelist of content and commercial terms into a fresh entity.
   */
  public function copyDraft(int $id): Auction {
    $transaction = $this->database->startTransaction();
    try {
      $this->database->select('marketplace_auction', 'a')->fields('a', ['id'])
        ->condition('id', $id)->forUpdate()->execute()->fetchField();
      $storage = $this->entityTypeManager->getStorage('marketplace_auction');
      $source = $storage->loadUnchanged($id);
      if (!$source || !$this->canCopy($source)) {
        throw new \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException();
      }
      $now = $this->time->getCurrentTime();
      $draft = $storage->create([
        'status' => Auction::STATUS_DRAFT, 'starts_at' => $now,
        'ends_at' => $now + 86400, 'original_ends_at' => $now + 86400,
        'current_price' => 0, 'bid_count' => 0, 'extension_count' => 0,
      ]);
      foreach ([
        'seller_id', 'seller_profile_id', 'title', 'description', 'images', 'currency',
        'starting_price', 'bid_increment', 'bidding_mode', 'soft_close_window', 'soft_close_extension',
        'package_weight_g', 'package_length_mm', 'package_width_mm', 'package_height_mm',
        'handling_days', 'flat_shipping_cents', 'shipping_destinations', 'excluded_us_regions',
        ...array_keys(\Drupal\marketplace_auction\PlantDetails::FIELDS),
      ] as $field) {
        $draft->set($field, $source->get($field)->getValue());
      }
      $draft->save();
      return $draft;
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      throw $e;
    }
  }

  /**
   * Publishes or schedules an existing draft.
   */
  public function publish(
    int $auctionId,
    AccountInterface $account,
    int $durationHours,
    ?int $startsAt = NULL,
  ): Auction {

    if (!in_array($durationHours, [24, 72, 120, 168], TRUE)) {
      throw new \DomainException('Invalid auction duration.');
    }

    return $this->mutate(
      $auctionId,
      $account,
      function (Auction $auction) use ($durationHours, $startsAt): void {

        if ($auction->get('status')->value !== Auction::STATUS_DRAFT) {
          throw new \DomainException('Only drafts can be published.');
        }

        if (!$auction->hasEligibleSeller()) {
          throw new \DomainException('The seller is not eligible to publish.');
        }

        if ((int) $auction->get('bid_count')->value !== 0) {
          throw new \DomainException('A draft cannot contain bids.');
        }

        if ($auction->get('images')->isEmpty()) {
          throw new \DomainException('At least one photograph is required.');
        }

        if (trim((string) $auction->get('description')->value) === '') {
          throw new \DomainException('A description is required.');
        }

        $now = $this->time->getCurrentTime();
        $start = $startsAt ?? $now;

        if ($start < $now) {
          throw new \DomainException('The start time cannot be in the past.');
        }

        $end = $start + ($durationHours * 3600);

        $auction->set('starts_at', $start);
        $auction->set('ends_at', $end);
        $auction->set('original_ends_at', $end);
        $auction->set('extension_count', 0);

        $auction->set(
          'status',
          $start > $now
            ? Auction::STATUS_SCHEDULED
            : Auction::STATUS_OPEN,
        );
      },
    );
  }

  /**
   * Cancels an eligible auction without deleting its record.
   */
  public function cancel(
    int $auctionId,
    AccountInterface $account,
  ): Auction {

    return $this->mutate(
      $auctionId,
      $account,
      function (Auction $auction): void {

        $status = $auction->get('status')->value;

        if (!in_array($status, [
          Auction::STATUS_DRAFT,
          Auction::STATUS_SCHEDULED,
          Auction::STATUS_OPEN,
        ], TRUE)) {
          throw new \DomainException('This auction cannot be cancelled.');
        }

        if ((int) $auction->get('bid_count')->value > 0) {
          throw new \DomainException('Auctions with bids cannot be cancelled.');
        }

        if (
          $status !== Auction::STATUS_DRAFT
          && (int) $auction->get('ends_at')->value
            <= $this->time->getCurrentTime()
        ) {
          throw new \DomainException('This auction is awaiting settlement.');
        }

        $auction->set('status', Auction::STATUS_CANCELLED);
      },
    );
  }


  /**
   * Updates listing terms before bidding begins.
   */
  public function editListing(
    int $auctionId,
    AccountInterface $account,
    string $title,
    string $description,
    int $startingPrice,
    int $bidIncrement,
    ?ShippingSpecification $shipping = NULL,
    ?string $biddingMode = NULL,
    ?array $details = NULL,
  ): Auction {

    $title = trim($title);
    $description = trim($description);

    if ($title === '' || mb_strlen($title) > 255) {
      throw new \DomainException('Invalid listing title.');
    }

    if ($description === '' || mb_strlen($description) > 20000) {
      throw new \DomainException('Invalid listing description.');
    }

    foreach ([$startingPrice, $bidIncrement] as $amount) {
      if ($amount < 1 || $amount > 10000000) {
        throw new \DomainException('Invalid monetary amount.');
      }
    }

    return $this->mutate(
      $auctionId,
      $account,
      function (Auction $auction) use (
        $title,
        $description,
        $startingPrice,
        $bidIncrement,
        $shipping,
        $biddingMode,
        $details,
      ): void {

        $status = $auction->get('status')->value;

        if (!in_array($status, [
          Auction::STATUS_DRAFT,
          Auction::STATUS_SCHEDULED,
          Auction::STATUS_OPEN,
        ], TRUE)) {
          throw new \DomainException(
            'This auction can no longer be edited.'
          );
        }

        if ((int) $auction->get('bid_count')->value > 0) {
          throw new \DomainException(
            'Auction terms are locked because bidding has begun.'
          );
        }

        if (
          $status !== Auction::STATUS_DRAFT
          && (int) $auction->get('ends_at')->value
            <= $this->time->getCurrentTime()
        ) {
          throw new \DomainException(
            'This auction is awaiting settlement.'
          );
        }

        $commercialTermsLocked =
          $status === Auction::STATUS_OPEN
          || (
            $status === Auction::STATUS_SCHEDULED
            && (int) $auction->get('starts_at')->value
              <= $this->time->getCurrentTime()
          );

        if ($commercialTermsLocked) {
          if (
            $startingPrice !== (int) $auction->get('starting_price')->value
            || $bidIncrement !== (int) $auction->get('bid_increment')->value
            || (
              $biddingMode !== NULL
              && $biddingMode !== $auction->get('bidding_mode')->value
            )
          ) {
            throw new \DomainException(
              'Published auction terms cannot be changed.'
            );
          }

          if ($shipping !== NULL) {
            foreach ($shipping->toFieldValues() as $field => $value) {
              if ((string) $auction->get($field)->value !== (string) $value) {
                throw new \DomainException(
                  'Published shipping specifications cannot be changed.'
                );
              }
            }
          }
        }

        if ($details !== NULL) {
          foreach (\Drupal\marketplace_auction\PlantDetails::values($details) as $field => $value) {
            $auction->set($field, $value);
          }
        }
        $auction->set('title', $title);
        $auction->set('description', $description);
        $auction->set('starting_price', $startingPrice);
        $auction->set('bid_increment', $bidIncrement);

        if ($shipping !== NULL) {
          foreach ($shipping->toFieldValues() as $field => $value) {
            $auction->set($field, $value);
          }
        }

        if ($biddingMode !== NULL) {
          if (!in_array($biddingMode, [
            Auction::MODE_DIRECT,
            Auction::MODE_PROXY,
          ], TRUE)) {
            throw new \DomainException('Invalid bidding mode.');
          }

          $config = \Drupal::config('marketplace_auction.settings');

          if (
            !($config->get('allow_seller_bidding_mode') ?? TRUE)
            && $biddingMode !== $auction->get('bidding_mode')->value
          ) {
            throw new \DomainException(
              'Changing the bidding mode is disabled.'
            );
          }

          $auction->set('bidding_mode', $biddingMode);
        }

      },
    );
  }

  /**
   * Changes the schedule of an auction that has not started.
   */
  public function reschedule(
    int $auctionId,
    AccountInterface $account,
    int $startsAt,
    int $durationHours,
  ): Auction {

    if (!in_array($durationHours, [24, 72, 120, 168], TRUE)) {
      throw new \DomainException('Invalid auction duration.');
    }

    return $this->mutate(
      $auctionId,
      $account,
      function (Auction $auction) use ($startsAt, $durationHours): void {
        $now = $this->time->getCurrentTime();

        if (
          $auction->get('status')->value !== Auction::STATUS_SCHEDULED
          || (int) $auction->get('starts_at')->value <= $now
          || (int) $auction->get('bid_count')->value !== 0
        ) {
          throw new \DomainException(
            'Only auctions that have not started can be rescheduled.'
          );
        }

        if (!$auction->hasEligibleSeller()) {
          throw new \DomainException('The seller is not eligible.');
        }

        if ($startsAt <= $now) {
          throw new \DomainException(
            'The new start time must be in the future.'
          );
        }

        $endsAt = $startsAt + ($durationHours * 3600);

        $auction->set('starts_at', $startsAt);
        $auction->set('ends_at', $endsAt);
        $auction->set('original_ends_at', $endsAt);
        $auction->set('extension_count', 0);
      },
    );
  }

  /**
   * Locks, reloads, authorizes and validates an auction mutation.
   */
  private function mutate(
    int $auctionId,
    AccountInterface $account,
    callable $operation,
  ): Auction {

    $storage = $this->entityTypeManager
      ->getStorage('marketplace_auction');

    $transaction = $this->database->startTransaction();

    try {
      $exists = $this->database
        ->select('marketplace_auction', 'a')
        ->fields('a', ['id'])
        ->condition('id', $auctionId)
        ->forUpdate()
        ->execute()
        ->fetchField();

      if (!$exists) {
        throw new \DomainException('Auction not found.');
      }

      $storage->resetCache([$auctionId]);

      $auction = $storage->load($auctionId);

      if (!$auction instanceof Auction) {
        throw new \DomainException('Auction not found.');
      }

      if (!$this->accessPolicy->manage($auction, $account)->isAllowed()) {
        throw new \DomainException('Auction management is not permitted.');
      }

      $operation($auction);

      $violations = $auction->validate();

      if (count($violations) > 0) {
        throw new \DomainException(
          (string) $violations->get(0)->getMessage()
        );
      }

      $auction->save();

      unset($transaction);

      return $auction;
    }
    catch (\Throwable $exception) {
      if (isset($transaction)) {
        $transaction->rollBack();
      }

      $storage->resetCache([$auctionId]);

      // Entity storage may wrap business-rule exceptions.
      $cause = $exception;

      while ($cause instanceof \Drupal\Core\Entity\EntityStorageException
        && $cause->getPrevious() !== NULL) {
        $cause = $cause->getPrevious();
      }

      if ($cause instanceof \DomainException) {
        throw $cause;
      }

      throw $exception;
    }
  }

}
