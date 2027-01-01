<?php

declare(strict_types=1);

namespace Drupal\marketplace_order\Controller;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Link;
use Drupal\Core\Session\AccountInterface;
use Drupal\marketplace_order\Service\FulfillmentGuard;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class SellerSalesController extends ControllerBase {

  public function access(AccountInterface $account, ?string $sale = NULL): AccessResult {
    $sales = \Drupal::service('marketplace_order.sales');
    $allowed = $sale === NULL ? (bool) $sales->sellerId($account) : $sales->owns($account, (int) $sale);
    return AccessResult::allowedIf($allowed)->cachePerUser()->setCacheMaxAge(0);
  }

  public function packingAccess(AccountInterface $account): AccessResult {
    return $this->access($account)->andIf(AccessResult::allowedIf((bool) \Drupal::service('marketplace_order.sales')->packingHours())->setCacheMaxAge(0));
  }

  public function listing(Request $request): array {
    $filters = [
      'all' => $this->t('All sales'),
      'draft' => $this->t('Awaiting checkout'),
      'fulfillment' => $this->t('Awaiting fulfillment'),
      'completed' => $this->t('Completed sales'),
    ];
    $state = $request->query->get('state', 'all');
    if (!isset($filters[$state])) {
      throw new NotFoundHttpException();
    }
    $items = [];
    foreach ($filters as $key => $label) {
      $items[] = $key === $state ? $label : Link::createFromRoute($label, 'marketplace_order.sales', [],
        ['query' => $key === 'all' ? [] : ['state' => $key]]);
    }
    if ($this->moduleHandler()->moduleExists('marketplace_finance')) {
      $items[] = Link::createFromRoute($this->t('Sales report'), 'marketplace_finance.seller_report');
    }
    if ($this->moduleHandler()->moduleExists('marketplace_labels')) {
      $items[] = Link::createFromRoute($this->t('Sandbox postage history'), 'marketplace_labels.expenses');
      $items[] = Link::createFromRoute($this->t('Shipping origin'), 'marketplace_labels.origin');
      $items[] = Link::createFromRoute($this->t('Saved packages'), 'marketplace_labels.packages');
    }
    if (\Drupal::service('marketplace_order.sales')->packingHours()) {
      $items[] = Link::createFromRoute($this->t('Dispatch orders together'), 'marketplace_order.pack');
    }
    $rows = [];
    foreach (\Drupal::service('marketplace_order.sales')->orders($this->currentUser(), $state === 'all' ? NULL : $state) as $order) {
      $rows[] = [
        Link::createFromRoute($this->t('Order @id', ['@id' => $order->id()]), 'marketplace_order.sale', ['sale' => $order->id()]),
        FulfillmentGuard::paid($order) ? $this->t('Paid') : ($order->isPaid() ? $this->t('Payment verification pending') : $this->t('Unpaid')),
        $order->getState()->getLabel(),
      ];
    }
    return [
      '#cache' => ['contexts' => ['user', 'url.query_args:state'], 'max-age' => 0],
      'filters' => ['#theme' => 'item_list', '#items' => $items, '#attributes' => ['class' => ['inline']]],
      'sales' => ['#type' => 'table', '#header' => [$this->t('Order'), $this->t('Payment'), $this->t('Status')], '#rows' => $rows, '#empty' => $state === 'all' ? $this->t('You have no auction sales.') : $this->t('No sales in this view.')],
      'pager' => ['#type' => 'pager'],
    ];
  }

}
