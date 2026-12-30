<?php

declare(strict_types=1);

namespace Drupal\marketplace_seller_dashboard\Controller;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Url;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Provides the seller dashboard.
 */
final class DashboardController extends ControllerBase {

  public function access(AccountInterface $account): AccessResultInterface {
    $seller = \Drupal::service('marketplace_seller.manager')
      ->getActiveSellerForUser((int) $account->id());

    return AccessResult::allowedIf(
      $account->isAuthenticated()
      && $account->hasPermission('create marketplace auctions')
      && $seller !== NULL
    )->cachePerUser()->setCacheMaxAge(0);
  }

  public function overview(): array {
    $uid = (int) $this->currentUser()->id();

    $seller = \Drupal::service('marketplace_seller.manager')
      ->getActiveSellerForUser($uid);

    if (!$seller) {
      throw new AccessDeniedHttpException();
    }

    $statistics = \Drupal::service(
      'marketplace_seller_dashboard.statistics'
    )->getStatistics($seller);

    $links = [];
    foreach ([
      'marketplace_connect.payments' => $this->t('Payment setup'),
      'marketplace_notifications.messages' => $this->t('Messages'),
      'marketplace_order.sales' => $this->t('Manage sales and shipments'),
    ] as $route => $label) {
      $url = Url::fromRoute($route);
      if ($url->access($this->currentUser())) {
        $links[] = ['#type' => 'link', '#title' => $label, '#url' => $url, '#attributes' => ['class' => ['ui-button']]];
      }
    }
    return [
      '#sale_links' => $links,
      '#theme' => 'marketplace_seller_dashboard',
      '#seller_name' => $seller->label(),
      '#seller_location' => $seller->get('location')->value,
      '#statistics' => $statistics,

      '#storefront_link' => [
        '#type' => 'link',
        '#title' => $this->t('View public store'),
        '#url' => Url::fromRoute(
          'marketplace_seller.storefront',
          ['marketplace_seller' => $seller->id()],
        ),
        '#attributes' => ['class' => ['ui-button']],
      ],

      '#create_link' => [
        '#type' => 'link',
        '#title' => $this->t('Create auction'),
        '#url' => Url::fromRoute('marketplace_auction.create'),
        '#attributes' => [
          'class' => ['ui-button'],
        ],
      ],

      '#auctions' => [
        '#type' => 'link',
        '#title' => $this->t('Manage all auctions'),
        '#url' => Url::fromRoute(
          'marketplace_seller_dashboard.auctions'
        ),
        '#attributes' => [
          'class' => ['ui-button'],
        ],
      ],

      '#cache' => [
        'contexts' => ['user', 'user.permissions'],
        'max-age' => 0,
      ],
    ];
  }

}
