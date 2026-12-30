<?php

declare(strict_types=1);

namespace Drupal\marketplace_notifications\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Flood\FloodInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\marketplace_auction\Entity\AuctionSettlement;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

/**
 * Derives participants from the session and listing, never form values.
 */
final class Messages {

  public function __construct(
    private readonly Connection $db,
    private readonly AccountProxyInterface $actor,
    private readonly EntityTypeManagerInterface $entities,
    private readonly TimeInterface $time,
    private readonly FloodInterface $flood,
    private readonly NoticeDelivery $delivery,
  ) {}

  public function conversation(int $thread, int $auction = 0, bool $lock = FALSE): object {
    $uid = (int) $this->actor->id();
    $query = $this->db->select('marketplace_thread', 't')->fields('t');
    if ($thread) {
      $query->condition('id', $thread);
    }
    else {
      $query->condition('buyer', $uid)->condition('auction', $auction);
    }
    if ($lock) {
      $query->forUpdate();
    }
    $row = $query->execute()->fetchObject() ?: NULL;
    if (!$uid || ($thread && !$row) || ($row && $uid !== (int) $row->buyer && $uid !== (int) $row->seller)) {
      throw new AccessDeniedHttpException();
    }
    $listing = $this->entities->getStorage('marketplace_auction')->loadUnchanged($row->auction ?? $auction);
    if (!$listing || !$listing->hasEligibleSeller() || (int) $listing->get('seller_id')->target_id !== $listing->getSellerId()) {
      throw new AccessDeniedHttpException();
    }
    $row ??= (object) [
      'id' => 0, 'auction' => $auction, 'buyer' => $uid, 'seller' => $listing->getSellerId(),
      'profile' => $listing->getSellerProfile()->id(), 'blocked' => 0, 'reported' => 0,
    ];
    $users = $this->entities->getStorage('user');
    $buyer = $users->loadUnchanged($row->buyer);
    if (!$buyer?->isActive() || !$users->loadUnchanged($row->seller)?->isActive()
      || (int) $row->buyer === (int) $row->seller || (int) $row->seller !== $listing->getSellerId()
      || (int) $row->profile !== (int) $listing->getSellerProfile()->id()) {
      throw new AccessDeniedHttpException();
    }
    $q = $this->db->select('marketplace_auction_settlement', 's');
    $q->join('marketplace_order_settlement', 'm', 'm.settlement_id = s.id');
    $q->join('commerce_order', 'o', 'o.order_id = m.order_id AND o.uid = s.winner_id');
    $row->order = $q->fields('m', ['order_id'])->condition('s.auction_id', $row->auction)
      ->condition('s.seller_profile_id', $row->profile)->condition('s.winner_id', $row->buyer)
      ->condition('s.outcome', AuctionSettlement::OUTCOME_SOLD)->condition('o.type', 'auction_order')
      ->condition('o.state', 'canceled', '<>')->execute()->fetchField();
    $row->listing = $listing;
    $row->allowed = $row->order || ($buyer->hasPermission('place marketplace bids') && $listing->access('view', $buyer)
      && $listing->isOpen($this->time->getCurrentTime()));
    if (!$row->id && !$row->allowed) {
      throw new AccessDeniedHttpException();
    }
    return $row;
  }

  public function submit(int $thread, int $auction, string $action, string $text, string $nonce, array $displayed): int {
    $transaction = $this->db->startTransaction();
    try {
      // Serialize first contact even before a conversation row exists.
      if (!$thread && $this->actor->isAuthenticated()) {
        $this->db->select('users', 'u')->fields('u', ['uid'])->condition('uid', $this->actor->id())
          ->forUpdate()->execute()->fetchField();
      }
      $row = $this->conversation($thread, $auction, TRUE);
      $uid = (int) $this->actor->id();
      $now = $this->time->getCurrentTime();
      if ($thread && in_array($action, ['blocked', 'reported'], TRUE)) {
        $this->db->update('marketplace_thread')->fields([$action => $uid])
          ->condition('id', $thread)->condition($action, 0)->execute();
        return $thread;
      }
      if ($thread && $action === 'read' && $displayed) {
        $this->db->update('marketplace_message')->fields(['seen' => $now])->condition('thread', $thread)
          ->condition('recipient', $uid)->condition('seen', 0)->condition('id', $displayed, 'IN')->execute();
        return $thread;
      }
      $text = trim($text);
      if ($action !== 'send' || $row->blocked || !$row->allowed || $text === '' || mb_strlen($text) > 2000
        || !preg_match('/^[a-f0-9]{32}$/D', $nonce)) {
        throw new AccessDeniedHttpException();
      }
      if (!$this->flood->isAllowed('marketplace.message', 10, 300, (string) $uid)) {
        throw new TooManyRequestsHttpException(300);
      }
      if (!$row->id) {
        $this->db->merge('marketplace_thread')->insertFields([
          'seller' => $row->seller, 'profile' => $row->profile, 'updated' => $now,
        ])->keys(['buyer' => $uid, 'auction' => $auction])->execute();
        $row = $this->conversation(0, $auction, TRUE);
        if ($row->blocked || !$row->allowed) {
          throw new AccessDeniedHttpException();
        }
      }
      $recipient = $uid === (int) $row->buyer ? $row->seller : $row->buyer;
      // Only the first unread message in a thread needs an alert.
      $unread = $this->db->select('marketplace_message', 'm')->fields('m', ['id'])
        ->condition('thread', $row->id)->condition('recipient', $recipient)->condition('seen', 0)
        ->range(0, 1)->execute()->fetchField();
      $result = $this->db->merge('marketplace_message')->insertFields([
        'recipient' => $recipient, 'thread' => $row->id, 'body' => $text, 'created' => $now,
      ])->keys(['sender' => $uid, 'nonce' => $nonce])->execute();
      if ($result === \Drupal\Core\Database\Query\Merge::STATUS_INSERT) {
        $this->flood->register('marketplace.message', 300, (string) $uid);
        $this->db->update('marketplace_thread')->fields(['updated' => $now])->condition('id', $row->id)->execute();
        if ($unread) {
          return (int) $row->id;
        }
        $message = $this->db->select('marketplace_message', 'm')->fields('m', ['id'])
          ->condition('sender', $uid)->condition('nonce', $nonce)->execute()->fetchField();
        $this->delivery->record('message', (int) $row->id, (int) $recipient, (int) $message);
      }
      return (int) $row->id;
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      throw $e;
    }
  }

}
