<?php

declare(strict_types=1);

namespace Drupal\marketplace_auction\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\marketplace_auction\Entity\Auction;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

final class AuctionPublishForm extends FormBase {

  public function getFormId(): string {
    return 'marketplace_auction_publish_form';
  }

  public function buildForm(
    array $form,
    FormStateInterface $form_state,
    ?Auction $marketplace_auction = NULL,
  ): array {

    if (!$marketplace_auction
      || !$marketplace_auction->access('manage', $this->currentUser())
      || $marketplace_auction->get('status')->value !== Auction::STATUS_DRAFT) {
      throw new AccessDeniedHttpException();
    }

    $form_state->set('auction_id', (int) $marketplace_auction->id());

    $form['#cache']['max-age'] = 0;

    $form['listing'] = [
      '#type' => 'item',
      '#title' => $this->t('Auction'),
      '#plain_text' => $marketplace_auction->label(),
    ];

    $form['publication'] = [
      '#type' => 'radios',
      '#title' => $this->t('Publication'),
      '#options' => [
        'now' => $this->t('Publish immediately'),
        'scheduled' => $this->t('Schedule for later'),
      ],
      '#default_value' => 'now',
      '#required' => TRUE,
    ];

    $form['starts_at'] = [
      '#type' => 'datetime',
      '#title' => $this->t('Scheduled start'),
      '#date_timezone' => date_default_timezone_get(),
      '#description' => $this->t(
        'Times use your current Drupal timezone.'
      ),
      '#states' => [
        'visible' => [
          ':input[name="publication"]' => [
            'value' => 'scheduled',
          ],
        ],
      ],
    ];

    $form['duration'] = [
      '#type' => 'select',
      '#title' => $this->t('Auction duration'),
      '#options' => [
        24 => $this->t('1 day'),
        72 => $this->t('3 days'),
        120 => $this->t('5 days'),
        168 => $this->t('7 days'),
      ],
      '#default_value' => 168,
      '#required' => TRUE,
    ];

    $form['notice'] = [
      '#type' => 'item',
      '#plain_text' => $this->t(
        'Publishing establishes the applicable marketplace commission agreement.'
      ),
    ];

    $form['actions'] = [
      '#type' => 'actions',
    ];

    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Confirm publication'),
      '#button_type' => 'primary',
    ];

    return $form;
  }

  public function validateForm(
    array &$form,
    FormStateInterface $form_state,
  ): void {

    $form_state->set('validated_start', NULL);

    if ($form_state->getValue('publication') !== 'scheduled') {
      return;
    }

    $date = $form_state->getValue('starts_at');

    if (!$date instanceof \Drupal\Core\Datetime\DrupalDateTime) {
      $form_state->setErrorByName(
        'starts_at',
        $this->t('Enter a valid start date.')
      );
      return;
    }

    $timestamp = $date->getTimestamp();

    if ($timestamp <= \Drupal::time()->getCurrentTime()) {
      $form_state->setErrorByName(
        'starts_at',
        $this->t('Choose a future start time.')
      );
      return;
    }

    $form_state->set('validated_start', $timestamp);
  }

  public function submitForm(
    array &$form,
    FormStateInterface $form_state,
  ): void {

    $id = (int) $form_state->get('auction_id');

    try {
      $auction = \Drupal::service('marketplace_auction.management')
        ->publish(
          $id,
          $this->currentUser(),
          (int) $form_state->getValue('duration'),
          $form_state->get('validated_start'),
        );
    }
    catch (\DomainException $exception) {
      $this->messenger()->addError($exception->getMessage());
      $form_state->setRebuild(TRUE);
      return;
    }

    $this->messenger()->addStatus(
      $auction->get('status')->value === Auction::STATUS_SCHEDULED
        ? $this->t('Auction successfully scheduled.')
        : $this->t('Auction successfully published.')
    );

    $form_state->setRedirect(
      'marketplace_seller_dashboard.auction_manage',
      ['marketplace_auction' => $id],
    );
  }

}
