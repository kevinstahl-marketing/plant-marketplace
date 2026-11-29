<?php

declare(strict_types=1);

namespace Drupal\marketplace_auction\Form;

use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\marketplace_auction\Entity\Auction;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

final class AuctionCancelForm extends ConfirmFormBase {

  protected int $auctionId;

  public function getFormId(): string {
    return 'marketplace_auction_cancel_form';
  }

  public function getQuestion() {
    return $this->t('Cancel this auction?');
  }

  public function getDescription() {
    return $this->t(
      'The auction will be cancelled permanently. Its record will be retained. Auctions with bids cannot be cancelled through this form.'
    );
  }

  public function getConfirmText() {
    return $this->t('Cancel auction');
  }

  public function getCancelText() {
    return $this->t('Keep auction');
  }

  public function getCancelUrl(): Url {
    return Url::fromRoute(
      'marketplace_seller_dashboard.auction_manage',
      ['marketplace_auction' => $this->auctionId],
    );
  }

  public function buildForm(
    array $form,
    FormStateInterface $form_state,
    ?Auction $marketplace_auction = NULL,
  ): array {

    if (!$marketplace_auction
      || !$marketplace_auction->access('manage', $this->currentUser())) {
      throw new AccessDeniedHttpException();
    }

    $this->auctionId = (int) $marketplace_auction->id();

    $form_state->set('auction_id', $this->auctionId);

    $form['listing'] = [
      '#type' => 'item',
      '#title' => $this->t('Auction'),
      '#plain_text' => $marketplace_auction->label(),
    ];

    return parent::buildForm($form, $form_state);
  }

  public function submitForm(
    array &$form,
    FormStateInterface $form_state,
  ): void {

    $id = (int) $form_state->get('auction_id');

    try {
      \Drupal::service('marketplace_auction.management')
        ->cancel($id, $this->currentUser());

      $this->messenger()->addStatus(
        $this->t('Auction cancelled.')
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
