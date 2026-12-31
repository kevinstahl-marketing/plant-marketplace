<?php

declare(strict_types=1);

namespace Drupal\marketplace_notifications\Drush\Commands;

use Consolidation\OutputFormatters\StructuredData\PropertyList;
use Drupal\Core\Site\Settings;
use Drupal\user\Entity\User;
use Drush\Attributes as CLI;
use Drush\Commands\DrushCommands;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Local notice diagnostics and controlled recovery.
 */
final class NoticeCommands extends DrushCommands {

  /**
   * Show local delivery counts and events needing attention without sending.
   */
  #[CLI\Command(name: 'marketplace:notice-status')]
  public function status(): PropertyList {
    $db = \Drupal::database();
    $counts = $db->select('marketplace_notice', 'n')->fields('n', ['status'])->groupBy('status');
    $counts->addExpression('COUNT(*)', 'total');
    $enabled = \Drupal::config('marketplace_notifications.settings')->get('delivery_enabled') === TRUE;
    $pending = $db->select('marketplace_notice', 'n')->condition('status', 'pending')
      ->condition('available', \Drupal::time()->getCurrentTime(), '<=');
    $oldest = (clone $pending)->fields('n', ['available'])->orderBy('available')->range(0, 1)->execute()->fetchField();
    $attention = [];
    foreach (['failed', 'review', 'sending', 'pending'] as $status) {
      $attention[$status] = $db->select('marketplace_notice', 'n')
        ->fields('n', ['event_key', 'attempts', 'available'])->condition('status', $status)
        ->orderBy('available')->orderBy('event_key')->range(0, 25)->execute()->fetchAll(\PDO::FETCH_ASSOC);
    }
    return new PropertyList([
      'delivery_enabled' => $enabled, 'counts' => $counts->execute()->fetchAllKeyed(),
      'oldest_due_seconds' => $oldest === FALSE ? NULL : max(0, \Drupal::time()->getCurrentTime() - (int) $oldest),
      'urgent_due' => (int) (clone $pending)->condition('priority', 1)->countQuery()->execute()->fetchField(),
      'pending_due' => (int) $pending->countQuery()->execute()->fetchField(),
      'first_events' => $attention, 'requeue_allowed_status' => 'failed',
    ]);
  }

  /**
   * Requeue a definitive failure without contacting the transport.
   */
  #[CLI\Command(name: 'marketplace:retry-notice')]
  #[CLI\Argument(name: 'event', description: 'Exact failed event key from marketplace:notice-status.')]
  public function retry(string $event): string {
    $actor = \Drupal::currentUser()->getAccount();
    $os = function_exists('posix_geteuid') ? posix_geteuid() : NULL;
    if (!$actor->isAuthenticated() && $os !== NULL) {
      $map = Settings::get('marketplace_notifications.recovery_operators', []);
      $actor = isset($map[$os]) ? User::load($map[$os]) : NULL;
    }
    $context = ['@uid' => $actor?->id() ?? 0, '@os' => $os ?? 'unknown'];
    $logger = \Drupal::logger('marketplace_notifications');
    if (!$actor?->isAuthenticated() || !User::load($actor->id())?->isActive()
      || !$actor->hasPermission('retry failed marketplace notices')) {
      $logger->warning('Notice retry denied for Drupal uid @uid, OS uid @os.', $context);
      throw new AccessDeniedHttpException('Notice retry permission required.');
    }
    if (!preg_match('/^[a-z_]+\.\d+\.\d+\.\d+$/D', $event)
      || !\Drupal::database()->update('marketplace_notice')
        ->fields(['status' => 'pending', 'available' => \Drupal::time()->getCurrentTime()])
        ->condition('event_key', $event)->condition('status', 'failed')->execute()) {
      throw new \DomainException('Only a definitively failed event can be requeued.');
    }
    $logger->notice('Requeued @event by Drupal uid @uid, OS uid @os.', $context + ['@event' => $event]);
    return 'Event requeued for the next enabled delivery run.';
  }

}
