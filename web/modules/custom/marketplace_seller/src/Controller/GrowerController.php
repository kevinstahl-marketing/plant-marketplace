<?php

declare(strict_types=1);

namespace Drupal\marketplace_seller\Controller;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Url;
use Drupal\marketplace_seller\Entity\Seller;

final class GrowerController extends ControllerBase {

  public function access(
    Seller $marketplace_seller,
  ): AccessResultInterface {

    $owner = $marketplace_seller->get('user_id')->entity;

    return AccessResult::allowedIf(
      $marketplace_seller->isActive()
      && $owner
      && $owner->isActive()
    )->setCacheMaxAge(0);
  }

  public function title(
    Seller $marketplace_seller,
  ): string {
    return $marketplace_seller->label();
  }

  public function view(
    Seller $marketplace_seller,
  ): array {

    $seller = $marketplace_seller;

    $build = [
      '#cache' => ['max-age' => 0],
      '#type' => 'container',
      '#attributes' => ['class' => ['grower-storefront']],
    ];

    $build['profile'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['grower-profile']],
    ];

    $build['profile']['location'] = [
      '#type' => 'container',
      '#plain_text' => $seller->get('location')->value ?? '',
      '#attributes' => ['class' => ['grower-profile__location']],
    ];

    $build['profile']['description'] = [
      '#type' => 'processed_text',
      '#text' => $seller->get('description')->value ?? '',
      '#format' => 'plain_text',
    ];

    $build['profile']['shipping'] = [
      '#type' => 'details',
      '#title' => $this->t('Shipping policy'),
      'content' => [
        '#type' => 'processed_text',
        '#text' => $seller->get('shipping_policy')->value ?? '',
        '#format' => 'plain_text',
      ],
    ];

    $build['active_heading'] = [
      '#type' => 'html_tag',
      '#tag' => 'h2',
      '#value' => $this->t('Active auctions'),
    ];

    $build['active_auctions'] = $this->auctionList(
      $seller,
      'open',
    );

    $build['archive_heading'] = [
      '#type' => 'html_tag',
      '#tag' => 'h2',
      '#value' => $this->t('Previous auctions'),
    ];

    $build['archived_auctions'] = $this->auctionList(
      $seller,
      'closed',
    );

    if (\Drupal::hasService('marketplace_notifications.subscriptions') && $this->currentUser()->isAuthenticated()) {
      $links = \Drupal::service('marketplace_notifications.subscriptions')->links('follow', [$seller->id()]);
      if ($links) {
        $build['follow'] = reset($links)->toRenderable() + ['#weight' => -2];
      }
      $build['#cache']['contexts'][] = 'user';
    }
    if (\Drupal::hasService('marketplace_order.reviews')) {
      $build['reviews'] = \Drupal\marketplace_order\Controller\ReviewController::storefront($seller);
    }
    return $build;
  }

  private function auctionList(
    Seller $seller,
    string $status,
  ): array {

    $storage = $this->entityTypeManager()
      ->getStorage('marketplace_auction');

    $query = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('seller_profile_id', $seller->id())
      ->condition('seller_id', $seller->getUserId())
      ->condition('status', $status)
      ->sort('ends_at', $status === 'open' ? 'ASC' : 'DESC')
      ->range(0, 24);

    if ($status === 'open') {
      $now = \Drupal::time()->getCurrentTime();

      $query->condition('starts_at', $now, '<=');
      $query->condition('ends_at', $now, '>');
    }

    $ids = $query->execute();
    $items = [];

    foreach ($storage->loadMultiple($ids) as $auction) {
      if (!$auction->access('view', $this->currentUser())) {
        continue;
      }

      $link = [
        '#type' => 'link',
        '#title' => $auction->label(),
        '#url' => Url::fromUserInput(
          '/auctions/' . $auction->id()
        ),
      ];
      $items[] = $status === 'open' ? [$link, \Drupal\marketplace_auction\LiveAuction::build($auction)] : $link;
    }

    return [
      '#theme' => 'item_list',
      '#items' => $items,
      '#empty' => $this->t('No auctions to display.'),
    ];
  }

}
