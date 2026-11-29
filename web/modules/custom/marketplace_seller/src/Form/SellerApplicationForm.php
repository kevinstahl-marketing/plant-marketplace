<?php

declare(strict_types=1);

namespace Drupal\marketplace_seller\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;

final class SellerApplicationForm extends FormBase {

  public function getFormId(): string {
    return 'marketplace_seller_application_form';
  }

  public function buildForm(
    array $form,
    FormStateInterface $form_state,
  ): array {

    $form['#cache']['max-age'] = 0;

    $seller = \Drupal::service('marketplace_seller.manager')
      ->getSellerForUser((int) $this->currentUser()->id());

    if ($seller) {
      $form['existing'] = [
        '#type' => 'item',
        '#title' => $seller->label(),
        '#plain_text' => $this->t(
          'You already have a seller profile. Current status: @status.',
          ['@status' => $seller->get('status')->value]
        ),
      ];

      return $form;
    }

    $form['intro'] = [
      '#type' => 'item',
      '#plain_text' => $this->t(
        'Tell us about your nursery, collection or plant business. Applications are reviewed before selling privileges are enabled.'
      ),
    ];

    $form['name'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Store name'),
      '#maxlength' => 255,
      '#required' => TRUE,
    ];

    $form['location'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Public location'),
      '#description' => $this->t(
        'City, state or region. Do not enter your private street address.'
      ),
      '#maxlength' => 255,
      '#required' => TRUE,
    ];

    $form['description'] = [
      '#type' => 'textarea',
      '#title' => $this->t('About your business or collection'),
      '#rows' => 6,
      '#required' => TRUE,
    ];

    $form['shipping_policy'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Shipping policy'),
      '#rows' => 5,
      '#required' => TRUE,
    ];

    $form['actions'] = [
      '#type' => 'actions',
    ];

    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Submit application'),
      '#button_type' => 'primary',
    ];

    return $form;
  }

  public function validateForm(
    array &$form,
    FormStateInterface $form_state,
  ): void {

    foreach ([
      'name',
      'location',
      'description',
      'shipping_policy',
    ] as $field) {
      $value = trim((string) $form_state->getValue($field));

      if ($value === '' || mb_strlen($value) > 20000) {
        $form_state->setErrorByName(
          $field,
          $this->t('Enter a valid value.')
        );
      }
    }
  }

  public function submitForm(
    array &$form,
    FormStateInterface $form_state,
  ): void {

    try {
      \Drupal::service('marketplace_seller.manager')->apply(
        $this->currentUser(),
        (string) $form_state->getValue('name'),
        (string) $form_state->getValue('description'),
        (string) $form_state->getValue('location'),
        (string) $form_state->getValue('shipping_policy'),
      );
    }
    catch (\DomainException $exception) {
      $this->messenger()->addError($exception->getMessage());
      $form_state->setRebuild(TRUE);
      return;
    }

    $this->messenger()->addStatus(
      $this->t('Your seller application has been submitted for review.')
    );

    $form_state->setRedirect('marketplace_seller.apply');
  }

}
