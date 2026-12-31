<?php

declare(strict_types=1);

namespace Drupal\marketplace_auction\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Link;
use Drupal\Core\Url;
use Drupal\marketplace_auction\PlantDetails;

final class DiscoveryForm extends FormBase {

  public function getFormId(): string {
    return 'marketplace_discovery';
  }

  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form['#method'] = 'get';
    $form['#token'] = FALSE;
    $form['#action'] = Url::fromRoute('marketplace_auction.browse')->toString();
    $form['#attributes']['class'][] = 'auction-discovery';
    $form['search'] = ['#type' => 'search', '#title' => $this->t('Search listings, plants or growers'), '#maxlength' => 100, '#size' => 25];
    $form['grower'] = ['#type' => 'textfield', '#title' => $this->t('Grower name'), '#maxlength' => 100, '#size' => 18];
    foreach (['plant_category', 'plant_form'] as $field) {
      $options = PlantDetails::CHOICES[$field];
      $form[$field] = ['#type' => 'select', '#title' => PlantDetails::FIELDS[$field],
        '#options' => ['' => $this->t('All')] + array_combine($options, $options)];
    }
    foreach (['min' => $this->t('Minimum USD'), 'max' => $this->t('Maximum USD')] as $field => $title) {
      $form[$field] = ['#type' => 'number', '#title' => $title, '#min' => 0, '#max' => 21474836.47, '#step' => 0.01];
    }
    $form['window'] = ['#type' => 'select', '#title' => $this->t('Timing'), '#options' => [
      '' => $this->t('All open'), 'ending' => $this->t('Ends within one hour'), 'new' => $this->t('Opened in past day'),
    ]];
    $form['bids'] = ['#type' => 'select', '#title' => $this->t('Bids'), '#options' => [
      '' => $this->t('Any'), 'yes' => $this->t('With bids'), 'no' => $this->t('No bids'),
    ]];
    $form['sort'] = ['#type' => 'select', '#title' => $this->t('Sort by'), '#options' => [
      'end' => $this->t('Ending soonest'), 'new' => $this->t('Newest first'),
      'low' => $this->t('Lowest price'), 'high' => $this->t('Highest price'), 'popular' => $this->t('Most bids'),
    ]];
    foreach ($form as $key => &$element) {
      if ($key[0] !== '#') {
        $element['#default_value'] = $this->getRequest()->query->get($key, '');
      }
    }
    $form['apply'] = ['#type' => 'submit', '#value' => $this->t('Find auctions')];
    $form['clear'] = Link::createFromRoute($this->t('Clear filters'), 'marketplace_auction.browse')->toRenderable();
    return $form;
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $form_state->disableRedirect();
  }

}
