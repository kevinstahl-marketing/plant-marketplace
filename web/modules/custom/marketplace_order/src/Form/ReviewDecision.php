<?php

declare(strict_types=1);

namespace Drupal\marketplace_order\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;

final class ReviewDecision extends FormBase {

  public function getFormId(): string {
    return 'marketplace_review_decision';
  }

  public function buildForm(array $form, FormStateInterface $form_state, $review = NULL): array {
    $moderate = $this->getRouteMatch()->getRouteName() === 'marketplace_order.moderate';
    $row = \Drupal::service('marketplace_order.reviews')->load((int) $review, $moderate);
    $form_state->set('review', (int) $review);
    $form['rating'] = ['#markup' => $this->t('@rating of 5 stars', ['@rating' => $row->rating])];
    $form['body'] = ['#type' => 'item', '#plain_text' => $row->body];
    $form['expected'] = ['#type' => 'hidden', '#default_value' => $row->status];
    if ($moderate) {
      $form['decision'] = ['#type' => 'radios', '#required' => TRUE,
        '#title' => $this->t('Current state is @state', ['@state' => $row->status]),
        '#options' => ['published' => $this->t('Publish'), 'hidden' => $this->t('Hide'), 'rejected' => $this->t('Reject')]];
    }
    $form['submit'] = ['#type' => 'submit', '#value' => $moderate ? $this->t('Apply decision') : $this->t('Report to moderators')];
    return $form;
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $decision = $form_state->getValue('decision') ?? 'reported';
    \Drupal::service('marketplace_order.reviews')->decide($form_state->get('review'), $decision, $form_state->getValue('expected'));
    $this->messenger()->addStatus($this->t('Thank you. Reload the list to see the current review state.'));
    $form_state->setRedirect($decision === 'reported' ? 'marketplace_auction.browse' : 'marketplace_order.reviews');
  }

}
