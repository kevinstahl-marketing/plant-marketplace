<?php

declare(strict_types=1);

namespace Drupal\marketplace_order\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;

final class ReviewForm extends FormBase {

  public function getFormId(): string {
    return 'marketplace_review';
  }

  public function buildForm(array $form, FormStateInterface $form_state, $sale = NULL): array {
    $grower = \Drupal::service('marketplace_order.reviews')->eligible((int) $sale);
    $form_state->set('sale', (int) $sale);
    $form['rating'] = ['#type' => 'radios', '#title' => $this->t('Rate @grower', ['@grower' => $grower->name]),
      '#options' => [1 => $this->t('1 star'), 2 => $this->t('2 stars'), 3 => $this->t('3 stars'),
        4 => $this->t('4 stars'), 5 => $this->t('5 stars')], '#required' => TRUE];
    $form['body'] = ['#type' => 'textarea', '#title' => $this->t('Public review'),
      '#description' => $this->t('Optional, up to 1,500 characters. Leave out names, contact details and order numbers. You can submit only once. Reviews are moderated before publication.')];
    $form['submit'] = ['#type' => 'submit', '#value' => $this->t('Submit review')];
    return $form;
  }

  public function validateForm(array &$form, FormStateInterface $form_state): void {
    if (mb_strlen((string) $form_state->getValue('body')) > 1500) {
      $form_state->setErrorByName('body', $this->t('Use 1,500 characters or fewer.'));
    }
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $created = \Drupal::service('marketplace_order.reviews')->submit($form_state->get('sale'),
      (int) $form_state->getValue('rating'), (string) $form_state->getValue('body'));
    $this->messenger()->addStatus($created ? $this->t('Your review is awaiting moderation.') : $this->t('You already reviewed this purchase.'));
    $form_state->setRedirect('marketplace_order.wins');
  }

}
