<?php

declare(strict_types=1);

namespace Drupal\marketplace_labels;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

final class OriginForm extends FormBase {

  public function __construct(private readonly PackagePresets $packages) {}

  public static function create(ContainerInterface $container): static {
    return new static($container->get('marketplace_labels.packages'));
  }

  public function getFormId(): string {
    return 'marketplace_labels_origin';
  }

  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form['#cache']['max-age'] = 0;
    $form['address'] = [
      '#type' => 'address', '#title' => $this->t('US ship-from and return address'),
      '#description' => $this->t('Use only synthetic addresses for sandbox shipments. Rate requests share the origin and destination with the selected test provider.'),
      '#required' => TRUE, '#available_countries' => ['US'],
      '#default_value' => $this->packages->origin() ?: ['country_code' => 'US'],
    ];
    $form['save'] = ['#type' => 'submit', '#value' => $this->t('Save shipping origin')];
    if ($this->packages->origin()) {
      $form['remove'] = [
        '#type' => 'submit', '#value' => $this->t('Remove saved origin'),
        '#submit' => ['::remove'], '#limit_validation_errors' => [], '#attributes' => ['formnovalidate' => 'formnovalidate'],
      ];
    }
    return $form;
  }

  public function remove(array &$form, FormStateInterface $form_state): void {
    $this->packages->saveOrigin([]);
    $this->messenger()->addStatus($this->t('Origin removed.'));
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $this->packages->saveOrigin($form_state->getValue('address'));
    $this->messenger()->addStatus($this->t('Origin saved. Request new rates for any open quotes.'));
    $form_state->setRedirect('marketplace_order.sales');
  }

}
