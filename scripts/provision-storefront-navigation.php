<?php

declare(strict_types=1);

/**
 * Provisions the initial marketplace navigation.
 *
 * Run using Drush php:script.
 */

$storage = \Drupal::entityTypeManager()
  ->getStorage('menu_link_content');

$menus = [
  'marketplace-utility' => [
    ['Rooted in Curiosity', 'route:<nolink>', -10],
    ['Sell with us', 'internal:/seller/apply', 0],
  ],
  'shop-categories' => [
    ['Shop all', 'internal:/shop', 0],
    ['Plants', 'internal:/search?keys=plants', 1],
    ['Seeds', 'internal:/search?keys=seeds', 2],
    ['Fruit trees', 'internal:/search?keys=fruit', 3],
    ['Cuttings', 'internal:/search?keys=cuttings', 4],
    ['Pots', 'internal:/search?keys=pots', 5],
    ['Supplies', 'internal:/search?keys=supplies', 6],
  ],
];

foreach ($menus as $menu => $items) {
  foreach ($items as [$title, $uri, $weight]) {
    $existing = $storage->loadByProperties([
      'menu_name' => $menu,
      'title' => $title,
    ]);

    if ($existing) {
      echo "Preserved: {$menu} / {$title}\n";
      continue;
    }

    $storage->create([
      'title' => $title,
      'menu_name' => $menu,
      'link' => ['uri' => $uri],
      'weight' => $weight,
      'enabled' => TRUE,
    ])->save();

    echo "Created: {$menu} / {$title}\n";
  }
}
