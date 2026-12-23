<?php

declare(strict_types=1);

namespace Drupal\marketplace_seller\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Link;
use Drupal\Core\Url;
use Drupal\marketplace_seller\Entity\Seller;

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
        '#plain_text' => match ($seller->get('status')->value) {
          Seller::STATUS_ACTIVE => $this->t('Your application was approved. Review your profile and payment account before publishing an auction.'),
          Seller::STATUS_PENDING => $this->t('Your seller application is awaiting review.'),
          Seller::STATUS_REJECTED => $this->t('Your application was declined. Contact the marketplace if you have questions about this decision.'),
          default => $this->t('Selling is unavailable for this account. Contact the marketplace for assistance.'),
        },
      ];
      if ($seller->isActive()) {
        $links = [];
        foreach ([
          'marketplace_seller.profile' => $this->t('Edit store profile'),
          'marketplace_connect.payments' => $this->t('Review payment setup'),
          'marketplace_auction.create' => $this->t('Create an auction'),
        ] as $route => $label) {
          [$module] = explode('.', $route);
          if (\Drupal::moduleHandler()->moduleExists($module)) {
            $url = Url::fromRoute($route);
            if ($url->access()) {
              $links[] = Link::fromTextAndUrl($label, $url);
            }
          }
        }
        $form['next_steps'] = ['#theme' => 'item_list', '#items' => $links];
      }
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
