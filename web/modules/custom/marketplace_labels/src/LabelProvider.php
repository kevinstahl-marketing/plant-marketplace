<?php

declare(strict_types=1);

namespace Drupal\marketplace_labels;

use Drupal\marketplace_auction\ValueObject\ShippingSpecification;

interface LabelProvider {

  /** Returns rates in USD cents and opaque provider references. */
  public function rates(ShippingSpecification $package, array $destination, array $origin, string $operation): array;

  /**
   * Returns a tracking reference and printable PDF or NULL for definite refusal.
   * Exceptions indicate unknown outcomes and must never trigger a retry.
   */
  public function purchase(string $operation, string $service, int $cents, array $quote, array $destination): ?array;

}
