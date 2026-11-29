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

    $form['notice'] = [
      '#type' => 'item',
      '#plain_text' => $this->t(
        'Auction terms become locked when the first bid is received.'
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
          new ShippingSpecification(
            ...array_values($form_state->get('validated_shipping'))
          ),
          (string) $form_state->getValue('bidding_mode'),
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
