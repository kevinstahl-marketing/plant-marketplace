<?php

declare(strict_types=1);

namespace Drupal\marketplace_connect\Enum;

/**
 * Possible decisions for an existing payment intent.
 */
enum PaymentIntentAction: string {

  case REUSE = 'reuse';
  case CANCEL_AND_REPLACE = 'cancel_and_replace';
  case REPLACE_CANCELED = 'replace_canceled';
  case WAIT = 'wait';
  case RECONCILE_AUTHORIZATION = 'reconcile_authorization';
  case RECONCILE_PAYMENT = 'reconcile_payment';
  case BLOCK = 'block';

}
