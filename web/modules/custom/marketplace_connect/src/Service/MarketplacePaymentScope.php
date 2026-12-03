<?php

declare(strict_types=1);

namespace Drupal\marketplace_connect\Service;

use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\Core\Config\ConfigFactoryInterface;

/**
 * Determines which orders require marketplace payment management.
 */
final class MarketplacePaymentScope {

  public const MANAGED_KEY = 'marketplace_payment_managed';

  public function __construct(
    private readonly ConfigFactoryInterface $configFactory,
  ) {}

  public function isManaged(OrderInterface $order): bool {
    return $order->getData(self::MANAGED_KEY) === TRUE;
  }

  public function requiresProtection(OrderInterface $order): bool {
    if ($this->isManaged($order)) {
      return TRUE;
    }

    if ($order->bundle() !== 'auction_order') {
      return FALSE;
    }

    return (bool) $this->configFactory
      ->get('marketplace_connect.settings')
      ->get('payment_routing_enabled');
  }

}
