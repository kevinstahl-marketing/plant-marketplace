<?php

declare(strict_types=1);

namespace Drupal\marketplace_seller\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\marketplace_seller\Entity\Seller;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

final class SellerAdminForm extends FormBase {

  public function getFormId(): string {
    return 'marketplace_seller_admin_form';
  }

  public function buildForm(
    array $form,
    FormStateInterface $form_state,
    ?Seller $marketplace_seller = NULL,
  ): array {

    if (
      !$marketplace_seller
      || !$this->currentUser()->hasPermission(
        'administer marketplace sellers'
      )
    ) {
      throw new AccessDeniedHttpException();
    }

    $seller = $marketplace_seller;

    $form_state->set('seller_id', (int) $seller->id());
    $form_state->set('original_changed', $seller->get('changed')->value);

    $form['#cache']['max-age'] = 0;

    $owner = $seller->get('user_id')->entity;

    $form['owner'] = [
      '#type' => 'item',
      '#title' => $this->t('Account owner'),
      '#plain_text' => $owner
        ? $owner->getDisplayName() . ' (#' . $owner->id() . ')'
        : $this->t('Missing account'),
    ];

    $form['name'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Store name'),
      '#default_value' => $seller->label(),
      '#maxlength' => 255,
      '#required' => TRUE,
    ];

    $form['description'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Seller biography'),
      '#default_value' => $seller->get('description')->value,
      '#rows' => 5,
    ];

    $form['location'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Public location'),
      '#default_value' => $seller->get('location')->value,
      '#maxlength' => 255,
    ];

    $form['shipping_policy'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Shipping policy'),
      '#default_value' => $seller->get('shipping_policy')->value,
      '#rows' => 5,
    ];

    $form['status'] = [
      '#type' => 'select',
      '#title' => $this->t('Seller status'),
      '#options' => [
        Seller::STATUS_PENDING => $this->t('Pending approval'),
        Seller::STATUS_REJECTED => $this->t('Application declined'),
        Seller::STATUS_ACTIVE => $this->t('Active'),
        Seller::STATUS_SUSPENDED => $this->t('Suspended'),
      ],
      '#default_value' => $seller->get('status')->value,
      '#required' => TRUE,
      '#description' => $this->t(
        'Only active sellers with active user accounts are eligible to publish and receive new bids.'
      ),
    ];

    $form['actions'] = [
      '#type' => 'actions',
    ];

    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Save seller'),
      '#button_type' => 'primary',
    ];

    $form['actions']['back'] = [
      '#type' => 'link',
      '#title' => $this->t('Back to sellers'),
      '#url' => Url::fromRoute(
        'view.marketplace_admin_sellers.page_1'
      ),
    ];

    return $form;
  }

  public function validateForm(
    array &$form,
    FormStateInterface $form_state,
  ): void {

    if (trim((string) $form_state->getValue('name')) === '') {
      $form_state->setErrorByName(
        'name',
        $this->t('Enter a store name.')
      );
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

    if (!$this->currentUser()->hasPermission(
      'administer marketplace sellers'
    )) {
      throw new AccessDeniedHttpException();
    }

    $id = (int) $form_state->get('seller_id');

    $storage = \Drupal::entityTypeManager()
      ->getStorage('marketplace_seller');

    $database = \Drupal::database();
    $transaction = $database->startTransaction();

    try {
      $exists = $database
        ->select('marketplace_seller', 's')
        ->fields('s', ['id'])
        ->condition('id', $id)
        ->forUpdate()
        ->execute()
        ->fetchField();

      if (!$exists) {
        throw new \DomainException('Seller not found.');
      }

      $storage->resetCache([$id]);
      $seller = $storage->load($id);

      if (!$seller instanceof Seller) {
        throw new \DomainException('Seller not found.');
      }

      if (
        (string) $seller->get('changed')->value
        !== (string) $form_state->get('original_changed')
      ) {
        throw new \DomainException(
          'This seller has changed. Reload the form before editing.'
        );
      }

      $previousStatus = $seller->get('status')->value;

      if ($form_state->getValue('status') === Seller::STATUS_REJECTED
        && !in_array($previousStatus, [Seller::STATUS_PENDING, Seller::STATUS_REJECTED], TRUE)) {
        throw new \DomainException('Only a pending application can be declined.');
      }

      foreach ([
        'name',
        'description',
        'location',
        'shipping_policy',
        'status',
      ] as $field) {
        $seller->set(
          $field,
          trim((string) $form_state->getValue($field))
        );
      }

      if ($seller->isActive()) {
        $owner = $seller->get('user_id')->entity;

        if (!$owner || !$owner->isActive()) {
          throw new \DomainException(
            'An active user account is required to activate a seller.'
          );
        }
      }

      $violations = $seller->validate();

      if (count($violations) > 0) {
        throw new \DomainException(
          (string) $violations->get(0)->getMessage()
        );
      }

      $seller->save();

      $userStorage = \Drupal::entityTypeManager()
        ->getStorage('user');

      $uid = $seller->getUserId();

      $userStorage->resetCache([$uid]);
      $owner = $userStorage->load($uid);

      if (!$owner) {
        throw new \DomainException('Seller account not found.');
      }

      $rolesBefore = $owner->getRoles();

      if ($seller->isActive()) {
        $owner->addRole('marketplace_buyer');
        $owner->addRole('marketplace_seller');
      }
      else {
        $owner->removeRole('marketplace_seller');
      }

      if ($rolesBefore !== $owner->getRoles()) {
        $owner->save();
      }

      unset($transaction);
    }
    catch (\Throwable $exception) {
      if (isset($transaction)) {
        $transaction->rollBack();
      }

      $storage->resetCache([$id]);

      if (!$exception instanceof \DomainException) {
        throw $exception;
      }

      $this->messenger()->addError($exception->getMessage());
      $form_state->setRedirect(
        'marketplace_seller.admin_edit',
        ['marketplace_seller' => $id]
      );
      return;
    }

    \Drupal::logger('marketplace_seller')->notice(
      'Administrator @uid updated seller @seller. Status: @old to @new.',
      [
        '@uid' => $this->currentUser()->id(),
        '@seller' => $id,
        '@old' => $previousStatus,
        '@new' => $seller->get('status')->value,
      ]
    );

    $this->messenger()->addStatus(
      $this->t('Seller changes saved.')
    );

    $form_state->setRedirect(
      'view.marketplace_admin_sellers.page_1'
    );
  }

}
