<?php

declare(strict_types=1);

namespace Drupal\marketplace_notifications\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Link;
use Drupal\Core\Url;
use Drupal\marketplace_notifications\Controller\Inbox;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

final class Conversation extends FormBase {

  public function getFormId(): string {
    return 'marketplace_conversation';
  }

  public function buildForm(array $form, FormStateInterface $form_state, $thread = 0, $auction = 0): array {
    $row = \Drupal::service('marketplace_notifications.messages')->conversation((int) $thread, (int) $auction);
    $form_state->set('thread', (int) $row->id)->set('auction', (int) $row->auction);
    $form['inbox'] = Link::createFromRoute($this->t('Back to messages'), 'marketplace_notifications.messages')->toRenderable();
    if ($row->listing->access('view', $this->currentUser())) {
      $form['listing'] = Link::createFromRoute($row->listing->label(), 'marketplace_auction.detail',
        ['marketplace_auction' => $row->auction])->toRenderable();
    }
    if ($row->order) {
      $url = $this->currentUser()->id() == $row->buyer
        ? Url::fromRoute('entity.commerce_order.user_view', ['user' => $row->buyer, 'commerce_order' => $row->order])
        : Url::fromRoute('marketplace_order.sale', ['sale' => $row->order]);
      if ($url->access($this->currentUser())) {
        $form['order'] = Link::fromTextAndUrl($this->t('View order'), $url)->toRenderable();
      }
    }
    if ($row->id) {
      $form += Inbox::history($row);
      $ids = array_keys($form['history']['#rows']);
      // A new reply may arrive between display and submit.
      $form['through'] = ['#type' => 'hidden', '#default_value' => $ids ? max($ids) : 0];
      $form_state->set('displayed', $ids);
      $form['read'] = ['#type' => 'submit', '#value' => $this->t('Mark displayed messages read'), '#action' => 'read'];
      if (!$row->reported) {
        $form['report'] = ['#type' => 'submit', '#value' => $this->t('Report conversation to moderators'), '#action' => 'reported'];
      }
      if (!$row->blocked) {
        $form['block'] = ['#type' => 'submit', '#value' => $this->t('Permanently block replies'), '#action' => 'blocked'];
      }
    }
    if ($row->blocked || !$row->allowed) {
      $form['closed'] = ['#markup' => $this->t('This conversation is closed to new messages.')];
    }
    else {
      $form['body'] = ['#type' => 'textarea', '#title' => $this->t('Message'),
        '#description' => $this->t('Up to 2,000 characters. Keep payment and personal information out of messages.')];
      $form['nonce'] = ['#type' => 'hidden', '#default_value' => bin2hex(random_bytes(16))];
      $form['send'] = ['#type' => 'submit', '#value' => $this->t('Send message'), '#action' => 'send', '#weight' => 1];
    }
    return $form;
  }

  public function validateForm(array &$form, FormStateInterface $form_state): void {
    $text = trim((string) $form_state->getValue('body'));
    if ($form_state->getTriggeringElement()['#action'] === 'send' && ($text === '' || mb_strlen($text) > 2000)) {
      $form_state->setErrorByName('body', $this->t('Enter a message of 1 to 2,000 characters.'));
    }
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    try {
      $id = \Drupal::service('marketplace_notifications.messages')->submit(
        $form_state->get('thread'), $form_state->get('auction'), $form_state->getTriggeringElement()['#action'],
        (string) $form_state->getValue('body'), (string) $form_state->getValue('nonce'), array_filter(
          $form_state->get('displayed') ?? [], fn ($id) => $id <= (int) $form_state->getValue('through'),
        ),
      );
      $form_state->setRedirect('marketplace_notifications.thread', ['thread' => $id]);
    }
    catch (TooManyRequestsHttpException) {
      $this->messenger()->addWarning($this->t('Message limit reached. Try again in five minutes.'));
      $form_state->setRebuild();
    }
  }

}
