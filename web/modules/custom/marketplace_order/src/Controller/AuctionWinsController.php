<?php

declare(strict_types=1);

namespace Drupal\marketplace_order\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Link;
use Drupal\Core\Url;
use Drupal\Core\Database\Query\PagerSelectExtender;
use Drupal\marketplace_auction\Entity\AuctionSettlement;

/**
 * Lists the current buyer's settled auction wins.
 */
final class AuctionWinsController extends ControllerBase {

  public function listing(): array {
    $account = $this->currentUser();
    $query = \Drupal::database()->select('marketplace_auction_settlement', 's');
    $query->join('marketplace_auction', 'a', 'a.id = s.auction_id');
    $query->leftJoin('marketplace_order_settlement', 'm', 'm.settlement_id = s.id');
    $wins = $query->extend(PagerSelectExtender::class)
      ->fields('a', ['title'])
      ->fields('s', ['auction_id'])
      ->fields('m', ['order_id'])
      ->condition('s.winner_id', $account->id())
      ->condition('s.outcome', AuctionSettlement::OUTCOME_SOLD)
      ->orderBy('s.id', 'DESC')
      ->limit(25)
      ->execute()->fetchAll();

    $rows = [];
    $orders = $this->entityTypeManager()->getStorage('commerce_order')
      ->loadMultiple(array_filter(array_column($wins, 'order_id')));
    $reviewed = $orders ? \Drupal::database()->select('marketplace_review', 'r')->fields('r', ['order_id'])
      ->condition('buyer', $account->id())->condition('order_id', array_keys($orders), 'IN')->execute()->fetchCol() : [];
    foreach ($wins as $win) {
      $action = $win->order_id ? $this->t('Order unavailable') : $this->t('Checkout pending');
      $order = $orders[$win->order_id] ?? NULL;
      $status = [];
      $actions = [];
      if ($order && $order->bundle() === 'auction_order'
        && (int) $order->getCustomerId() === (int) $account->id()) {
        if (\Drupal::hasService('marketplace_notifications.messages') && $order->getState()->getId() !== 'canceled') {
          $actions[] = Link::createFromRoute($this->t('Contact grower'), 'marketplace_notifications.contact', ['auction' => $win->auction_id]);
        }
        $status[] = $order->getState()->getLabel();
        $shipments = $order->hasField('shipments') ? $order->get('shipments')->referencedEntities() : [];
        foreach ($shipments as $shipment) {
          if ((int) $shipment->getOrderId() === (int) $order->id()) {
            if ($shipment->getData('marketplace_shared_box')) {
              $status[] = $this->t('Packed with another order from this grower.');
            }
            $status[] = $this->t('@state @carrier @tracking', [
              '@state' => $shipment->getState()->getLabel(),
              '@carrier' => $shipment->getData('marketplace_carrier') ?? '',
              '@tracking' => $shipment->getTrackingCode() ?? '',
            ]);
          }
        }
        foreach (\Drupal::moduleHandler()->invokeAll('marketplace_winner_payment_summary', [$order, $account]) as $item) {
          $status[] = $item;
        }
        if ($order->getState()->getId() === 'completed' && $shipments && !in_array($order->id(), $reviewed)) {
          $actions[] = Link::createFromRoute($this->t('Review grower'), 'marketplace_order.review', ['sale' => $order->id()]);
        }
        $draft = $order->getState()->getId() === 'draft';
        $url = $draft
          ? Url::fromRoute('commerce_checkout.form', ['commerce_order' => $order->id()])
          : Url::fromRoute('entity.commerce_order.user_view', ['user' => $account->id(), 'commerce_order' => $order->id()]);
        $action = $url->access($account)
          ? Link::fromTextAndUrl($draft ? $this->t('Continue to checkout') : $this->t('View order'), $url)
          : ($draft ? $this->t('Checkout unavailable') : $this->t('Order unavailable'));
      }
      $rows[] = [
        ['data' => ['#plain_text' => $win->title]],
        $action,
        ['data' => ['#theme' => 'item_list', '#items' => $status]],
        ['data' => ['#theme' => 'item_list', '#items' => $actions]],
      ];
    }

    $history = Url::fromRoute('view.commerce_user_orders.order_page', ['user' => $account->id()]);
    return [
      'history' => [
        '#type' => 'link',
        '#title' => $this->t('My order history'),
        '#url' => $history,
        '#access' => $history->access($account),
      ],
      '#cache' => ['contexts' => ['user'], 'max-age' => 0],
      'wins' => [
        '#type' => 'table',
        '#header' => [$this->t('Auction'), $this->t('Order'), $this->t('Payment and shipment status'), $this->t('Grower')],
        '#rows' => $rows,
        '#empty' => $this->t('You have no settled auction wins.'),
      ],
      'pager' => ['#type' => 'pager'],
    ];
  }

}
