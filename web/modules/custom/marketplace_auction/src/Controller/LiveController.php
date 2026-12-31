<?php

declare(strict_types=1);

namespace Drupal\marketplace_auction\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Url;
use Drupal\marketplace_auction\Entity\Auction;
use Drupal\marketplace_auction\Entity\AuctionSettlement;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Bounded, read-only auction snapshots. No closure or settlement on requests.
 */
final class LiveController extends ControllerBase {

  public function status(Request $request): JsonResponse {
    $input = $request->query->get('ids', '');
    if (!preg_match('/^[1-9][0-9]{0,9}(,[1-9][0-9]{0,9}){0,49}$/D', $input)) {
      return new JsonResponse(['error' => 'Invalid auction IDs'], 400);
    }
    $account = $this->currentUser();
    $uid = (int) $account->id();
    $db = \Drupal::database();
    $q = $db->select('marketplace_auction', 'a');
    $q->join('marketplace_seller', 's', 's.id = a.seller_profile_id AND s.user_id = a.seller_id');
    $q->join('users_field_data', 'u', 'u.uid = a.seller_id AND u.default_langcode = 1');
    $q->leftJoin('marketplace_auction_settlement', 'r', 'r.auction_id = a.id');
    $q->leftJoin('marketplace_bid', 'b', 'b.id = a.leading_bid_id AND b.auction_id = a.id');
    $rows = $q->fields('a', ['id', 'seller_id'])->fields('r', ['outcome', 'winner_id'])->fields('b', ['bidder_id'])
      ->condition('a.id', explode(',', $input), 'IN')->condition('s.status', 'active')->condition('u.status', 1)
      ->condition('a.status', [Auction::STATUS_OPEN, Auction::STATUS_CLOSED], 'IN')->execute()->fetchAllAssoc('id');
    $ids = array_keys($rows);
    $participated = [];
    if ($uid && $ids) {
      foreach (['marketplace_bid', 'marketplace_proxy_bid'] as $table) {
        $own = $db->select($table, 'p')->fields('p', ['auction_id'])->distinct()
          ->condition('auction_id', $ids, 'IN')->condition('bidder_id', $uid)->execute()->fetchCol();
        $participated += array_fill_keys($own, TRUE);
      }
    }
    $now = \Drupal::time()->getCurrentTime();
    $public = $personal = [];
    $auctions = $this->entityTypeManager()->getStorage('marketplace_auction')->loadMultiple($ids);
    foreach ($auctions as $id => $auction) {
      if (!$auction->access('view', $account) || (int) $auction->get('starts_at')->value > $now
        || !in_array($auction->get('status')->value, [Auction::STATUS_OPEN, Auction::STATUS_CLOSED], TRUE)) {
        continue;
      }
      $row = $rows[$id];
      $open = $auction->isOpen($now);
      $sold = $row->outcome === AuctionSettlement::OUTCOME_SOLD;
      $bids = (int) $auction->get('bid_count')->value;
      $public[$id] = [
        'state' => $open ? 'open' : (!$row->outcome ? 'pending' : ($sold ? 'sold' : 'unsold')),
        'ends' => (int) $auction->get('ends_at')->value,
        'extensions' => (int) $auction->get('extension_count')->value,
        'price' => (int) $auction->get($bids ? 'current_price' : 'starting_price')->value,
        'minimum' => $open ? $auction->getMinimumBid() : NULL,
        'bids' => $bids,
      ];
      if ($uid) {
        $position = '';
        if ($sold && (int) $row->winner_id === $uid) {
          $position = 'won';
          $wins = Url::fromRoute('marketplace_order.wins');
          if ($wins->access($account)) {
            $personal[$id]['wins'] = $wins->toString();
          }
        }
        elseif (isset($participated[$id])) {
          $position = $open ? ((int) $row->bidder_id === $uid ? 'leading' : 'outbid') : ($sold ? 'lost' : '');
        }
        $personal[$id]['position'] = $position;
        $personal[$id]['bidAccess'] = $open && $account->hasPermission('place marketplace bids') && $uid !== (int) $row->seller_id;
      }
    }
    $response = new JsonResponse(['now' => $now, 'auctions' => (object) $public, 'viewer' => (object) $personal]);
    $response->headers->set('Cache-Control', 'private, no-store, max-age=0');
    return $response;
  }

}
