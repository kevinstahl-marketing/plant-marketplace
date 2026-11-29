<?php

declare(strict_types=1);

namespace Drupal\marketplace_auction;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Entity\EntityAccessControlHandler;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\marketplace_auction\Entity\Auction;

/**
 * Provides entity access control for auctions.
 */
final class AuctionAccessControlHandler extends EntityAccessControlHandler {

  protected function checkAccess(
    EntityInterface $entity,
    $operation,
    AccountInterface $account,
  ) {

    if (!$entity instanceof Auction) {
      return AccessResult::forbidden();
    }

    $policy = \Drupal::service(
      'marketplace_auction.access_policy'
    );

    return match ($operation) {
      'view' => $policy->view($entity, $account),
      'update', 'manage' => $policy->manage($entity, $account),
      'delete' => AccessResult::forbidden(
        'Auctions cannot be deleted through entity access.'
      ),
      default => AccessResult::neutral(),
    };
  }

  protected function checkCreateAccess(
    AccountInterface $account,
    array $context,
    $entity_bundle = NULL,
  ) {

    $seller = \Drupal::service('marketplace_seller.manager')
      ->getActiveSellerForUser((int) $account->id());

    return AccessResult::allowedIf(
      $account->isAuthenticated()
      && $account->hasPermission('create marketplace auctions')
      && $seller !== NULL
    )
      ->cachePerUser()
      ->cachePerPermissions()
      ->setCacheMaxAge(0);
  }

}
