<?php

declare(strict_types=1);

namespace Drupal\marketplace_notifications\Form;

use Drupal\Core\Database\Query\PagerSelectExtender;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Link;

final class NoticeCenter extends FormBase {

  public function getFormId(): string {
    return 'marketplace_notification_center';
  }

  public function buildForm(array $form, FormStateInterface $form_state): array {
    $delivery = \Drupal::service('marketplace_notifications.delivery');
    $templates = $this->config('marketplace_notifications.settings')->get('templates');
    $form['#cache'] = ['max-age' => 0, 'contexts' => ['user']];
    $form['count'] = ['#type' => 'item', '#plain_text' => $this->formatPlural($delivery->unread(), '1 unread notification', '@count unread notifications')];
    $form['settings'] = Link::createFromRoute($this->t('Notification preferences'), 'marketplace_notifications.preferences')->toRenderable();
    $form['items'] = [
      '#type' => 'table', '#header' => [$this->t('Notification'), $this->t('Received'), $this->t('Status')],
      '#empty' => $this->t('You have no notifications yet.'),
    ];
    $rows = \Drupal::database()->select('marketplace_notice', 'n')->extend(PagerSelectExtender::class)
      ->fields('n', ['event_key', 'kind', 'uid', 'subject_id', 'created', 'read_at'])
      ->condition('uid', $this->currentUser()->id())->condition('created', 0, '>')
      ->orderBy('created', 'DESC')->orderBy('event_key')->limit(20)->execute();
    $page = [];
    foreach ($rows as $i => $row) {
      $url = $delivery->destination($row);
      $label = $templates[$row->kind]['subject'] ?? $this->t('Account update');
      $form['items'][$i]['event'] = $url ? Link::fromTextAndUrl($label, $url)->toRenderable()
        : ['#plain_text' => $this->t('Update no longer available')];
      $form['items'][$i]['time'] = ['#plain_text' => \Drupal::service('date.formatter')->format((int) $row->created, 'short')];
      if ($row->read_at) {
        $form['items'][$i]['status'] = ['#plain_text' => $this->t('Read')];
      }
      else {
        $page[] = $row->event_key;
        $form['items'][$i]['status'] = [
          '#type' => 'submit', '#value' => $this->t('Mark read'), '#name' => 'read_' . hash('sha256', $row->event_key),
          '#events' => [$row->event_key],
        ];
      }
    }
    if ($page) {
      $form['page'] = ['#type' => 'submit', '#name' => 'mark_page', '#value' => $this->t('Mark this page read'), '#events' => $page];
    }
    $form['pager'] = ['#type' => 'pager'];
    return $form;
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $button = $form_state->getTriggeringElement();
    $keys = $button['#events'] ?? [];
    if ($keys && isset($form_state->getUserInput()[$button['#name']])) {
      \Drupal::database()->update('marketplace_notice')->fields(['read_at' => \Drupal::time()->getCurrentTime()])
        ->condition('uid', $this->currentUser()->id())->condition('read_at', 0)
        ->condition('event_key', $keys, 'IN')->execute();
    }
  }

}
