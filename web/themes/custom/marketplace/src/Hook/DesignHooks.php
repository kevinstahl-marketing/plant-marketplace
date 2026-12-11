<?php

declare(strict_types=1);

namespace Drupal\marketplace\Hook;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\marketplace\Design\DesignCss;

/**
 * Attaches the configured marketplace design variables.
 */
final class DesignHooks {

  #[Hook('page_attachments_alter')]
  public function pageAttachmentsAlter(array &$attachments): void {
    $config = \Drupal::config('marketplace.settings');

    $attachments['#attached']['html_head'][] = [
      [
        '#tag' => 'style',
        '#attributes' => [
          'id' => 'marketplace-design-settings',
        ],
        '#value' => DesignCss::render($config->getRawData()),
        '#weight' => 100,
      ],
      'marketplace_design_settings',
    ];

    CacheableMetadata::createFromRenderArray($attachments)
      ->addCacheableDependency($config)
      ->applyTo($attachments);
  }

}
