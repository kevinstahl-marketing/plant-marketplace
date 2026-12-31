<?php

declare(strict_types=1);

namespace Drupal\marketplace_auction;

use Drupal\Core\Url;
use Drupal\marketplace_auction\Entity\Auction;

/**
 * A shared render element with a server-rendered, no-script fallback.
 */
final class LiveAuction {

  public static function build(Auction $auction, bool $detail = FALSE): array {
    $ends = (int) $auction->get('ends_at')->value;
    $count = (int) $auction->get('bid_count')->value;
    $price = (int) $auction->get($count ? 'current_price' : 'starting_price')->value;
    $state = $auction->get('status')->value;
    $formatter = \Drupal::service('date.formatter');
    if (!in_array($state, [Auction::STATUS_OPEN, Auction::STATUS_CLOSED], TRUE)) {
      $label = $auction->getFieldDefinition('status')->getSetting('allowed_values')[$state] ?? $state;
      return ['#plain_text' => $state === Auction::STATUS_SCHEDULED
        ? t('Scheduled to start @date', ['@date' => $formatter->format((int) $auction->get('starts_at')->value, 'medium')])
        : $label, '#cache' => ['max-age' => 0]];
    }
    $open = $auction->isOpen(\Drupal::time()->getCurrentTime()) && $auction->hasEligibleSeller();
    $settings = \Drupal::config('marketplace_auction.settings');
    $build = [
      '#type' => 'container',
      '#attributes' => ['data-live-auction' => $auction->id(), 'data-detail' => (int) $detail],
      '#attached' => [
        'library' => ['marketplace_auction/live'],
        'drupalSettings' => ['auctionLive' => [
          'url' => Url::fromRoute('marketplace_auction.live')->toString(),
          'interval' => max(5, (int) ($settings->get('poll_seconds') ?? 20)),
        ]],
      ],
      '#cache' => ['max-age' => 0],
    ];
    $values = [
      'summary' => $detail ? t('Current price USD @price · Total bids: @count', ['@price' => number_format($price / 100, 2), '@count' => $count]) : '',
      'status' => $open ? t('Accepting bids') : t('Not accepting bids'),
      'end' => $open ? t('Ends @date', ['@date' => $formatter->format($ends, 'medium')])
        : t('Closing time @date', ['@date' => $formatter->format($ends, 'medium')]),
      'clock' => '',
      'position' => '',
      'connection' => '',
    ];
    foreach ($values as $key => $value) {
      $build[$key] = ['#type' => 'container', '#attributes' => ['data-part' => $key], ['#plain_text' => $value]];
    }
    $build['position']['#attributes']['role'] = 'status';
    $build['status']['#attributes']['aria-live'] = 'polite';
    return $build;
  }

}
