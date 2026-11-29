<?php

declare(strict_types=1);

namespace Drupal\marketplace_seller_dashboard\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Link;
use Drupal\Core\Url;
use Drupal\marketplace_auction\Entity\Auction;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Provides seller-facing auction management.
 */
final class AuctionManagementController extends ControllerBase {

  /**
   * Lists auctions belonging to the current seller.
   */
  public function listing(): array {
    $account = $this->currentUser();

    $seller = \Drupal::service('marketplace_seller.manager')
      ->getActiveSellerForUser((int) $account->id());

    if (!$seller) {
      throw new AccessDeniedHttpException();
    }

    $storage = $this->entityTypeManager()
      ->getStorage('marketplace_auction');

    $statuses = [
      Auction::STATUS_DRAFT => $this->t('Draft'),
      Auction::STATUS_SCHEDULED => $this->t('Scheduled'),
      Auction::STATUS_OPEN => $this->t('Active'),
      Auction::STATUS_CLOSED => $this->t('Ended'),
      Auction::STATUS_CANCELLED => $this->t('Cancelled'),
    ];

    $request = \Drupal::request();
    $filter = $request->query->getString('status', 'all');

    if ($filter !== 'all' && !isset($statuses[$filter])) {
      $filter = 'all';
    }

    $search = trim($request->query->getString('q', ''));
    $search = mb_substr($search, 0, 100);

    $sortOptions = [
      'newest' => ['created', 'DESC', $this->t('Newest first')],
      'oldest' => ['created', 'ASC', $this->t('Oldest first')],
      'ending' => ['ends_at', 'ASC', $this->t('Ending earliest')],
      'bids' => ['bid_count', 'DESC', $this->t('Most bids')],
      'price_asc' => ['starting_price', 'ASC', $this->t('Starting price: low to high')],
      'price_desc' => ['starting_price', 'DESC', $this->t('Starting price: high to low')],
    ];

    $sort = $request->query->getString('sort', 'newest');

    if (!isset($sortOptions[$sort])) {
      $sort = 'newest';
    }

    $pageSize = $request->query->getInt('limit', 25);

    if (!in_array($pageSize, [10, 25, 50], TRUE)) {
      $pageSize = 25;
    }

    $query = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('seller_id', (int) $account->id())
      ->condition('seller_profile_id', $seller->id());

    if ($filter !== 'all') {
      $query->condition('status', $filter);
    }

    if ($search !== '') {
      $query->condition('title', $search, 'CONTAINS');
    }

    $query
      ->sort($sortOptions[$sort][0], $sortOptions[$sort][1])
      ->sort('id', 'DESC');

    $ids = $query->pager($pageSize)->execute();

    $auctions = $storage->loadMultiple($ids);
    $formatter = \Drupal::service('date.formatter');
    $now = \Drupal::time()->getCurrentTime();

    $build = [
      '#attached' => [
        'library' => ['marketplace/seller-dashboard'],
      ],
      '#cache' => [
        'max-age' => 0,
        'contexts' => [
          'user',
          'user.permissions',
          'url.query_args',
        ],
      ],
    ];

    $build['actions'] = [
      '#type' => 'container',
      '#attributes' => [
        'class' => ['auction-management__actions'],
      ],
      'dashboard' => [
        '#type' => 'link',
        '#title' => $this->t('Seller dashboard'),
        '#url' => Url::fromRoute(
          'marketplace_seller_dashboard.overview'
        ),
      ],
      'create' => [
        '#type' => 'link',
        '#title' => $this->t('Create auction'),
        '#url' => Url::fromRoute(
          'marketplace_auction.create'
        ),
        '#attributes' => [
          'class' => ['ui-button'],
        ],
      ],
    ];

    $links = [];

    foreach (['all' => $this->t('All')] + $statuses as $key => $label) {
      $links[$key] = [
        'title' => $label,
        'url' => Url::fromRoute(
          'marketplace_seller_dashboard.auctions',
          [],
          ['query' => [
            'status' => $key,
            'q' => $search,
            'sort' => $sort,
            'limit' => $pageSize,
          ]]
        ),
        'attributes' => $filter === $key
          ? ['aria-current' => 'page']
          : [],
      ];
    }

    $build['filters'] = [
      '#theme' => 'links',
      '#links' => $links,
      '#attributes' => [
        'class' => ['auction-management__filters'],
      ],
    ];

    $build['controls'] = [
      '#type' => 'html_tag',
      '#tag' => 'form',
      '#attributes' => [
        'method' => 'get',
        'action' => Url::fromRoute(
          'marketplace_seller_dashboard.auctions'
        )->toString(),
        'class' => ['auction-management__controls'],
        'role' => 'search',
      ],
      'status' => [
        '#type' => 'html_tag',
        '#tag' => 'input',
        '#attributes' => [
          'type' => 'hidden',
          'name' => 'status',
          'value' => $filter,
        ],
      ],
      'search' => [
        '#type' => 'container',
        'label' => [
          '#type' => 'html_tag',
          '#tag' => 'label',
          '#value' => $this->t('Search auctions'),
          '#attributes' => ['for' => 'auction-search'],
        ],
        'input' => [
          '#type' => 'html_tag',
          '#tag' => 'input',
          '#attributes' => [
            'type' => 'search',
            'class' => ['form-search'],
            'name' => 'q',
            'id' => 'auction-search',
            'value' => $search,
            'maxlength' => 100,
            'placeholder' => $this->t('Auction title'),
          ],
        ],
      ],
    ];

    foreach ([
      'sort' => [
        'label' => $this->t('Sort by'),
        'value' => $sort,
        'options' => array_map(
          static fn(array $option) => $option[2],
          $sortOptions,
        ),
      ],
      'limit' => [
        'label' => $this->t('Results per page'),
        'value' => $pageSize,
        'options' => [10 => '10', 25 => '25', 50 => '50'],
      ],
    ] as $name => $control) {
      $element = [
        '#type' => 'container',
        'label' => [
          '#type' => 'html_tag',
          '#tag' => 'label',
          '#value' => $control['label'],
          '#attributes' => ['for' => 'auction-' . $name],
        ],
        'select' => [
          '#type' => 'html_tag',
          '#tag' => 'select',
          '#attributes' => [
            'name' => $name,
            'class' => ['form-select'],
            'id' => 'auction-' . $name,
          ],
        ],
      ];

      foreach ($control['options'] as $value => $label) {
        $attributes = ['value' => $value];

        if ((string) $value === (string) $control['value']) {
          $attributes['selected'] = 'selected';
        }

        $element['select']['option_' . $value] = [
          '#type' => 'html_tag',
          '#tag' => 'option',
          '#value' => $label,
          '#attributes' => $attributes,
        ];
      }

      $build['controls'][$name] = $element;
    }

    $build['controls']['apply'] = [
      '#type' => 'html_tag',
      '#tag' => 'button',
      '#value' => $this->t('Apply'),
      '#attributes' => [
        'type' => 'submit',
        'class' => ['ui-button'],
      ],
    ];

    $build['controls']['reset'] = [
      '#type' => 'link',
      '#title' => $this->t('Reset'),
      '#url' => Url::fromRoute(
        'marketplace_seller_dashboard.auctions'
      ),
    ];

    $rows = [];

    foreach ($auctions as $auction) {
      if (!$auction instanceof Auction
        || !$auction->access('manage', $account)) {
        continue;
      }

      $status = $auction->get('status')->value;
      $statusLabel = $statuses[$status] ?? $status;

      $count = (int) $auction->get('bid_count')->value;

      $price = $count > 0
        ? (int) $auction->get('current_price')->value
        : (int) $auction->get('starting_price')->value;

      if ($status === Auction::STATUS_OPEN
        && (int) $auction->get('ends_at')->value <= $now) {
        $statusLabel = $this->t('Awaiting closure');
      }

      $parameters = [
        'marketplace_auction' => $auction->id(),
      ];

      $rows[] = [
        ['data' => ['#plain_text' => $auction->label()]],
        $statusLabel,
        $count,
        $auction->get('currency')->value
          . ' ' . number_format($price / 100, 2),
        $formatter->format(
          (int) $auction->get('ends_at')->value,
          'medium'
        ),
        [
          'data' => Link::fromTextAndUrl(
            $this->t('Manage'),
            Url::fromRoute(
              'marketplace_seller_dashboard.auction_manage',
              $parameters
            )
          )->toRenderable(),
        ],
      ];
    }

    $build['auctions'] = [
      '#type' => 'table',
      '#header' => [
        $this->t('Auction'),
        $this->t('Status'),
        $this->t('Bids'),
        $this->t('Price'),
        $this->t('Ends'),
        $this->t('Actions'),
      ],
      '#rows' => $rows,
      '#empty' => $this->t('No auctions found.'),
      '#attributes' => [
        'class' => ['auction-management__table'],
      ],
    ];

    $build['pager'] = ['#type' => 'pager'];

    return $build;
  }

  /**
   * Displays an individual auction management page.
   */
  public function manage(Auction $marketplace_auction): array {
    $auction = $marketplace_auction;

    $status = $auction->get('status')->value;
    $now = \Drupal::time()->getCurrentTime();

    $commercialTermsLocked =
      $status === Auction::STATUS_OPEN
      || (
        $status === Auction::STATUS_SCHEDULED
        && (int) $auction->get('starts_at')->value <= $now
      );

    $terminal = in_array($status, [
      Auction::STATUS_CLOSED,
      Auction::STATUS_CANCELLED,
    ], TRUE);

    $count = (int) $auction->get('bid_count')->value;

    $price = $count > 0
      ? (int) $auction->get('current_price')->value
      : (int) $auction->get('starting_price')->value;

    $formatter = \Drupal::service('date.formatter');

    $build = [
      '#attached' => [
        'library' => ['marketplace/seller-dashboard'],
      ],
      '#cache' => ['max-age' => 0],
    ];

    $build['back'] = [
      '#type' => 'link',
      '#title' => $this->t('Back to your auctions'),
      '#url' => Url::fromRoute(
        'marketplace_seller_dashboard.auctions'
      ),
    ];

    $build['heading'] = [
      '#type' => 'html_tag',
      '#tag' => 'h2',
      '#value' => \Drupal\Component\Utility\Html::escape(
        $auction->label()
      ),
    ];

    $build['summary'] = [
      '#type' => 'table',
      '#header' => [
        $this->t('Property'),
        $this->t('Value'),
      ],
      '#rows' => [
        [$this->t('Auction ID'), $auction->id()],
        [$this->t('Status'), $auction->get('status')->value],
        [$this->t('Bidding mode'), $auction->get('bidding_mode')->value],
        [$this->t('Total bids'), $count],
        [
          $this->t('Price'),
          $auction->get('currency')->value
            . ' ' . number_format($price / 100, 2),
        ],
        [
          $this->t('Starts'),
          $formatter->format(
            (int) $auction->get('starts_at')->value,
            'medium'
          ),
        ],
        [
          $this->t('Ends'),
          $formatter->format(
            (int) $auction->get('ends_at')->value,
            'medium'
          ),
        ],
        [
          $this->t('Auction terms'),
          $terminal || $count > 0
            ? $this->t('All listing terms locked')
            : ($commercialTermsLocked
              ? $this->t('Commercial terms locked')
              : $this->t('Editable')),
        ],
      ],
    ];

    $build['operations'] = [
      '#type' => 'container',
      '#attributes' => [
        'class' => ['auction-management__actions'],
      ],
    ];

    if (
      $count === 0
      && in_array($status, [
        Auction::STATUS_DRAFT,
        Auction::STATUS_SCHEDULED,
        Auction::STATUS_OPEN,
      ], TRUE)
      && (
        $status === Auction::STATUS_DRAFT
        || (int) $auction->get('ends_at')->value > $now
      )
    ) {
      $build['operations']['edit'] = [
        '#type' => 'link',
        '#title' => $commercialTermsLocked
          ? $this->t('Edit listing information')
          : $this->t('Edit listing'),
        '#url' => Url::fromRoute(
          'marketplace_auction.edit',
          ['marketplace_auction' => $auction->id()],
        ),
        '#attributes' => ['class' => ['ui-button']],
      ];
    }

    if ($status === Auction::STATUS_DRAFT) {
      $build['operations']['publish'] = [
        '#type' => 'link',
        '#title' => $this->t('Publish or schedule'),
        '#url' => Url::fromRoute(
          'marketplace_auction.publish',
          ['marketplace_auction' => $auction->id()],
        ),
        '#attributes' => ['class' => ['ui-button']],
      ];
    }

    if (
      $count === 0
      && in_array($status, [
        Auction::STATUS_DRAFT,
        Auction::STATUS_SCHEDULED,
        Auction::STATUS_OPEN,
      ], TRUE)
      && (
        $status === Auction::STATUS_DRAFT
        || (int) $auction->get('ends_at')->value > $now
      )
    ) {
      $build['operations']['cancel'] = [
        '#type' => 'link',
        '#title' => $this->t('Cancel auction'),
        '#url' => Url::fromRoute(
          'marketplace_auction.cancel',
          ['marketplace_auction' => $auction->id()],
        ),
      ];
    }

    $build['preview'] = [
      '#type' => 'link',
      '#title' => $this->t('View auction listing'),
      '#url' => Url::fromRoute(
        'marketplace_auction.detail',
        ['marketplace_auction' => $auction->id()]
      ),
    ];

    return $build;
  }

}
