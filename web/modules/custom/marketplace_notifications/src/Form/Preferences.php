<?php

declare(strict_types=1);

namespace Drupal\marketplace_notifications\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;

final class Preferences extends FormBase {

  public function getFormId(): string {
    return 'marketplace_notification_preferences';
  }

  public function buildForm(array $form, FormStateInterface $form_state): array {
    $options = \Drupal::service('marketplace_notifications.subscriptions')->preferences((int) $this->currentUser()->id());
    $form['info'] = ['#plain_text' => $this->t('These settings affect optional updates. Bid, payment and shipment notices stay enabled.')];
    foreach ([
      'ending' => $this->t('Remind me during the last hour of auctions I watch or bid on'),
      'grower_open' => $this->t('Show new auctions from growers I follow'),
      'email' => $this->t('Also email me these updates when email delivery is available'),
    ] as $key => $label) {
      $form[$key] = ['#type' => 'checkbox', '#title' => $label, '#default_value' => $options[$key]];
    }
    $form['save'] = ['#type' => 'submit', '#value' => $this->t('Save preferences')];
    return $form;
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    \Drupal::service('marketplace_notifications.subscriptions')->setPreferences($form_state->getValues());
    $this->messenger()->addStatus($this->t('Preferences saved.'));
    $form_state->setRedirect('marketplace_notifications.center');
  }

}
