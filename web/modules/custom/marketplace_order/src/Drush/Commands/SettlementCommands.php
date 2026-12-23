<?php

declare(strict_types=1);

namespace Drupal\marketplace_order\Drush\Commands;

use Consolidation\OutputFormatters\StructuredData\PropertyList;
use Drush\Attributes as CLI;
use Drush\Commands\DrushCommands;

final class SettlementCommands extends DrushCommands {

  /**
   * Inspect auction and order handoff queues without processing sales.
   */
  #[CLI\Command(name: 'marketplace:settlement-status')]
  public function status(): PropertyList {
    return new PropertyList(\Drupal::service('marketplace_order.settlement_report')->status());
  }

}
