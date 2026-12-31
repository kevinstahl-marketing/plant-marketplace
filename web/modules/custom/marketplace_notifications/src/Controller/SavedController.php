<?php

declare(strict_types=1);

namespace Drupal\marketplace_notifications\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Database\Query\PagerSelectExtender;
use Drupal\Core\Link;

final class SavedController extends ControllerBase {

  public function watchlist(): array {
    return $this->listing(TRUE);
  }

  public function growers(): array {
    return $this->listing(FALSE);
  }

  private function listing(bool $watch): array {
    $kind = $watch ? 'watch' : 'follow';
    $now = \Drupal::time()->getCurrentTime();
    $query = \Drupal::database()->select('marketplace_subscription', 's')
      ->condition('s.uid', $this->currentUser()->id())->condition('s.kind', $kind);
    if ($watch) {
      $query->join('marketplace_auction', 'a', 'a.id = s.target');
      $query->condition('a.status', ['open', 'closed'], 'IN')->condition('a.ends_at', $now - 30 * 86400, '>=')
        ->orderBy('a.ends_at', 'DESC');
    }
    else {
      $query->join('marketplace_seller', 'g', 'g.id = s.target');
      $query->condition('g.status', 'active')->orderBy('s.since', 'DESC');
    }
    $ids = $query->extend(PagerSelectExtender::class)->fields('s', ['target'])
      ->orderBy('s.target')->limit(25)->execute()->fetchCol();
    $entities = $this->entityTypeManager()->getStorage($watch ? 'marketplace_auction' : 'marketplace_seller')->loadMultiple($ids);
    $controls = \Drupal::service('marketplace_notifications.subscriptions')->links($kind, $ids);
    $rows = [];
    foreach ($entities as $id => $item) {
      if (!isset($controls[$id])) {
        continue;
      }
      if ($watch) {
        $link = Link::createFromRoute($item->label(), 'marketplace_auction.detail', ['marketplace_auction' => $id]);
        $status = $item->isOpen($now) ? $this->t('Ends @time', ['@time' => \Drupal::service('date.formatter')->format($item->get('ends_at')->value, 'short')]) : $this->t('Ended');
      }
      else {
        $link = Link::createFromRoute($item->label(), 'marketplace_seller.storefront', ['marketplace_seller' => $id]);
        $status = $this->t('View listings');
      }
      $rows[] = [$link, $watch ? ['data' => \Drupal\marketplace_auction\LiveAuction::build($item)] : $status, $controls[$id]];
    }
    return [
      '#cache' => ['max-age' => 0, 'contexts' => ['user']],
      'preferences' => Link::createFromRoute($this->t('Notification preferences'), 'marketplace_notifications.preferences')->toRenderable(),
      'items' => ['#type' => 'table', '#header' => [$watch ? $this->t('Auction') : $this->t('Grower'), $this->t('Status'), $this->t('Actions')],
        '#rows' => $rows, '#empty' => $watch ? $this->t('No watched auctions are available. Ended auctions stay here for 30 days.') : $this->t('No followed growers are available.')],
      'pager' => ['#type' => 'pager'],
    ];
  }

}
