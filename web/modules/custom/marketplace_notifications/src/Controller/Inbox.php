<?php

declare(strict_types=1);

namespace Drupal\marketplace_notifications\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Database\Query\PagerSelectExtender;
use Drupal\Core\Link;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

final class Inbox extends ControllerBase {

  public function listing(): array {
    return $this->threads(FALSE);
  }

  public function reports(): array {
    return $this->threads(TRUE);
  }

  private function threads(bool $reports): array {
    $db = \Drupal::database();
    $uid = $this->currentUser()->id();
    $q = $db->select('marketplace_thread', 't');
    if ($reports) {
      $q->condition('reported', 0, '>');
    }
    else {
      $q->condition($q->orConditionGroup()->condition('buyer', $uid)->condition('seller', $uid));
    }
    $rows = $q->extend(PagerSelectExtender::class)->fields('t')->orderBy('updated', 'DESC')
      ->orderBy('id', 'DESC')->limit(20)->execute()->fetchAll();
    $listings = $this->entityTypeManager()->getStorage('marketplace_auction')->loadMultiple(array_column($rows, 'auction'));
    $items = [];
    foreach ($rows as $row) {
      $listing = $listings[$row->auction] ?? NULL;
      $label = $listing && $listing->access('view', $this->currentUser()) ? $listing->label() : $this->t('Conversation');
      $items[] = Link::createFromRoute($this->t('@label #@id · @date', [
        '@label' => $label, '@id' => $row->id, '@date' => \Drupal::service('date.formatter')->format($row->updated, 'short'),
      ]), $reports ? 'marketplace_notifications.report' : 'marketplace_notifications.thread', ['thread' => $row->id]);
    }
    $build = [
      '#cache' => ['max-age' => 0],
      'threads' => ['#theme' => 'item_list', '#items' => $items, '#empty' => $this->t('No conversations yet.')],
      'pager' => ['#type' => 'pager'],
    ];
    if (!$reports) {
      $count = $db->select('marketplace_message', 'm')->condition('recipient', $uid)
        ->condition('seen', 0)->countQuery()->execute()->fetchField();
      $build['count'] = ['#weight' => -1, '#markup' => $this->formatPlural($count, '1 unread message', '@count unread messages')];
    }
    return $build;
  }

  public function report(string $thread): array {
    $row = \Drupal::database()->select('marketplace_thread', 't')->fields('t')
      ->condition('id', $thread)->condition('reported', 0, '>')->execute()->fetchObject();
    if (!$row || !$this->currentUser()->hasPermission('moderate marketplace conversations')) {
      throw new AccessDeniedHttpException();
    }
    return self::history($row) + ['reporter' => ['#markup' => $this->t('Reported by account #@id', ['@id' => $row->reported])]];
  }

  public static function history(object $row): array {
    $messages = \Drupal::database()->select('marketplace_message', 'm')->extend(PagerSelectExtender::class)
      ->fields('m')->condition('thread', $row->id)->orderBy('id', 'DESC')->limit(25)->execute()->fetchAll();
    $items = [];
    foreach (array_reverse($messages) as $message) {
      $items[$message->id] = [
        $message->sender == $row->buyer ? t('Buyer') : t('Grower'),
        \Drupal::service('date.formatter')->format($message->created, 'short'),
        ['data' => ['#plain_text' => $message->body]],
      ];
    }
    return [
      '#cache' => ['max-age' => 0],
      'history' => ['#type' => 'table', '#header' => [t('From'), t('Sent'), t('Message')], '#rows' => $items],
      'pager' => ['#type' => 'pager'],
    ];
  }

}
