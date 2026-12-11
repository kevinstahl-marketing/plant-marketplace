<?php

namespace Drupal\marketplace_overlap_test;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\DependencyInjection\ServiceProviderBase;

final class MarketplaceOverlapTestServiceProvider extends ServiceProviderBase {

  public function alter(ContainerBuilder $container): void {
    $container->getDefinition('lock')->setClass(ObservedOrderLock::class)->setLazy(FALSE);
  }

}
