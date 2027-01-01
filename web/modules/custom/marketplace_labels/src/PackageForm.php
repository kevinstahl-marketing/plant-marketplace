<?php

declare(strict_types=1);

namespace Drupal\marketplace_labels;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\ContainerInterface;

final class PackageForm extends FormBase {

  public function __construct(private readonly PackagePresets $packages) {}

  public static function create(ContainerInterface $container): static {
    return new static($container->get('marketplace_labels.packages'));
  }

  public function getFormId(): string {
    return 'marketplace_labels_packages';
  }

  public static function fields(array $values): array {
    $fields = [];
    foreach ([
      'pounds' => new TranslatableMarkup('Pounds'), 'ounces' => new TranslatableMarkup('Ounces'),
      'length' => new TranslatableMarkup('Length (in)'), 'width' => new TranslatableMarkup('Width (in)'),
      'height' => new TranslatableMarkup('Height (in)'),
    ] as $key => $label) {
      $fields[$key] = [
        '#type' => 'number', '#title' => $label, '#min' => 0, '#step' => 0.01,
        '#default_value' => $values[$key] ?? '',
      ];
    }
    return $fields;
  }

  public function buildForm(array $form, FormStateInterface $form_state): array {
    $saved = $this->packages->load();
    $form['#cache']['max-age'] = 0;
    $form['back'] = ['#type' => 'link', '#title' => $this->t('Sales and shipments'), '#url' => Url::fromRoute('marketplace_order.sales')];
    $form['intro'] = ['#type' => 'item', '#markup' => $this->t('Save packed weights and outside dimensions. Package 1 fills new label forms by default. Leave unused packages blank.')];
    $form['packages'] = ['#tree' => TRUE];
    foreach (PackagePresets::SLOTS as $slot) {
      $form['packages'][$slot] = [
        '#type' => 'details', '#open' => $slot === 1 || isset($saved[$slot]),
        '#title' => $this->t('Package @slot', ['@slot' => $slot]),
        'name' => ['#type' => 'textfield', '#title' => $this->t('Package name'), '#maxlength' => 48, '#default_value' => $saved[$slot]['name'] ?? ''],
      ] + self::fields($saved[$slot] ?? []);
      if (isset($saved[$slot])) {
        $form['packages'][$slot]['remove'] = ['#type' => 'checkbox', '#title' => $this->t('Remove this package')];
      }
    }
    $form['submit'] = ['#type' => 'submit', '#value' => $this->t('Save packages')];
    return $form;
  }

  public function validateForm(array &$form, FormStateInterface $form_state): void {
    $input = [];
    foreach (PackagePresets::SLOTS as $slot) {
      $values = $form_state->getValue(['packages', $slot], []);
      if (!empty($values['remove'])) {
        continue;
      }
      unset($values['remove']);
      if (!array_filter($values, static fn ($value) => trim((string) $value) !== '')) {
        continue;
      }
      if (trim((string) $values['name']) === '') {
        $form_state->setError($form['packages'][$slot]['name'], $this->t('Enter a package name.'));
      }
      try {
        PackagePresets::specification($values);
        $input[$slot] = $values;
      }
      catch (\DomainException) {
        $form_state->setError($form['packages'][$slot], $this->t('Check package @slot. Enter a positive packed weight and all three dimensions.', ['@slot' => $slot]));
      }
    }
    $form_state->set('validated_packages', $input);
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $this->packages->save($form_state->get('validated_packages'));
    $this->messenger()->addStatus($this->t('Saved packages updated.'));
  }

}
