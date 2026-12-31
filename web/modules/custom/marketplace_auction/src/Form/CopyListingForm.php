<?php

declare(strict_types=1);

namespace Drupal\marketplace_auction\Form;

use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\marketplace_auction\Entity\Auction;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

final class CopyListingForm extends ConfirmFormBase {

  private int $source;

  public function getFormId(): string {
    return 'marketplace_copy_listing';
  }

  public function getQuestion() {
    return $this->t('Create a separate draft from this listing?');
  }

  public function getDescription() {
    return $this->t('The draft reuses the description, photos, plant details, shipping and pricing. Check that the photos represent this lot before publishing. Bids and transactions remain on the original listing.');
  }

  public function getCancelUrl(): Url {
    return Url::fromRoute('marketplace_auction.detail', ['marketplace_auction' => $this->source]);
  }

  public function buildForm(array $form, FormStateInterface $form_state, ?Auction $marketplace_auction = NULL): array {
    if (!$marketplace_auction || !\Drupal::service('marketplace_auction.management')->canCopy($marketplace_auction)) {
      throw new AccessDeniedHttpException();
    }
    $this->source = (int) $marketplace_auction->id();
    $form['source'] = ['#type' => 'item', '#title' => $this->t('Original listing'), '#plain_text' => $marketplace_auction->label()];
    return parent::buildForm($form, $form_state);
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $draft = \Drupal::service('marketplace_auction.management')->copyDraft($this->source);
    $this->messenger()->addStatus($this->t('Draft created. Review the listing before publication.'));
    $form_state->setRedirect('marketplace_auction.edit', ['marketplace_auction' => $draft->id()]);
  }

}
