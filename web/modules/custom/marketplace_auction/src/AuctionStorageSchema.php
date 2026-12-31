<?php

declare(strict_types=1);

namespace Drupal\marketplace_auction;

use Drupal\Core\Entity\ContentEntityTypeInterface;
use Drupal\Core\Entity\Sql\SqlContentEntityStorageSchema;

/**
 * Supports active auction discovery and reminder deadlines.
 */
final class AuctionStorageSchema extends SqlContentEntityStorageSchema {

  protected function getEntitySchema(
    ContentEntityTypeInterface $entity_type,
    $reset = FALSE,
  ) {
    $schema = parent::getEntitySchema($entity_type, $reset);

    $table = $entity_type->getBaseTable();

    $schema[$table]['indexes']['marketplace_open_deadline'] = [
      'status', 'ends_at', 'id',
    ];

    return $schema;
  }

}
