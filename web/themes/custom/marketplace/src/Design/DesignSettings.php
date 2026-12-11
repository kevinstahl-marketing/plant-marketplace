<?php

declare(strict_types=1);

namespace Drupal\marketplace\Design;

/**
 * Defines the marketplace's configurable design primitives.
 */
final class DesignSettings {

  /**
   * Returns supported numeric settings and their constraints.
   */
  public const NUMERIC = [
    'header_height' => [78, 60, 110, 2, 'px'],
    'header_logo_width' => [130, 40, 260, 10, 'px'],
    'header_padding' => [24, 12, 64, 4, 'px'],
    'header_category_height' => [48, 32, 80, 2, 'px'],
    'header_category_gap' => [28, 8, 48, 4, 'px'],
    'header_utility_height' => [32, 24, 60, 2, 'px'],
    'body_font_size' => [16, 14, 22, 1, 'px'],
    'heading_letter_spacing' => [-0.5, -3, 3, 0.5, 'px'],
    'min_page_margin' => [20, 10, 100, 1, 'px'],
    'input_corner_radius' => [4, 0, 10, 1, 'px'],
  ];

  /**
   * Returns the supported selection settings.
   */
  public const SELECTS = [
    'header_material' => [
      'mist',
      [
        'default' => 'Global material',
        'solid' => 'Solid background',
        'clear' => 'Clear',
        'mist' => 'Morning mist',
        'cloudlight' => 'Cloudlight',
        'canopy' => 'Deep canopy',
        'shelter' => 'Shelter',
      ],
    ],
    'header_color_scheme' => [
      'scheme-1',
      [
        'scheme-1' => 'Botanical',
        'scheme-2' => 'Neutral',
        'scheme-3' => 'Canopy',
      ],
    ],
    'header_scroll' => [
      'reveal',
      [
        'always' => 'Always sticky',
        'reveal' => 'Reveal on scroll up',
        'none' => 'Normal scrolling',
      ],
    ],
    'max_page_width' => [
      '90rem',
      [
        '90rem' => 'Standard',
        '110rem' => 'Wide',
      ],
    ],
    'button_shape' => [
      'soft',
      [
        'square' => 'Square',
        'soft' => 'Soft',
        'rounded' => 'Rounded',
        'pill' => 'Pill',
      ],
    ],
    'button_height' => [
      'standard',
      [
        'compact' => 'Compact',
        'standard' => 'Standard',
        'large' => 'Large',
      ],
    ],
    'button_border' => [
      'standard',
      [
        'subtle' => 'Subtle',
        'standard' => 'Standard',
      ],
    ],
    'greenhouse_glass' => [
      'cloudlight',
      [
        'clear' => 'Clear',
        'mist' => 'Morning mist',
        'cloudlight' => 'Cloudlight',
        'canopy' => 'Deep canopy',
        'shelter' => 'Shelter',
      ],
    ],
  ];

  /**
   * Returns the default glass material definitions.
   */
  public const MATERIALS = [
    'clear' => [22, 8, 12],
    'mist' => [48, 18, 16],
    'cloudlight' => [78, 24, 18],
    'canopy' => [92, 24, 24],
    'shelter' => [96, 20, 18],
  ];

  /**
   * Returns all numeric setting definitions.
   */
  public static function numericDefinitions(): array {
    $definitions = self::NUMERIC;

    foreach (self::MATERIALS as $name => $values) {
      $definitions["glass_{$name}_opacity"] = [
        $values[0],
        $name === 'shelter' ? 70 : 0,
        100,
        1,
        '%',
      ];
      $definitions["glass_{$name}_blur"] = [
        $values[1], 0, 40, 1, 'px',
      ];
      $definitions["glass_{$name}_border"] = [
        $values[2], 0, 40, 1, '%',
      ];
    }

    return $definitions;
  }

  /**
   * Returns installation defaults.
   */
  public static function defaults(): array {
    $defaults = [];

    foreach (self::numericDefinitions() as $key => $definition) {
      $defaults[$key] = $definition[0];
    }

    foreach (self::SELECTS as $key => $definition) {
      $defaults[$key] = $definition[0];
    }

    return $defaults;
  }

  /**
   * Normalizes settings before they are used for rendering.
   */
  public static function normalize(array $values): array {
    $settings = self::defaults();

    foreach (self::numericDefinitions() as $key => $definition) {
      [$default, $min, $max, $step] = $definition;
      $value = $values[$key] ?? $default;

      if (is_numeric($value) && is_finite((float) $value)) {
        $value = max($min, min($max, (float) $value));
        $value = $min + round(($value - $min) / $step) * $step;
        $settings[$key] = is_int($default) ? (int) $value : $value;
      }
    }

    foreach (self::SELECTS as $key => $definition) {
      [$default, $options] = $definition;
      $value = $values[$key] ?? $default;

      if (is_string($value) && array_key_exists($value, $options)) {
        $settings[$key] = $value;
      }
    }

    return $settings;
  }

}
