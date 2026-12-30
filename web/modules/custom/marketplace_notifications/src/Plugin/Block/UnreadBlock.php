<?php

declare(strict_types=1);

namespace Drupal\marketplace_notifications\Plugin\Block;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Block\Attribute\Block;
use Drupal\Core\Block\BlockBase;
use Drupal\Core\Link;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;

#[Block(id: 'marketplace_unread', admin_label: new TranslatableMarkup('Marketplace notification count'))]
final class UnreadBlock extends BlockBase {

  protected function blockAccess(AccountInterface $account): AccessResult {
    return AccessResult::allowedIf($account->isAuthenticated())->cachePerUser();
  }

  public function build(): array {
    $count = \Drupal::service('marketplace_notifications.delivery')->unread();
    return Link::createFromRoute($this->t('Notifications (@count unread)', ['@count' => $count]),
      'marketplace_notifications.center')->toRenderable() + ['#cache' => ['max-age' => 0, 'contexts' => ['user']]];
  }

  public function getCacheMaxAge(): int {
    return 0;
  }

}
