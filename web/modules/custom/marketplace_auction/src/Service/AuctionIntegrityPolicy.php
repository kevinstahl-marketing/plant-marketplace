<?php

declare(strict_types=1);

namespace Drupal\marketplace_auction\Service;

use Drupal\marketplace_auction\Entity\Auction;

/**
 * Protects auction terms after bidding begins.
 */
final class AuctionIntegrityPolicy {

  public const PROTECTED_FIELDS = [
    'title',
    'description',
    'images',
    'common_name',
    'botanical_name',
    'cultivar',
    'plant_category',
    'plant_form',
    'propagation',
    'lot_quantity',
    'plant_size',
    'container_size',
    'photo_kind',
    'shipping_notes',
    'seller_id',
    'seller_profile_id',
    'starting_price',
    'bid_increment',
    'bidding_mode',
    'currency',
    'starts_at',
    'original_ends_at',
    'soft_close_window',
    'soft_close_extension',
    'package_weight_g',
    'package_length_mm',
    'package_width_mm',
    'package_height_mm',
    'handling_days',
    'flat_shipping_cents',
    'shipping_destinations', 'excluded_us_regions',

  ];

  /**
   * Rejects changes to committed auction terms.
   */
  public function assertValidUpdate(
    Auction $original,
    Auction $updated,
  ): void {

    $previousStatus = $original->get('status')->value;
    $nextStatus = $updated->get('status')->value;

    $transitions = [
      Auction::STATUS_DRAFT => [
        Auction::STATUS_SCHEDULED,
        Auction::STATUS_OPEN,
        Auction::STATUS_CANCELLED,
      ],
      Auction::STATUS_SCHEDULED => [
        Auction::STATUS_OPEN,
        Auction::STATUS_CLOSED,
        Auction::STATUS_CANCELLED,
      ],
      Auction::STATUS_OPEN => [
        Auction::STATUS_CLOSED,
        Auction::STATUS_CANCELLED,
      ],
      Auction::STATUS_CLOSED => [],
      Auction::STATUS_CANCELLED => [],
    ];

    if ($previousStatus !== $nextStatus) {
      if (!in_array(
        $nextStatus,
        $transitions[$previousStatus] ?? [],
        TRUE
      )) {
        throw new \DomainException(
          'Invalid auction status transition.'
        );
      }

      if (
        $nextStatus === Auction::STATUS_CANCELLED
        && (int) $original->get('bid_count')->value > 0
      ) {
        throw new \DomainException(
          'An auction with bids cannot be cancelled through ordinary management.'
        );
      }
    }

    // Terminal auction records must retain their historical terms.
    if (in_array($previousStatus, [
      Auction::STATUS_CLOSED,
      Auction::STATUS_CANCELLED,
    ], TRUE)) {
      foreach (array_merge(self::PROTECTED_FIELDS, [
        'ends_at',
        'current_price',
        'bid_count',
        'leading_bid_id',
        'extension_count',
      ]) as $field) {
        if (!$original->get($field)->equals($updated->get($field))) {
          throw new \DomainException(
            sprintf('Historical auction field "%s" is locked.', $field)
          );
        }
      }
    }

    // Commercial terms are committed once an auction is live.
    $commercialTermsLocked =
      $previousStatus === Auction::STATUS_OPEN
      || (
        $previousStatus === Auction::STATUS_SCHEDULED
        && (int) $original->get('starts_at')->value
          <= \Drupal::time()->getCurrentTime()
      );

    if ($commercialTermsLocked) {
      $committedFields = [
        'seller_id',
        'seller_profile_id',
        'starting_price',
        'bid_increment',
        'bidding_mode',
        'currency',
        'starts_at',
        'original_ends_at',
        'soft_close_window',
        'soft_close_extension',
        'package_weight_g',
        'package_length_mm',
        'package_width_mm',
        'package_height_mm',
        'handling_days',
        'flat_shipping_cents',
        'shipping_destinations', 'excluded_us_regions',
      ];

      foreach ($committedFields as $field) {
        if (!$original->get($field)->equals($updated->get($field))) {
          throw new \DomainException(
            sprintf('Published auction field "%s" is locked.', $field)
          );
        }
      }

      // Only the bidding engine may extend an auction with bids.
      if (
        (int) $original->get('bid_count')->value === 0
        && (int) $updated->get('bid_count')->value === 0
        && !$original->get('ends_at')->equals($updated->get('ends_at'))
      ) {
        throw new \DomainException(
          'A live auction deadline cannot be changed.'
        );
      }
    }

    if ((int) $original->get('bid_count')->value === 0) {
      return;
    }

    foreach (self::PROTECTED_FIELDS as $field) {
      if (!$original->get($field)->equals($updated->get($field))) {
        throw new \DomainException(
          sprintf(
            'Auction field "%s" cannot change after bidding begins.',
            $field,
          ),
        );
      }
    }

    if (
      (int) $updated->get('ends_at')->value
      < (int) $original->get('ends_at')->value
    ) {
      throw new \DomainException(
        'An auction deadline cannot be shortened after bidding begins.'
      );
    }

    if (
      (int) $updated->get('current_price')->value
      < (int) $original->get('current_price')->value
    ) {
      throw new \DomainException(
        'The current auction price cannot decrease.'
      );
    }

    if (
      (int) $updated->get('bid_count')->value
      < (int) $original->get('bid_count')->value
    ) {
      throw new \DomainException(
        'The auction bid count cannot decrease.'
      );
    }
  }

}
