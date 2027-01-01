<?php

declare(strict_types=1);

namespace Drupal\marketplace_labels;

use Drupal\marketplace_auction\ValueObject\ShippingSpecification;

interface LabelProvider {

  /** Returns service names mapped to prices in USD cents. */
  public function rates(ShippingSpecification $package, array $destination): array;

  /**
   * Returns a tracking reference and printable PDF or NULL for definite refusal.
   * Exceptions indicate unknown outcomes and must never trigger a retry.
   */
  public function purchase(string $operation, string $service, int $cents, array $package, array $destination): ?array;

}
