<?php

declare(strict_types=1);

namespace Drupal\marketplace_connect\Enum;

/**
 * Represents the financial protection lifecycle of a marketplace payment.
 */
enum PaymentProtectionState: string {

  case ACTIVE = 'active';

  case CANCELED = 'canceled';

  case SETTLED = 'settled';

  public function canTransitionTo(self $next): bool {
    if ($this === $next) {
      return TRUE;
    }

    return match ($this) {
      self::ACTIVE => in_array($next, [
        self::CANCELED,
        self::SETTLED,
      ], TRUE),
      self::CANCELED,
      self::SETTLED => FALSE,
    };
  }

}
