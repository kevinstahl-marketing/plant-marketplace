<?php

declare(strict_types=1);

namespace Drupal\marketplace_notifications\Plugin\Menu;

use Drupal\Core\Menu\MenuLinkDefault;

/**
 * Keep the existing account menu placement and expose its recipient's count.
 */
final class NotificationLink extends MenuLinkDefault {

  public function getTitle() {
    if (!\Drupal::currentUser()->isAuthenticated()) {
      return parent::getTitle();
    }
    $count = \Drupal::service('marketplace_notifications.delivery')->unread();
    return (string) $this->t('Notifications (@count unread)', ['@count' => $count]);
  }

  public function getCacheContexts() {
    return array_merge(parent::getCacheContexts(), ['user']);
  }

  public function getCacheMaxAge() {
    return 0;
  }

}
