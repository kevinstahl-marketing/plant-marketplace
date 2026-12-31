<?php

declare(strict_types=1);

namespace Drupal\marketplace_auction\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Database\Query\PagerSelectExtender;
use Drupal\Core\Link;
use Drupal\Core\Url;
use Drupal\marketplace_auction\Entity\Auction;

final class BuyerBidsController extends ControllerBase {

  public function listing(): array {
    $account = $this->currentUser();
    $db = \Drupal::database();
    $query = $db->select('marketplace_auction', 'a');
    $participated = $query->orConditionGroup();
    // Proxy offers can exist without a public bid attributed to the bidder.
    foreach (['marketplace_bid', 'marketplace_proxy_bid'] as $table) {
      $own = $db->select($table, 'b')->fields('b', ['auction_id'])
        ->condition('bidder_id', $account->id());
      $participated->condition('a.id', $own, 'IN');
    }
    $ids = $query->extend(PagerSelectExtender::class)->fields('a', ['id'])
      ->condition($participated)->orderBy('a.ends_at', 'DESC')->orderBy('a.id', 'DESC')
      ->limit(25)->execute()->fetchCol();
    $rows = [];
    foreach ($this->entityTypeManager()->getStorage('marketplace_auction')->loadMultiple($ids) as $auction) {
      if (!$auction->access('view', $account)) {
        continue;
      }
      $state = $auction->get('status')->value;
      $position = $auction->getFieldDefinition('status')->getSetting('allowed_values')[$state];
      if ($state === Auction::STATUS_OPEN && $auction->isOpen(\Drupal::time()->getCurrentTime())) {
        $leader = $auction->get('leading_bid_id')->entity;
        $position = $leader && (int) $leader->get('bidder_id')->target_id === (int) $account->id()
          ? $this->t('Leading') : $this->t('Outbid');
      }
      elseif (in_array($state, [Auction::STATUS_OPEN, Auction::STATUS_CLOSED], TRUE)) {
        $result = \Drupal::service('marketplace_auction.settlement_manager')->getSettlement((int) $auction->id());
        $position = $this->t('Awaiting settlement');
        if ($result) {
          $position = !$result->isSold() ? $this->t('Unsold') :
            ((int) $result->get('winner_id')->target_id === (int) $account->id() ? $this->t('Won') : $this->t('Lost'));
        }
      }
      $rows[] = [
        Link::createFromRoute($auction->label(), 'marketplace_auction.detail', ['marketplace_auction' => $auction->id()]),
        ['data' => $position, 'data-live-position' => '1'],
        ['data' => \Drupal\marketplace_auction\LiveAuction::build($auction)],
      ];
    }
    $wins = Url::fromRoute('marketplace_order.wins');
    return [
      'browse' => Link::createFromRoute($this->t('Browse open auctions'), 'marketplace_auction.browse')->toRenderable(),
      'wins' => ['#type' => 'link', '#title' => $this->t('My auction wins'), '#url' => $wins, '#access' => $wins->access($account)],
      '#cache' => ['contexts' => ['user'], 'max-age' => 0],
      'bids' => ['#type' => 'table', '#header' => [$this->t('Auction'), $this->t('Status'), $this->t('Ends')], '#rows' => $rows, '#empty' => $this->t('You have no auction bids.')],
      'pager' => ['#type' => 'pager'],
    ];
  }

}
