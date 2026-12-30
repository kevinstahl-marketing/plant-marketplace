<?php

declare(strict_types=1);

namespace Drupal\marketplace_order\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Database\Query\PagerSelectExtender;
use Drupal\Core\Link;
use Drupal\marketplace_seller\Entity\Seller;

final class ReviewController extends ControllerBase {

  public function queue(): array {
    $query = \Drupal::database()->select('marketplace_review', 'r');
    $query->addExpression("CASE WHEN status IN ('reported', 'pending') THEN 0 ELSE 1 END", 'priority');
    $records = $query->extend(PagerSelectExtender::class)->fields('r')->orderBy('priority')->orderBy('changed', 'DESC')
      ->orderBy('id')->limit(25)->execute();
    $items = [];
    foreach ($records as $row) {
      $items[] = Link::createFromRoute($this->t('Review #@id · @state · @rating/5', [
        '@id' => $row->id, '@state' => $row->status, '@rating' => $row->rating,
      ]), 'marketplace_order.moderate', ['review' => $row->id]);
    }
    return ['#cache' => ['max-age' => 0], 'items' => ['#theme' => 'item_list',
      '#items' => $items, '#empty' => $this->t('No reviews yet.')], 'pager' => ['#type' => 'pager']];
  }

  public static function storefront(Seller $seller): array {
    if (!$seller->isActive() || !$seller->get('user_id')->entity?->isActive()) {
      return [];
    }
    $query = \Drupal::database()->select('marketplace_review', 'r')->condition('profile', $seller->id())
      ->condition('seller', $seller->getUserId())->condition('status', ['published', 'reported'], 'IN');
    $stats = clone $query;
    $stats->addExpression('AVG(rating)', 'average_rating');
    $stats->addExpression('COUNT(*)', 'total');
    $score = $stats->execute()->fetchObject();
    $reviews = $query->extend(PagerSelectExtender::class)->fields('r')->orderBy('id', 'DESC')->limit(10)->execute();
    $items = [];
    foreach ($reviews as $row) {
      $item = [
        'rating' => ['#markup' => t('Verified purchase · @stars/5 · @date', [
          '@stars' => $row->rating, '@date' => \Drupal::service('date.formatter')->format($row->created, 'custom', 'M Y'),
        ])],
        'body' => ['#type' => 'item', '#plain_text' => $row->body],
      ];
      if (!$row->reporter && \Drupal::currentUser()->isAuthenticated() && $row->buyer != \Drupal::currentUser()->id()) {
        $item['report'] = Link::createFromRoute(t('Report review'), 'marketplace_order.report_review', ['review' => $row->id])->toRenderable();
      }
      $items[] = $item;
    }
    return ['#cache' => ['max-age' => 0, 'tags' => ['marketplace_reviews:' . $seller->id()]], 'list' => [
      '#theme' => 'item_list', '#title' => $score->total ? t('Grower rating @score/5 · @count verified', [
        '@score' => number_format((float) $score->average_rating, 1), '@count' => $score->total,
      ]) : t('Grower reviews'), '#items' => $items, '#empty' => t('No published reviews yet.'),
    ], 'pager' => ['#type' => 'pager']];
  }

}
