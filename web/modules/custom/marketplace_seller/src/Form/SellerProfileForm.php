<?php

declare(strict_types=1);

namespace Drupal\marketplace_seller\Form;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Session\AccountInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

final class SellerProfileForm extends FormBase {

  public function getFormId(): string {
    return 'marketplace_seller_profile_form';
  }

  public function access(
    AccountInterface $account,
  ): AccessResultInterface {

    $seller = \Drupal::service('marketplace_seller.manager')
      ->getActiveSellerForUser((int) $account->id());

    return AccessResult::allowedIf(
      $account->isAuthenticated()
      && $account->hasPermission('edit own marketplace seller profile')
      && $seller !== NULL
    )->cachePerUser()->setCacheMaxAge(0);
  }

  public function buildForm(
    array $form,
    FormStateInterface $form_state,
  ): array {

    if (!$this->access($this->currentUser())->isAllowed()) {
      throw new AccessDeniedHttpException();
    }

    $seller = \Drupal::service('marketplace_seller.manager')
      ->getActiveSellerForUser((int) $this->currentUser()->id());

    $form['#cache']['max-age'] = 0;

    $form['intro'] = [
      '#plain_text' => $this->t(
        'Manage the information customers see about your store.'
      ),
    ];

    $form['name'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Store name'),
      '#default_value' => $seller->label(),
      '#required' => TRUE,
      '#maxlength' => 255,
    ];

    $form['location'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Public location'),
      '#description' => $this->t(
        'City, region or general location. Do not enter a private address.'
      ),
      '#default_value' => $seller->get('location')->value,
      '#required' => TRUE,
      '#maxlength' => 255,
    ];

    $form['description'] = [
      '#type' => 'textarea',
      '#title' => $this->t('About your store'),
      '#default_value' => $seller->get('description')->value,
      '#rows' => 6,
    ];

    $form['shipping_policy'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Shipping policy'),
      '#default_value' => $seller->get('shipping_policy')->value,
      '#rows' => 5,
    ];

    $form['actions'] = ['#type' => 'actions'];

    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Save store profile'),
      '#button_type' => 'primary',
    ];

    return $form;
  }

  public function validateForm(
    array &$form,
    FormStateInterface $form_state,
  ): void {

    foreach (['name', 'location'] as $field) {
      $value = trim((string) $form_state->getValue($field));

      if ($value === '' || mb_strlen($value) > 255) {
        $form_state->setErrorByName(
          $field,
          $this->t('Enter a valid value.')
        );
      }
    }

    foreach (['description', 'shipping_policy'] as $field) {
      if (mb_strlen((string) $form_state->getValue($field)) > 20000) {
        $form_state->setErrorByName(
          $field,
          $this->t('This field exceeds 20,000 characters.')
        );
      }
    }
  }

  public function submitForm(
    array &$form,
    FormStateInterface $form_state,
  ): void {

    try {
      \Drupal::service('marketplace_seller.manager')
        ->updateOwnProfile(
          $this->currentUser(),
          (string) $form_state->getValue('name'),
          (string) $form_state->getValue('description'),
          (string) $form_state->getValue('location'),
          (string) $form_state->getValue('shipping_policy'),
        );

      $this->messenger()->addStatus(
        $this->t('Your store profile has been updated.')
      );
    }
    catch (\DomainException $exception) {
      $this->messenger()->addError($exception->getMessage());
    }

    $form_state->setRedirect('marketplace_seller.profile');
  }

}
