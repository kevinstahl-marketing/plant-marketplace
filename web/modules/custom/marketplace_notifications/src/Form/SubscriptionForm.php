<?php

declare(strict_types=1);

namespace Drupal\marketplace_notifications\Form;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Url;

final class SubscriptionForm extends ConfirmFormBase {

  private string $kind;
  private int $target;
  private bool $add;

  public function access(AccountInterface $account, string $kind, string $target, string $operation): AccessResult {
    return AccessResult::allowedIf(\Drupal::service('marketplace_notifications.subscriptions')
      ->visible($kind, (int) $target, $account, $operation === 'add'))->cachePerUser()->setCacheMaxAge(0);
  }

  public function getFormId(): string {
    return 'marketplace_subscription_confirm';
  }

  public function getQuestion(): string {
    if ($this->kind === 'watch') {
      return (string) ($this->add ? $this->t('Add this auction to your watchlist?') : $this->t('Remove this auction from your watchlist?'));
    }
    return (string) ($this->add ? $this->t('Follow this grower?') : $this->t('Unfollow this grower?'));
  }

  public function getCancelUrl(): Url {
    return $this->kind === 'watch'
      ? Url::fromRoute('marketplace_auction.detail', ['marketplace_auction' => $this->target])
      : Url::fromRoute('marketplace_seller.storefront', ['marketplace_seller' => $this->target]);
  }

  public function buildForm(array $form, FormStateInterface $form_state, $kind = '', $target = '', $operation = ''): array {
    $this->kind = $kind;
    $this->target = (int) $target;
    $this->add = $operation === 'add';
    $entity = $this->kind === 'watch' ? 'marketplace_auction' : 'marketplace_seller';
    $form['item'] = ['#plain_text' => \Drupal::entityTypeManager()->getStorage($entity)->load($target)->label()];
    return parent::buildForm($form, $form_state);
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    \Drupal::service('marketplace_notifications.subscriptions')->change($this->kind, $this->target, $this->add);
    $this->messenger()->addStatus($this->t('Saved items updated.'));
    $form_state->setRedirect($this->kind === 'watch' ? 'marketplace_notifications.watchlist' : 'marketplace_notifications.growers');
  }

}
