<?php

declare(strict_types=1);

namespace Drupal\marketplace_auction\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Link;
use Drupal\Core\Url;
use Drupal\marketplace_auction\Entity\Auction;
use Drupal\marketplace_auction\Form\BidForm;

final class AuctionController extends ControllerBase {

  public function view(Auction $marketplace_auction): array {

    $auction = $marketplace_auction;
    $account = $this->currentUser();
    $now = \Drupal::time()->getCurrentTime();

    $open = $auction->isOpen($now) && $auction->hasEligibleSeller();

    $build = [
      '#cache' => [
        'max-age' => 0,
      ],
    ];

    $build['title'] = [
      '#type' => 'html_tag',
      '#tag' => 'h2',
      '#value' => \Drupal\Component\Utility\Html::escape($auction->label()),
    ];

    $build['images'] = [
      '#type' => 'container',
      '#attributes' => [
        'class' => ['auction-images'],
      ],
    ];

    foreach ($auction->get('images')->referencedEntities() as $media) {
      if (!$media->access('view', $account)
        || !$media->hasField('field_media_image')) {
        continue;
      }

      $image = $media->get('field_media_image')->first();
      $file = $image?->entity;

      if (!$file) {
        continue;
      }

      $build['images'][] = [
        '#theme' => 'image_style',
        '#style_name' => 'large',
        '#uri' => $file->getFileUri(),
        '#alt' => $image->alt ?? '',
      ];
    }

    $build['description'] = [
      '#type' => 'processed_text',
      '#text' => $auction->get('description')->value ?? '',
      '#format' => $auction->get('description')->format
        ?? 'plain_text',
    ];

    $grower = Url::fromRoute('marketplace_seller.storefront', ['marketplace_seller' => $auction->get('seller_profile_id')->target_id]);
    if ($auction->hasEligibleSeller() && $grower->access($account)) {
      $build['grower'] = Link::fromTextAndUrl($this->t('Visit @grower', ['@grower' => $auction->getSellerProfile()->label()]), $grower)->toRenderable();
    }
    $build['live'] = \Drupal\marketplace_auction\LiveAuction::build($auction, TRUE);
    $build['details'] = [
      '#theme' => 'item_list',
      '#items' => [$this->t('Bid increment USD @amount', ['@amount' => number_format($auction->get('bid_increment')->value / 100, 2)])],
    ];

    foreach (\Drupal\marketplace_auction\PlantDetails::FIELDS as $field => $label) {
      if (!$auction->get($field)->isEmpty()) {
        $build['details']['#items'][] = $this->t('@label · @value', ['@label' => $label, '@value' => $auction->get($field)->value]);
      }
    }

    if (!$auction->get('flat_shipping_cents')->isEmpty()) {
      $cents = (int) $auction->get('flat_shipping_cents')->value;
      $build['details']['#items'][] = $this->t('Flat shipping USD @amount', [
        '@amount' => sprintf('%d.%02d', intdiv($cents, 100), $cents % 100),
      ]);
      $build['details']['#items'][] = $this->t('Ships to @countries', [
        '@countries' => str_replace(',', ', ', (string) $auction->get('shipping_destinations')->value),
      ]);
      if ($excluded = $auction->get('excluded_us_regions')->value) {
        $build['details']['#items'][] = $this->t('Seller does not ship to these US regions · @regions', [
          '@regions' => str_replace(',', ', ', $excluded),
        ]);
      }
      $days = (int) $auction->get('handling_days')->value;
      $build['details']['#items'][] = $this->formatPlural($days, 'Handling time of 1 business day', 'Handling time of @count business days');
    }

    if ($open
      && $account->isAuthenticated()
      && $account->hasPermission('place marketplace bids')
      && (int) $account->id() !== $auction->getSellerId()) {

      $build['bid_form'] = $this->formBuilder()->getForm(
        BidForm::class,
        $auction
      );
    }
    elseif ($open && $account->isAnonymous()) {
      $options = ['query' => ['destination' => Url::fromRoute('marketplace_auction.detail', [
        'marketplace_auction' => $auction->id(),
      ])->toString()]];
      $links = [Link::createFromRoute($this->t('Log in to bid'), 'user.login', [], $options)];
      $registration = Url::fromRoute('user.register', [], $options);
      if ($registration->access($account)) {
        $links[] = Link::fromTextAndUrl($this->t('Create an account'), $registration);
      }
      $build['notice'] = ['#theme' => 'item_list', '#items' => $links];
    }
    elseif ($open) {
      $build['notice'] = [
        '#plain_text' => (int) $account->id() === $auction->getSellerId()
          ? $this->t('You own this auction.')
          : $this->t('Your account needs bidding permission to place a bid.'),
      ];
    }

    $history = \Drupal::service('marketplace_auction.bid_history')
      ->getHistory((int) $auction->id(), (int) $account->id());

    $leadingBidId = (int) $auction->get('leading_bid_id')->target_id;
    $dateFormatter = \Drupal::service('date.formatter');

    $rows = [];

    foreach ($history as $entry) {
      $bidder = $entry['bidder'];

      if ($entry['is_own_bid']) {
        $bidder .= ' (You)';
      }

      $rows[] = [
        $bidder,
        '$' . number_format($entry['amount'] / 100, 2),
        $dateFormatter->format($entry['created'], 'medium'),
        $entry['bid_id'] === $leadingBidId ? 'Leading' : '',
      ];
    }

    $build['bid_history_heading'] = [
      '#type' => 'html_tag',
      '#tag' => 'h3',
      '#value' => $this->t('Bid history'),
    ];

    $build['bid_history'] = [
      '#type' => 'table',
      '#header' => [
        $this->t('Bidder'),
        $this->t('Amount'),
        $this->t('Placed at'),
        $this->t('Status'),
      ],
      '#rows' => $rows,
      '#empty' => $this->t('No bids have been placed yet.'),
    ];

    $build['bid_history_note'] = [
      '#plain_text' => $this->t('Showing up to 50 recent bids at page load. Refresh to update the history.'),
    ];

    if ($account->isAuthenticated() && $open && (int) $account->id() !== $auction->getSellerId()) {
      if (\Drupal::hasService('marketplace_notifications.messages') && $account->hasPermission('place marketplace bids')) {
        $build['contact'] = Link::createFromRoute($this->t('Contact grower'), 'marketplace_notifications.contact',
          ['auction' => $auction->id()])->toRenderable();
      }
      $build['readiness'] = Link::createFromRoute($this->t('Check bidding requirements'),
        'marketplace_auction.account', [], ['query' => ['auction' => $auction->id()]])->toRenderable();
      $build['readiness']['#weight'] = -1;
    }
    if (\Drupal::hasService('marketplace_notifications.subscriptions') && $this->currentUser()->isAuthenticated()) {
      $links = \Drupal::service('marketplace_notifications.subscriptions')->links('watch', [$auction->id()]);
      if ($links) {
        $build['watch'] = reset($links)->toRenderable() + ['#weight' => -2];
      }
      $build['#cache']['contexts'][] = 'user';
    }
    return $build;
  }

}
