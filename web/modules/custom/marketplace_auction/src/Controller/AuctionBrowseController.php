<?php

declare(strict_types=1);

namespace Drupal\marketplace_auction\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Database\Query\PagerSelectExtender;
use Drupal\Core\Link;
use Drupal\marketplace_auction\Entity\Auction;
use Drupal\marketplace_seller\Entity\Seller;

final class AuctionBrowseController extends ControllerBase {

  public function listing(): array {
    $now = \Drupal::time()->getRequestTime();
    $query = \Drupal::database()->select('marketplace_auction', 'a');
    $query->join('marketplace_seller', 's', 's.id = a.seller_profile_id AND s.user_id = a.seller_id');
    $query->join('users_field_data', 'u', 'u.uid = s.user_id AND u.default_langcode = 1');
    $ids = $query->extend(PagerSelectExtender::class)->fields('a', ['id'])
      ->condition('s.status', Seller::STATUS_ACTIVE)->condition('u.status', 1)
      ->condition('a.status', Auction::STATUS_OPEN)
      ->condition('a.starts_at', $now, '<=')->condition('a.ends_at', $now, '>')
      ->orderBy('a.ends_at')->orderBy('a.id')->limit(25)->execute()->fetchCol();

    $rows = [];
    $controls = \Drupal::hasService('marketplace_notifications.subscriptions') && $this->currentUser()->isAuthenticated()
      ? \Drupal::service('marketplace_notifications.subscriptions')->links('watch', $ids) : NULL;
    $header = [$this->t('Auction'), $this->t('Current price'), $this->t('Bidding ends')];
    if ($controls !== NULL) {
      $header[] = $this->t('Watchlist');
    }
    foreach ($this->entityTypeManager()->getStorage('marketplace_auction')->loadMultiple($ids) as $auction) {
      if (!$auction->access('view', $this->currentUser())) {
        continue;
      }
      $hasBids = (int) $auction->get('bid_count')->value > 0;
      $price = (int) $auction->get($hasBids ? 'current_price' : 'starting_price')->value;
      $row = [
        Link::createFromRoute($auction->label(), 'marketplace_auction.detail', ['marketplace_auction' => $auction->id()]),
        ['data' => $this->t('USD @price', ['@price' => number_format($price / 100, 2)]), 'data-live-price' => '1'],
        ['data' => \Drupal\marketplace_auction\LiveAuction::build($auction)],
      ];
      if ($controls !== NULL) {
        $row[] = $controls[$auction->id()] ?? '';
      }
      $rows[] = $row;
    }
    return [
      '#cache' => ['max-age' => 0, 'contexts' => ['user', 'user.permissions']],
      'auctions' => [
        '#type' => 'table',
        '#header' => $header,
        '#rows' => $rows,
        '#empty' => $this->t('No auctions are open for bidding. Check back for new listings.'),
      ],
      'pager' => ['#type' => 'pager'],
    ];
  }

}
