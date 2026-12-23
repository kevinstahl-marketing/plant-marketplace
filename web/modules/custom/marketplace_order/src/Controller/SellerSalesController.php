<?php

declare(strict_types=1);

namespace Drupal\marketplace_order\Controller;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Link;
use Drupal\Core\Session\AccountInterface;
use Drupal\marketplace_order\Service\FulfillmentGuard;

final class SellerSalesController extends ControllerBase {

  public function access(AccountInterface $account, ?string $sale = NULL): AccessResult {
    $sales = \Drupal::service('marketplace_order.sales');
    $allowed = $sale === NULL ? (bool) $sales->sellerId($account) : $sales->owns($account, (int) $sale);
    return AccessResult::allowedIf($allowed)->cachePerUser()->setCacheMaxAge(0);
  }

  public function listing(): array {
    $rows = [];
    foreach (\Drupal::service('marketplace_order.sales')->orders($this->currentUser()) as $order) {
      $rows[] = [
        Link::createFromRoute($this->t('Order @id', ['@id' => $order->id()]), 'marketplace_order.sale', ['sale' => $order->id()]),
        FulfillmentGuard::paid($order) ? $this->t('Paid') : ($order->isPaid() ? $this->t('Payment verification pending') : $this->t('Unpaid')),
        $order->getState()->getLabel(),
      ];
    }
    return [
      '#cache' => ['contexts' => ['user'], 'max-age' => 0],
      'sales' => ['#type' => 'table', '#header' => [$this->t('Order'), $this->t('Payment'), $this->t('Status')], '#rows' => $rows, '#empty' => $this->t('You have no auction sales.')],
      'pager' => ['#type' => 'pager'],
    ];
  }

}
