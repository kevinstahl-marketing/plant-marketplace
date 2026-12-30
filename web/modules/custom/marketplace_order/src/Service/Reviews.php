<?php

declare(strict_types=1);

namespace Drupal\marketplace_order\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\Merge;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\marketplace_auction\Entity\AuctionSettlement;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

final class Reviews {

  public function __construct(
    private readonly Connection $db,
    private readonly AccountProxyInterface $actor,
    private readonly EntityTypeManagerInterface $entities,
    private readonly TimeInterface $time,
  ) {}

  private function active(): int {
    $uid = (int) $this->actor->id();
    if (!$uid || !$this->entities->getStorage('user')->loadUnchanged($uid)?->isActive()) {
      throw new AccessDeniedHttpException();
    }
    return $uid;
  }

  public function eligible(int $sale): object {
    $uid = $this->active();
    $query = $this->db->select('marketplace_order_settlement', 'm');
    $query->join('marketplace_auction_settlement', 's', 's.id = m.settlement_id');
    $query->join('marketplace_auction', 'a', 'a.id = s.auction_id AND a.seller_profile_id = s.seller_profile_id');
    $query->join('marketplace_seller', 'g', 'g.id = s.seller_profile_id AND g.user_id = a.seller_id');
    $query->join('users_field_data', 'u', 'u.uid = g.user_id AND u.status = 1');
    $saleInfo = $query->fields('g', ['id', 'user_id', 'name'])->condition('g.status', 'active')
      ->condition('m.order_id', $sale)->condition('s.winner_id', $uid)->condition('g.user_id', $uid, '<>')
      ->condition('s.outcome', AuctionSettlement::OUTCOME_SOLD)->execute()->fetchObject();
    $order = $this->entities->getStorage('commerce_order')->loadUnchanged($sale);
    if (!$saleInfo || !$order || $order->bundle() !== 'auction_order' || (int) $order->getCustomerId() !== $uid
      || $order->getState()->getId() !== 'completed' || !$order->hasField('shipments')
      || $order->get('shipments')->isEmpty() || !FulfillmentGuard::paid($order)) {
      throw new AccessDeniedHttpException();
    }
    foreach ($order->get('shipments') as $item) {
      $shipment = $item->entity;
      if (!$shipment || (int) $shipment->getOrderId() !== $sale || $shipment->getState()->getId() !== 'shipped') {
        throw new AccessDeniedHttpException();
      }
    }
    return $saleInfo;
  }

  public function submit(int $sale, int $rating, string $body): bool {
    $seller = $this->eligible($sale);
    if ($rating < 1 || $rating > 5 || mb_strlen($body) > 1500) {
      throw new \InvalidArgumentException('Invalid review.');
    }
    $now = $this->time->getCurrentTime();
    return $this->db->merge('marketplace_review')->insertFields([
      'profile' => $seller->id, 'seller' => $seller->user_id, 'buyer' => $this->actor->id(),
      'rating' => $rating, 'body' => trim($body), 'created' => $now, 'changed' => $now, 'status' => 'pending',
    ])->key('order_id', $sale)->execute() === Merge::STATUS_INSERT;
  }

  public function load(int $id, bool $moderate): object {
    $uid = $this->active();
    $row = $this->db->select('marketplace_review', 'r')->fields('r')->condition('id', $id)->execute()->fetchObject();
    if (!$row || ($moderate && !$this->actor->hasPermission('moderate marketplace reviews'))) {
      throw new AccessDeniedHttpException();
    }
    if (!$moderate) {
      $grower = $this->entities->getStorage('marketplace_seller')->loadUnchanged($row->profile);
      if (!$this->actor->hasPermission('view marketplace sellers') || $row->status !== 'published' || !$grower?->isActive() || !$grower->get('user_id')->entity?->isActive()
        || $grower->getUserId() !== (int) $row->seller || $uid === (int) $row->buyer || $row->reporter) {
        throw new AccessDeniedHttpException();
      }
    }
    return $row;
  }

  public function decide(int $id, string $decision, string $expected): void {
    $report = $decision === 'reported';
    $row = $this->load($id, !$report);
    if (!in_array($decision, ['reported', 'published', 'hidden', 'rejected'], TRUE)
      || $row->status !== $expected || (!$report && in_array((int) $this->actor->id(), [(int) $row->buyer, (int) $row->seller], TRUE))) {
      throw new AccessDeniedHttpException();
    }
    $this->db->update('marketplace_review')->fields([
      'status' => $decision, 'changed' => $this->time->getCurrentTime(),
      ($report ? 'reporter' : 'moderator') => $this->actor->id(),
    ])->condition('id', $id)->condition('status', $expected)->execute();
    \Drupal\Core\Cache\Cache::invalidateTags(['marketplace_reviews:' . $row->profile]);
  }

}
