<?php

declare(strict_types=1);

namespace Drupal\marketplace_auction\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\marketplace_auction\Entity\Auction;
use Drupal\user\UserDataInterface;

/**
 * Private preflight guidance. The bid transaction always rechecks eligibility.
 */
final class BuyerReadiness {

  public function __construct(
    private readonly AccountProxyInterface $actor,
    private readonly EntityTypeManagerInterface $entities,
    private readonly ModuleHandlerInterface $modules,
    private readonly TimeInterface $time,
    private readonly UserDataInterface $data,
  ) {}

  public function issues(?Auction $auction): array {
    $user = $this->entities->getStorage('user')->loadUnchanged($this->actor->id());
    if (!$user || !$user->isAuthenticated() || !$user->isActive()) {
      return [t('An active account is required.')];
    }
    if ($this->data->get('marketplace_auction', $user->id(), 'registration')) {
      return [t('Use the verification link sent to your email address.')];
    }
    if (!$user->hasPermission('place marketplace bids')) {
      return [t('Buyer approval is required. Contact the marketplace for access.')];
    }
    if ($auction && (!$auction->access('view', $user) || !$auction->hasEligibleSeller()
      || !$auction->isOpen($this->time->getCurrentTime()))) {
      return [t('This auction is unavailable for bidding.')];
    }
    if ($auction && $auction->getSellerId() === (int) $user->id()) {
      return [t('You cannot bid on your own auction.')];
    }
    return $this->modules->invokeAll('marketplace_buyer_readiness', [$auction]);
  }

}
