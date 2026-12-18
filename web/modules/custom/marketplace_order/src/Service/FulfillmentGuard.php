<?php

declare(strict_types=1);

namespace Drupal\marketplace_order\Service;

use Drupal\Core\Entity\EntityInterface;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_shipping\Entity\ShipmentInterface;
use Drupal\state_machine\Guard\GuardInterface;
use Drupal\state_machine\Plugin\Workflow\WorkflowInterface;
use Drupal\state_machine\Plugin\Workflow\WorkflowTransition;

final class FulfillmentGuard implements GuardInterface {

  public function allowed(WorkflowTransition $transition, WorkflowInterface $workflow, EntityInterface $entity): bool {
    $target = $entity;
    if ($entity instanceof ShipmentInterface && $transition->getId() === 'ship') {
      $entity = $entity->getOrder();
    }
    elseif (!$entity instanceof OrderInterface || $transition->getId() !== 'fulfill') {
      return TRUE;
    }
    if (!$entity || $entity->bundle() !== 'auction_order') {
      return (bool) $entity;
    }
    $account = \Drupal::currentUser();
    // Commerce also ships ready parcels during an authorized order's
    // fulfill.post_transition event, after the order becomes completed.
    $states = $target instanceof ShipmentInterface ? ['fulfillment', 'completed'] : ['fulfillment'];
    return in_array($entity->getState()->getId(), $states, TRUE) && self::paid($entity)
      && ($target->access('update', $account) || \Drupal::service('marketplace_order.sales')->owns($account, (int) $entity->id()));
  }

  public static function paid(OrderInterface $order): bool {
    $remaining = $order->getTotalPrice();
    if (!$remaining?->isPositive() || !$order->isPaid()) {
      return FALSE;
    }
    // Commerce updates the order's paid total at the end of the payment
    // request. Confirm the retained payment balances before allowing dispatch.
    $storage = \Drupal::entityTypeManager()->getStorage('commerce_payment');
    foreach ($storage->loadMultipleByOrder($order) as $payment) {
      if ($payment->isCompleted()) {
        $balance = $payment->getBalance();
        if (!$balance || $balance->getCurrencyCode() !== $remaining->getCurrencyCode()) {
          return FALSE;
        }
        $remaining = $remaining->subtract($balance);
      }
    }
    return !$remaining->isPositive() && !in_array(FALSE,
      \Drupal::moduleHandler()->invokeAll('marketplace_fulfillment_allowed', [$order]), TRUE);
  }

}
