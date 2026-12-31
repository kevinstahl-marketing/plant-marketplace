<?php

declare(strict_types=1);

namespace Drupal\marketplace_auction;

use Drupal\marketplace_auction\Entity\Auction;

/**
 * Optional seller-provided listing details. No classification is inferred.
 */
final class PlantDetails {

  public const FIELDS = [
    'common_name' => 'Common name',
    'botanical_name' => 'Botanical name',
    'cultivar' => 'Cultivar or variety',
    'plant_category' => 'Plant category',
    'plant_form' => 'Plant form',
    'propagation' => 'Propagation',
    'lot_quantity' => 'Quantity included',
    'plant_size' => 'Approximate size',
    'container_size' => 'Container size',
    'photo_kind' => 'Photographs',
    'shipping_notes' => 'Packing and shipping notes',
  ];

  public const CHOICES = [
    'plant_category' => ['Fruit trees', 'Tropicals', 'Houseplants', 'Flowering plants', 'Succulents and cacti', 'Other plants'],
    'plant_form' => ['Established plant', 'Rooted cutting', 'Unrooted cutting', 'Scionwood', 'Seedling', 'Seeds', 'Bulb', 'Corm', 'Rhizome', 'Grafted tree', 'Bare-root plant'],
    'propagation' => ['Grafted', 'Seed-grown', 'Cutting', 'Division', 'Tissue culture'],
    'photo_kind' => ['Exact plant pictured', 'Representative photograph'],
  ];

  public static function form(?Auction $auction = NULL): array {
    $form = [
      '#type' => 'details', '#title' => t('Plant and lot details (optional)'), '#tree' => TRUE,
      '#description' => t('Leave unknown details blank. Include units with sizes. Shipping notes do not change the eligible destinations or price.'),
    ];
    foreach (self::FIELDS as $field => $label) {
      $form[$field] = [
        '#title' => $label,
        '#default_value' => $auction?->get($field)->value ?? '',
      ];
      if (isset(self::CHOICES[$field])) {
        $form[$field] += ['#type' => 'select', '#empty_option' => t('Not specified'),
          '#options' => array_combine(self::CHOICES[$field], self::CHOICES[$field])];
      }
      elseif ($field === 'lot_quantity') {
        $form[$field] += ['#type' => 'number', '#min' => 1, '#max' => 1000000];
      }
      else {
        $form[$field] += ['#type' => 'textfield', '#maxlength' => 160];
      }
    }
    return $form;
  }

  public static function values(array $input): array {
    $values = [];
    foreach (self::FIELDS as $field => $label) {
      $value = trim((string) ($input[$field] ?? ''));
      if ($value !== '' && (mb_strlen($value) > 160
        || (isset(self::CHOICES[$field]) && !in_array($value, self::CHOICES[$field], TRUE))
        || ($field === 'lot_quantity' && (!ctype_digit($value) || (int) $value < 1 || (int) $value > 1000000)))) {
        throw new \DomainException('Invalid ' . $label);
      }
      $values[$field] = $value === '' ? NULL : $value;
    }
    return $values;
  }

}
