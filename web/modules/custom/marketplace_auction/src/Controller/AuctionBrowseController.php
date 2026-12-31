<?php

declare(strict_types=1);

namespace Drupal\marketplace_auction\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Database\Query\PagerSelectExtender;
use Drupal\Core\Link;
use Drupal\marketplace_auction\Entity\Auction;
use Drupal\marketplace_seller\Entity\Seller;

final class AuctionBrowseController extends ControllerBase {

  public function listing(\Symfony\Component\HttpFoundation\Request $request): array {
    $params = $request->query;
    $db = \Drupal::database();
    $now = \Drupal::time()->getRequestTime();
    $query = \Drupal::database()->select('marketplace_auction', 'a');
    $query->join('marketplace_seller', 's', 's.id = a.seller_profile_id AND s.user_id = a.seller_id');
    $query->join('users_field_data', 'u', 'u.uid = s.user_id AND u.default_langcode = 1');
    $priceExpression = 'CASE WHEN a.bid_count > 0 THEN a.current_price ELSE a.starting_price END';
    $query->addExpression($priceExpression, 'price_now');
    $query->fields('a', ['id'])
      ->condition('s.status', Seller::STATUS_ACTIVE)->condition('u.status', 1)
      ->condition('a.status', Auction::STATUS_OPEN)
      ->condition('a.starts_at', $now, '<=')->condition('a.ends_at', $now, '>');
    $term = trim(mb_substr($params->get('search', ''), 0, 100));
    if ($term !== '') {
      $match = $query->orConditionGroup();
      foreach (['a.title', 'a.description__value', 's.name', 'a.common_name', 'a.botanical_name', 'a.cultivar', 'a.plant_category', 'a.plant_form'] as $column) {
        $match->condition($column, '%' . $db->escapeLike($term) . '%', 'LIKE');
      }
      $query->condition($match);
    }
    $grower = trim(mb_substr($params->get('grower', ''), 0, 100));
    if ($grower !== '') {
      $query->condition('s.name', '%' . $db->escapeLike($grower) . '%', 'LIKE');
    }
    foreach (['plant_form', 'plant_category'] as $field) {
      if ($params->get($field, '') !== '') {
        $query->condition('a.' . $field, $params->get($field));
      }
    }
    if ($params->get('window') === 'ending') {
      $query->condition('a.ends_at', $now + 3600, '<=');
    }
    elseif ($params->get('window') === 'new') {
      $query->condition('a.starts_at', $now - 86400, '>=');
    }
    if (in_array($params->get('bids'), ['yes', 'no'], TRUE)) {
      $query->condition('a.bid_count', 0, $params->get('bids') === 'yes' ? '>' : '=');
    }
    $filters = $this->formBuilder()->getForm(\Drupal\marketplace_auction\Form\DiscoveryForm::class);
    $bounds = [];
    foreach (['min' => '>=', 'max' => '<='] as $field => $operator) {
      $value = trim($params->get($field, ''));
      if ($value === '') {
        continue;
      }
      if (!preg_match('/^([0-9]{1,8})(?:\.([0-9]{1,2}))?$/D', $value, $parts)) {
        return ['filters' => $filters, 'error' => ['#markup' => $this->t('Use a price in dollars and cents.')]];
      }
      $bounds[$field] = (int) $parts[1] * 100 + (int) str_pad($parts[2] ?? '', 2, '0');
      $query->where("$priceExpression $operator :$field", [':' . $field => $bounds[$field]]);
    }
    if (($bounds['min'] ?? 0) > ($bounds['max'] ?? 2147483647)) {
      return ['filters' => $filters, 'error' => ['#markup' => $this->t('Minimum price must not exceed maximum price.')]];
    }
    [$sort, $direction] = match ($params->get('sort')) {
      'low' => ['price_now', 'ASC'],
      'high' => ['price_now', 'DESC'],
      'new' => ['a.starts_at', 'DESC'],
      'popular' => ['a.bid_count', 'DESC'],
      default => ['a.ends_at', 'ASC'],
    };
    $result = $query->extend(PagerSelectExtender::class)->orderBy($sort, $direction)->orderBy('a.id')
      ->limit(25)->execute()->fetchAllAssoc('id');
    $ids = array_keys($result);

    $rows = [];
    $auctions = $this->entityTypeManager()->getStorage('marketplace_auction')->loadMultiple($ids);
    $sellers = $this->entityTypeManager()->getStorage('marketplace_seller')->loadMultiple(array_map(
      fn ($auction) => $auction->get('seller_profile_id')->target_id, $auctions,
    ));
    $this->entityTypeManager()->getStorage('user')->loadMultiple(array_map(
      fn ($seller) => $seller->getUserId(), $sellers,
    ));
    $controls = \Drupal::hasService('marketplace_notifications.subscriptions') && $this->currentUser()->isAuthenticated()
      ? \Drupal::service('marketplace_notifications.subscriptions')->links('watch', $ids) : NULL;
    $header = [$this->t('Auction'), $this->t('Lot'), $this->t('Current price'), $this->t('Bidding ends')];
    if ($controls !== NULL) {
      $header[] = $this->t('Watchlist');
    }
    foreach ($auctions as $auction) {
      if (!$auction->access('view', $this->currentUser())) {
        continue;
      }
      $hasBids = (int) $auction->get('bid_count')->value > 0;
      $price = (int) $auction->get($hasBids ? 'current_price' : 'starting_price')->value;
      $row = [
        Link::createFromRoute($auction->label(), 'marketplace_auction.detail', ['marketplace_auction' => $auction->id()]),
        ['data' => ['#plain_text' => implode(' · ', array_filter([$auction->get('plant_form')->value, $auction->get('cultivar')->value]))]],
        ['data' => $this->t('USD @price', ['@price' => number_format($price / 100, 2)]), 'data-live-price' => '1'],
        ['data' => \Drupal\marketplace_auction\LiveAuction::build($auction)],
      ];
      if ($controls !== NULL) {
        $row[] = $controls[$auction->id()] ?? '';
      }
      $rows[] = $row;
    }
    return [
      '#cache' => ['max-age' => 0, 'contexts' => ['user', 'user.permissions']],
      '#attached' => ['library' => ['marketplace_auction/presentation']],
      'filters' => $filters,
      'auctions' => [
        '#type' => 'table',
        '#attributes' => ['class' => ['auction-directory']],
        '#header' => $header,
        '#rows' => $rows,
        '#empty' => $this->t('No open auctions match. Try clearing the filters or check back for new listings.'),
      ],
      'pager' => ['#type' => 'pager'],
    ];
  }

}
