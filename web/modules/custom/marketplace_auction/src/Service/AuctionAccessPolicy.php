<?php

declare(strict_types=1);

namespace Drupal\marketplace_auction\Service;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\marketplace_auction\Entity\Auction;
use Drupal\marketplace_seller\Service\SellerManager;

/**
 * Determines access to marketplace auctions.
 */
final class AuctionAccessPolicy {

  public function __construct(
    private readonly SellerManager $sellerManager,
  ) {}

  /**
   * Determines whether an account can manage an auction.
   */
  public function manage(
    Auction $auction,
    AccountInterface $account,
  ): AccessResultInterface {

    $allowed = FALSE;

    if ($account->isAuthenticated()) {
      if ($account->hasPermission('administer marketplace auctions')) {
        $allowed = TRUE;
      }
      elseif ($account->hasPermission('edit own marketplace auctions')) {
        $seller = $this->sellerManager
          ->getActiveSellerForUser((int) $account->id());

        $allowed = $seller !== NULL
          && (int) $auction->get('seller_id')->target_id
            === (int) $account->id()
          && (int) $auction->get('seller_profile_id')->target_id
            === (int) $seller->id();
      }
    }

    return ($allowed
      ? AccessResult::allowed()
      : AccessResult::forbidden())
      ->cachePerUser()
      ->cachePerPermissions()
      ->addCacheableDependency($auction)
      ->setCacheMaxAge(0);
  }

  /**
   * Determines whether an account can view an auction.
   */
  public function view(
    Auction $auction,
    AccountInterface $account,
  ): AccessResultInterface {

    if (in_array($auction->get('status')->value, [
      Auction::STATUS_DRAFT,
      Auction::STATUS_SCHEDULED,
      Auction::STATUS_CANCELLED,
    ], TRUE)) {
      return $this->manage($auction, $account);
    }

    return AccessResult::allowedIf(
      $account->hasPermission('view marketplace auctions')
    )
      ->cachePerPermissions()
      ->addCacheableDependency($auction)
      ->setCacheMaxAge(0);
  }

}
