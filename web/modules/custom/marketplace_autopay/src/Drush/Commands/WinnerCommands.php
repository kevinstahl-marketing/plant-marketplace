<?php

declare(strict_types=1);

namespace Drupal\marketplace_autopay\Drush\Commands;

use Consolidation\OutputFormatters\StructuredData\PropertyList;
use Drush\Attributes as CLI;
use Drush\Commands\DrushCommands;

/**
 * Reads worker and reconciliation evidence without loading or refreshing orders.
 */
final class WinnerCommands extends DrushCommands {

  /**
   * Read local settlement, payment and notification readiness together.
   */
  #[CLI\Command(name: 'marketplace:readiness')]
  public function readiness(): PropertyList {
    return new PropertyList([
      'settlement' => \Drupal::service('marketplace_order.settlement_report')->status(),
      'winner_payments' => \Drupal::service('marketplace_autopay.winner_report')->status(),
    ]);
  }

  /**
   * Inspect winner jobs and latest mismatches. Optionally scope to one order.
   */
  #[CLI\Command(name: 'marketplace:autopay-status')]
  #[CLI\Argument(name: 'orderId', description: 'Optional numeric order ID.')]
  public function status(?int $orderId = NULL): PropertyList {
    return new PropertyList(\Drupal::service('marketplace_autopay.winner_report')->status($orderId));
  }

}
