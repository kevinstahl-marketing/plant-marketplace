<?php

declare(strict_types=1);

namespace Drupal\marketplace_overlap_test;

use Drupal\Core\Lock\DatabaseLockBackend;

/**
 * Holds the return request until the signed delivery observes contention.
 */
final class ObservedOrderLock extends DatabaseLockBackend {

  public function acquire($name, $timeout = 30.0) {
    if (!str_starts_with($name, 'commerce_order_update:')) {
      return parent::acquire($name, $timeout);
    }
    $dir = \Drupal::getContainer()->getParameter('site.path') . '/files/';
    $route = \Drupal::routeMatch()->getRouteName();
    if ($route === 'commerce_payment.notify') {
      $this->awaitFile($dir . 'return-owns-order');
    }
    $acquired = parent::acquire($name, $timeout);
    if ($acquired && $route === 'commerce_payment.checkout.return') {
      touch($dir . 'return-owns-order');
      $this->awaitFile($dir . 'webhook-contended');
    }
    elseif (!$acquired && $route === 'commerce_payment.notify') {
      touch($dir . 'webhook-contended');
    }
    return $acquired;
  }

  private function awaitFile(string $path): void {
    $deadline = microtime(TRUE) + 8;
    do {
      clearstatcache(TRUE, $path);
      if (is_file($path)) {
        return;
      }
      usleep(20000);
    } while (microtime(TRUE) < $deadline);
    throw new \RuntimeException('Timed out waiting for the other HTTP worker.');
  }

}
