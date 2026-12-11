<?php

declare(strict_types=1);

namespace Drupal\marketplace\Hook;

use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\marketplace\Design\DesignSettings;

/**
 * Alters the native marketplace theme settings form.
 */
final class ThemeSettingsHooks {

  use StringTranslationTrait;

  #[Hook('form_system_theme_settings_alter')]
  public function alter(
    array &$form,
    FormStateInterface $form_state,
  ): void {
    $config = \Drupal::config('marketplace.settings');
    $settings = DesignSettings::normalize($config->getRawData());

    $groups = [
      'typography' => 'Typography',
      'layout' => 'Layout',
      'controls' => 'Controls',
      'materials' => 'Glass materials',
      'header' => 'Header',
    ];

    $form['marketplace_design'] = [
      '#type' => 'details',
      '#title' => $this->t('Marketplace design system'),
      '#open' => TRUE,
      '#tree' => FALSE,
    ];

    foreach ($groups as $key => $label) {
      $form['marketplace_design'][$key] = [
        '#type' => 'details',
        '#title' => $this->t($label),
        '#open' => $key === 'typography',
      ];
    }

    foreach (DesignSettings::numericDefinitions() as $key => $definition) {
      [$default, $min, $max, $step, $unit] = $definition;

      $group = match (TRUE) {
        str_starts_with($key, 'header_') => 'header',
        str_starts_with($key, 'glass_') => 'materials',
        $key === 'min_page_margin' => 'layout',
        $key === 'input_corner_radius' => 'controls',
        default => 'typography',
      };

      $form['marketplace_design'][$group][$key] = [
        '#type' => 'number',
        '#title' => $this->t(ucfirst(str_replace('_', ' ', $key))),
        '#default_value' => $settings[$key],
        '#min' => $min,
        '#max' => $max,
        '#step' => $step,
        '#field_suffix' => $unit,
        '#required' => TRUE,
        '#parents' => [$key],
      ];
    }

    foreach (DesignSettings::SELECTS as $key => $definition) {
      [$default, $options] = $definition;

      $group = match ($key) {
        'max_page_width' => 'layout',
        'greenhouse_glass' => 'materials',
        'header_scroll', 'header_material', 'header_color_scheme' => 'header',
        default => 'controls',
      };

      $form['marketplace_design'][$group][$key] = [
        '#type' => 'select',
        '#title' => $this->t(ucfirst(str_replace('_', ' ', $key))),
        '#options' => array_map(
          fn ($label) => $this->t($label),
          $options,
        ),
        '#default_value' => $settings[$key],
        '#parents' => [$key],
      ];
    }
  }

}
