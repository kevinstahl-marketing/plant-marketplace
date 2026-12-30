<?php

declare(strict_types=1);

namespace Drupal\marketplace_auction\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Link;
use Drupal\Core\Url;
use Symfony\Component\HttpFoundation\Request;

final class BuyerAccountController extends ControllerBase {

  public function overview(Request $request): array {
    $id = $request->query->getInt('auction');
    $auction = $id > 0 ? $this->entityTypeManager()->getStorage('marketplace_auction')->load($id) : NULL;
    $links = [];
    if ($auction && $auction->access('view')) {
      $links[] = Link::createFromRoute($this->t('Return to @auction', ['@auction' => $auction->label()]),
        'marketplace_auction.detail', ['marketplace_auction' => $id]);
    }
    else {
      $auction = NULL;
    }
    $issues = \Drupal::service('marketplace_auction.readiness')->issues($auction);
    $uid = $this->currentUser()->id();
    foreach ([
      'marketplace_auction.browse' => [$this->t('Open auctions')],
      'marketplace_auction.my_bids' => [$this->t('My auction bids')],
      'marketplace_order.wins' => [$this->t('My auction wins')],
      'view.commerce_user_orders.order_page' => [$this->t('Order history'), ['user' => $uid]],
      'commerce_order.address_book.overview' => [$this->t('Shipping and billing addresses'), ['user' => $uid]],
      'marketplace_autopay.enrollment' => [$this->t('Auction payment settings')],
      'marketplace_notifications.messages' => [$this->t('Messages')],
      'marketplace_notifications.watchlist' => [$this->t('My watchlist')],
      'marketplace_notifications.center' => [$this->t('Notifications')],
      'marketplace_notifications.growers' => [$this->t('Followed growers')],
      'marketplace_seller_dashboard.overview' => [$this->t('Seller dashboard')],
      'entity.user.edit_form' => [$this->t('Account settings'), ['user' => $uid]],
    ] as $route => $item) {
      $url = Url::fromRoute($route, $item[1] ?? []);
      if ($url->access()) {
        $links[] = Link::fromTextAndUrl($item[0], $url);
      }
    }
    return [
      '#cache' => ['contexts' => ['user', 'url.query_args:auction'], 'max-age' => 0],
      'status' => ['#theme' => 'item_list', '#title' => $this->t('Bidding checklist'),
        '#items' => $issues ?: [$this->t('Your account checks passed. Eligibility is checked again when you bid.')]],
      'links' => ['#theme' => 'item_list', '#items' => $links],
    ];
  }

}
