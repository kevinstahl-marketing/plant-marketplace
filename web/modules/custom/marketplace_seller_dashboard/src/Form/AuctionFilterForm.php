<?php

declare(strict_types=1);

namespace Drupal\marketplace_seller_dashboard\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;

final class AuctionFilterForm extends FormBase {

  public function getFormId(): string {
    return 'marketplace_seller_auction_filter';
  }

  public function buildForm(
    array $form,
    FormStateInterface $form_state,
    array $filters = [],
    array $sortOptions = [],
  ): array {

    $form['#method'] = 'get';

    $form['#action'] = Url::fromRoute(
      'marketplace_seller_dashboard.auctions'
    )->toString();

    $form['#attributes']['class'][] =
      'auction-management__controls';

    $form['#token'] = FALSE;

    $form['status'] = [
      '#type' => 'hidden',
      '#default_value' => $filters['status'] ?? 'all',
    ];

    $form['q'] = [
      '#type' => 'search',
      '#title' => $this->t('Search auctions'),
      '#default_value' => $filters['q'] ?? '',
      '#maxlength' => 100,
    ];

    $form['sort'] = [
      '#type' => 'select',
      '#title' => $this->t('Sort by'),
      '#options' => $sortOptions,
      '#default_value' => $filters['sort'] ?? 'newest',
    ];

    $form['limit'] = [
      '#type' => 'select',
      '#title' => $this->t('Results per page'),
      '#options' => [10 => 10, 25 => 25, 50 => 50],
      '#default_value' => $filters['limit'] ?? 25,
    ];

    $form['apply'] = [
      '#type' => 'submit',
      '#value' => $this->t('Apply'),
    ];

    $form['reset'] = [
      '#type' => 'link',
      '#title' => $this->t('Reset'),
      '#url' => Url::fromRoute(
        'marketplace_seller_dashboard.auctions'
      ),
    ];

    return $form;
  }

  public function submitForm(
    array &$form,
    FormStateInterface $form_state,
  ): void {
    $query = [];

    foreach (['status', 'q', 'sort', 'limit'] as $key) {
      $query[$key] = $form_state->getValue($key);
    }

    $form_state->setRedirect(
      'marketplace_seller_dashboard.auctions',
      [],
      ['query' => $query],
    );
  }

}
