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
    if ($entity instanceof ShipmentInterface && $transition->getId() === 'ship') {
      $entity = $entity->getOrder();
    }
    elseif (!$entity instanceof OrderInterface || $transition->getId() !== 'fulfill') {
      return TRUE;
    }
    return $entity && ($entity->bundle() !== 'auction_order' || self::paid($entity));
  }

  public static function paid(OrderInterface $order): bool {
    return $order->getTotalPrice()?->isPositive() && $order->isPaid();
  }

}
