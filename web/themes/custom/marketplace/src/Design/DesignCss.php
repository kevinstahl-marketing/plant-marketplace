<?php

declare(strict_types=1);

namespace Drupal\marketplace\Design;

/**
 * Converts validated design settings into CSS custom properties.
 */
final class DesignCss {

  public static function render(array $values): string {
    $settings = DesignSettings::normalize($values);

    $variables = [
      'body-font-size' => $settings['body_font_size'] . 'px',
      'heading-letter-spacing' => $settings['heading_letter_spacing'] . 'px',
      'page-width' => $settings['max_page_width'],
      'page-margin' => $settings['min_page_margin'] . 'px',
      'control-input-radius' => $settings['input_corner_radius'] . 'px',
      'control-button-radius' => match ($settings['button_shape']) {
        'square' => '0px',
        'rounded' => '14px',
        'pill' => '9999px',
        default => '6px',
      },
      'control-button-height' => match ($settings['button_height']) {
        'compact' => '36px',
        'large' => '52px',
        default => '44px',
      },
      'control-button-border-width' =>
        $settings['button_border'] === 'subtle' ? '1px' : '2px',
    ];

    foreach (DesignSettings::numericDefinitions() as $key => $definition) {
      if (str_starts_with($key, 'glass_') || str_starts_with($key, 'header_')) {
        $variables[str_replace('_', '-', $key)] =
          $settings[$key] . $definition[4];
      }
    }

    $css = "html:root {\n";

    foreach ($variables as $name => $value) {
      $css .= "  --{$name}: {$value};\n";
    }

    $css .= "}\n";

    $material = $settings['greenhouse_glass'];

    $css .= ".glass-surface.glass-surface--default {\n";
    $css .= "  --material-opacity: var(--glass-{$material}-opacity);\n";
    $css .= "  --material-blur: var(--glass-{$material}-blur);\n";
    $css .= "  --material-border: var(--glass-{$material}-border);\n";

    if ($material === 'canopy') {
      $css .= "  --material-tint: var(--color-foreground);\n";
      $css .= "  --material-ink: var(--color-background);\n";
    }

    $css .= "}\n";

    // Apply configured header scroll behavior.
    if ($settings['header_scroll'] === 'always') {
      $css .= ".site-header-area.is-scroll-hidden { transform: none; }\n";
    }
    elseif ($settings['header_scroll'] === 'none') {
      $css .= ".site-header-area { position: relative; top: auto; }\n";
      $css .= ".site-header-area.is-scroll-hidden { transform: none; }\n";
    }

    return $css;
  }

}
