<?php

declare(strict_types=1);

namespace Drupal\marketplace_auction\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\marketplace_auction\Entity\Auction;
use Drupal\marketplace_auction\ValueObject\ShippingSpecification;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

final class AuctionEditForm extends FormBase {

  use AuctionListingFormTrait;

  public function getFormId(): string {
    return 'marketplace_auction_edit_form';
  }

  public function buildForm(
    array $form,
    FormStateInterface $form_state,
    ?Auction $marketplace_auction = NULL,
  ): array {

    $auction = $marketplace_auction;

    if (!$auction || !$auction->access('manage', $this->currentUser())) {
      throw new AccessDeniedHttpException();
    }

    $status = $auction->get('status')->value;

    if (
      !in_array($status, [
        Auction::STATUS_DRAFT,
        Auction::STATUS_SCHEDULED,
        Auction::STATUS_OPEN,
      ], TRUE)
      || (int) $auction->get('bid_count')->value > 0
      || (
        $status !== Auction::STATUS_DRAFT
        && (int) $auction->get('ends_at')->value
          <= \Drupal::time()->getCurrentTime()
      )
    ) {
      throw new AccessDeniedHttpException();
    }

    $form_state->set('auction_id', (int) $auction->id());

    $form['#cache']['max-age'] = 0;

    $form['title'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Listing title'),
      '#default_value' => $auction->label(),
      '#maxlength' => 255,
      '#required' => TRUE,
    ];

    $form['plant'] = \Drupal\marketplace_auction\PlantDetails::form($auction);
    $form['description'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Description'),
      '#default_value' => $auction->get('description')->value,
      '#rows' => 8,
      '#required' => TRUE,
    ];

    foreach ([
      'starting_price' => $this->t('Starting price ($)'),
      'bid_increment' => $this->t('Minimum bid increment ($)'),
    ] as $field => $label) {

      $form[$field] = [
        '#type' => 'number',
        '#title' => $label,
        '#default_value' => number_format(
          (int) $auction->get($field)->value / 100,
          2,
          '.',
          '',
        ),
        '#min' => 0.01,
        '#max' => 100000,
        '#step' => 0.01,
        '#required' => TRUE,
      ];
    }

    $this->buildBiddingMode($form, $auction);
    $this->buildShippingFields($form, $auction);

    $commercialTermsLocked = $status === Auction::STATUS_OPEN
      || (
        $status === Auction::STATUS_SCHEDULED
        && (int) $auction->get('starts_at')->value
          <= \Drupal::time()->getCurrentTime()
      );

    $form_state->set(
      'commercial_terms_locked',
      $commercialTermsLocked,
    );

    if ($commercialTermsLocked) {
      foreach ([
        'starting_price',
        'bid_increment',
        'bidding_mode',
        'shipping',
      ] as $field) {
        unset($form[$field]);
      }

      $form['locked_terms'] = [
        '#type' => 'details',
        '#title' => $this->t('Locked auction terms'),
        '#open' => TRUE,
      ];

      $form['locked_terms']['summary'] = [
        '#theme' => 'item_list',
        '#items' => [
          $this->t('Starting price: $@price', [
            '@price' => number_format(
              (int) $auction->get('starting_price')->value / 100,
              2,
            ),
          ]),
          $this->t('Bid increment: $@price', [
            '@price' => number_format(
              (int) $auction->get('bid_increment')->value / 100,
              2,
            ),
          ]),
          $this->t('Bidding mode: @mode', [
            '@mode' => $auction->get('bidding_mode')->value,
          ]),
          $this->t('Shipping specifications and auction deadlines are locked.'),
        ],
      ];
    }


    $form['notice'] = [
      '#type' => 'item',
      '#plain_text' => $this->t(
        'Commercial terms are locked when the auction goes live. Listing content is locked when the first bid is received.'
      ),
    ];

    $form['actions'] = [
      '#type' => 'actions',
    ];

    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Save changes'),
      '#button_type' => 'primary',
    ];

    $form['actions']['cancel'] = [
      '#type' => 'link',
      '#title' => $this->t('Back to auction'),
      '#url' => \Drupal\Core\Url::fromRoute(
        'marketplace_seller_dashboard.auction_manage',
        ['marketplace_auction' => $auction->id()],
      ),
    ];

    return $form;
  }

  public function validateForm(
    array &$form,
    FormStateInterface $form_state,
  ): void {

    if ($form_state->get('commercial_terms_locked')) {
      $auction = \Drupal::entityTypeManager()
        ->getStorage('marketplace_auction')
        ->load($form_state->get('auction_id'));

      if (!$auction) {
        $form_state->setErrorByName('title', $this->t('Auction not found.'));
        return;
      }

      foreach (['starting_price', 'bid_increment'] as $field) {
        $form_state->setValue(
          $field,
          number_format(
            (int) $auction->get($field)->value / 100,
            2,
            '.',
            '',
          ),
        );
      }

      $this->validateListingTerms($form_state);
      return;
    }

    $this->validateListingTerms($form_state);
    $this->validateShipping($form_state);
  }

  public function submitForm(
    array &$form,
    FormStateInterface $form_state,
  ): void {

    $id = (int) $form_state->get('auction_id');

    try {
      \Drupal::service('marketplace_auction.management')
        ->editListing(
          $id,
          $this->currentUser(),
          (string) $form_state->getValue('title'),
          (string) $form_state->getValue('description'),
          (int) $form_state->get('starting_price_cents'),
          (int) $form_state->get('bid_increment_cents'),
          $form_state->get('commercial_terms_locked')
            ? NULL
            : new ShippingSpecification(
              ...array_values($form_state->get('validated_shipping'))
            ),
          $form_state->get('commercial_terms_locked')
            ? NULL
            : (string) $form_state->getValue('bidding_mode'),
          $form_state->getValue('plant', []),
        );

      $this->messenger()->addStatus(
        $this->t('Auction changes saved.')
      );
    }
    catch (\DomainException $exception) {
      $this->messenger()->addError($exception->getMessage());
    }

    $form_state->setRedirect(
      'marketplace_seller_dashboard.auction_manage',
      ['marketplace_auction' => $id],
    );
  }

}
