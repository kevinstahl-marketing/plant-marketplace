<?php

declare(strict_types=1);

namespace Drupal\marketplace_auction\Form;

use Drupal\Core\Form\FormBase;
use Drupal\marketplace_auction\Entity\Auction;
use Drupal\marketplace_auction\Service\AuctionMediaManager;
use Drupal\marketplace_auction\ValueObject\ShippingSpecification;
use Drupal\Core\Form\FormStateInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Allows eligible sellers to create auctions.
 */
final class AuctionCreateForm extends FormBase {

  use AuctionListingFormTrait;

  public function getFormId(): string {
    return 'marketplace_auction_create_form';
  }

  public function buildForm(
    array $form,
    FormStateInterface $form_state,
  ): array {

    $seller = \Drupal::service('marketplace_seller.manager')
      ->getActiveSellerForUser(
        (int) $this->currentUser()->id()
      );

    if (!$seller) {
      throw new AccessDeniedHttpException();
    }

    $config = $this->config('marketplace_auction.settings');

    $form['#cache']['max-age'] = 0;

    $form['seller'] = [
      '#type' => 'item',
      '#title' => $this->t('Selling as'),
      '#plain_text' => $seller->label(),
    ];

    $form['title'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Listing title'),
      '#required' => TRUE,
      '#maxlength' => 255,
    ];

    $form['plant'] = \Drupal\marketplace_auction\PlantDetails::form();
    $form['description'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Description'),
      '#description' => $this->t(
        'Describe the specimen, its condition and origin.'
      ),
      '#required' => TRUE,
      '#rows' => 6,
    ];

    $this->buildPhotoFields($form);

    $form['starting_price'] = [
      '#type' => 'number',
      '#title' => $this->t('Starting price ($)'),
      '#required' => TRUE,
      '#min' => 0.01,
      '#max' => 100000,
      '#step' => 0.01,
    ];

    $form['bid_increment'] = [
      '#type' => 'number',
      '#title' => $this->t('Minimum bid increment ($)'),
      '#required' => TRUE,
      '#min' => 0.01,
      '#max' => 100000,
      '#step' => 0.01,
      '#default_value' => number_format(
        ((int) ($config->get('default_bid_increment') ?? 100)) / 100,
        2,
        '.',
        ''
      ),
    ];

    $this->buildBiddingMode($form);

    $form['duration'] = [
      '#type' => 'select',
      '#title' => $this->t('Auction duration'),
      '#options' => [
        24 => $this->t('1 day'),
        72 => $this->t('3 days'),
        120 => $this->t('5 days'),
        168 => $this->t('7 days'),
      ],
      '#default_value' => (int) ($config->get('default_duration_hours') ?? 168),
      '#required' => TRUE,
    ];


    $this->buildShippingFields($form);

    $form['notice'] = [
      '#type' => 'item',
      '#plain_text' => $this->t(
        'Publish immediately or save your listing privately as a draft.'
      ),
    ];

    $form['actions'] = [
      '#type' => 'actions',
    ];

    $form['actions']['draft'] = [
      '#type' => 'submit',
      '#value' => $this->t('Save as draft'),
      '#marketplace_save' => TRUE,
      '#marketplace_publish' => FALSE,
    ];

    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Publish auction'),
      '#marketplace_save' => TRUE,
      '#marketplace_publish' => TRUE,
    ];

    return $form;
  }

  public function validateForm(
    array &$form,
    FormStateInterface $form_state,
  ): void {

    $trigger = $form_state->getTriggeringElement();

    if (empty($trigger['#marketplace_save'])) {
      return;
    }


    $this->validateShipping($form_state);

    $photos = [];
    $seen = [];

    $mediaManager = \Drupal::service(
      'marketplace_auction.media_manager'
    );

    foreach ($form_state->getValue('photos', []) as $index => $photo) {
      $fid = (int) ($photo['file'][0] ?? 0);
      $alt = $this->resolvePhotoAlt(
        (string) ($photo['alt'] ?? ''),
        (string) $form_state->getValue('title'),
        (int) $index,
      );

      if (!$fid) {
        continue;
      }

      try {
        if (isset($seen[$fid])) {
          throw new \DomainException(
            'Duplicate photographs are not allowed.'
          );
        }

        $mediaManager->validatePhoto(
          (int) $this->currentUser()->id(),
          $fid,
          $alt
        );

        $seen[$fid] = TRUE;

        $photos[] = [
          'fid' => $fid,
          'alt' => $alt,
        ];
      }
      catch (\DomainException $exception) {
        $form_state->setErrorByName(
          'photos][' . $index . '][alt',
          $exception->getMessage()
        );
      }
    }

    if (empty($photos)) {
      $form_state->setErrorByName(
        'photos',
        $this->t('Upload at least one valid photograph.')
      );
    }

    $form_state->set('validated_photos', $photos);

    $this->validateListingTerms($form_state);
  }

  public function submitForm(
    array &$form,
    FormStateInterface $form_state,
  ): void {

    $publish = !empty(
      $form_state->getTriggeringElement()['#marketplace_publish']
    );

    try {
      $shipping = $form_state->get('validated_shipping');

      $specification = new ShippingSpecification(
        $shipping['package_weight_g'],
        $shipping['package_length_mm'],
        $shipping['package_width_mm'],
        $shipping['package_height_mm'],
        $shipping['handling_days'],
        $shipping['flat_shipping_cents'] ?? NULL,
        $shipping['shipping_destinations'] ?? NULL,
        $shipping['excluded_us_regions'] ?? NULL,
      );

      $auction = \Drupal::service('marketplace_auction.manager')
        ->createAuction(
          (int) $this->currentUser()->id(),
          (string) $form_state->getValue('title'),
          (string) $form_state->getValue('description'),
          (int) $form_state->get('starting_price_cents'),
          (int) $form_state->get('bid_increment_cents'),
          (int) $form_state->getValue('duration'),
          $form_state->get('validated_photos', []),
          $specification,
          (string) $form_state->getValue('bidding_mode'),
          $publish,
          $form_state->getValue('plant', []),
        );
    }
    catch (\DomainException $exception) {
      $this->messenger()->addError($exception->getMessage());
      $form_state->setRebuild(TRUE);
      return;
    }

    $this->messenger()->addStatus(
      $publish
        ? $this->t('Your auction has been published.')
        : $this->t('Your auction has been saved as a draft.')
    );

    $form_state->setRedirect(
      'marketplace_auction.detail',
      ['marketplace_auction' => $auction->id()]
    );
  }

}
