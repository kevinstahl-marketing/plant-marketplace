<?php

declare(strict_types=1);

namespace Drupal\marketplace_notifications\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Link;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\Url;
use Drupal\marketplace_auction\Entity\Auction;
use Drupal\user\UserDataInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Private watch and follow relationships. Writes always use the session actor.
 */
final class Subscriptions {

  public function __construct(
    private readonly Connection $db,
    private readonly AccountProxyInterface $actor,
    private readonly EntityTypeManagerInterface $entities,
    private readonly TimeInterface $time,
    private readonly UserDataInterface $data,
  ) {}

  public function preferences(int $uid): array {
    $settings = $this->data->get('marketplace_notifications', $uid);
    return [
      'ending' => empty($settings['mute_ending']),
      'grower_open' => empty($settings['mute_grower_open']),
      'email' => !empty($settings['email']),
    ];
  }

  public function setPreferences(array $options): void {
    if (!$this->actor->isAuthenticated()) {
      throw new AccessDeniedHttpException();
    }
    $uid = $this->actor->id();
    foreach (['ending', 'grower_open'] as $key) {
      if (empty($options[$key])) {
        $this->data->set('marketplace_notifications', $uid, 'mute_' . $key, 1);
      }
      else {
        $this->data->delete('marketplace_notifications', $uid, 'mute_' . $key);
      }
    }
    $this->data->set('marketplace_notifications', $uid, 'email', (int) !empty($options['email']));
  }

  public function visible(string $kind, int $target, AccountInterface $account, bool $adding = FALSE): bool {
    if (!$account->isAuthenticated() || $target < 1) {
      return FALSE;
    }
    if ($kind === 'watch') {
      $auction = $this->entities->getStorage('marketplace_auction')->load($target);
      return $auction && $auction->access('view', $account) && $auction->hasEligibleSeller()
        && ($auction->isOpen($this->time->getCurrentTime())
          || (!$adding && $auction->get('status')->value === Auction::STATUS_CLOSED));
    }
    if ($kind !== 'follow') {
      return FALSE;
    }
    $seller = $this->entities->getStorage('marketplace_seller')->load($target);
    return $seller && $seller->isActive() && $seller->getUserId() !== (int) $account->id()
      && $seller->get('user_id')->entity?->isActive()
      && Url::fromRoute('marketplace_seller.storefront', ['marketplace_seller' => $target])->access($account);
  }

  public function change(string $kind, int $target, bool $add): void {
    $uid = (int) $this->actor->id();
    if (!$uid || !$this->entities->getStorage('user')->loadUnchanged($uid)?->isActive()
      || !$this->visible($kind, $target, $this->actor, $add)) {
      throw new AccessDeniedHttpException();
    }
    $key = ['kind' => $kind, 'target' => $target, 'uid' => $uid];
    if ($add) {
      $this->db->merge('marketplace_subscription')
        ->insertFields(['since' => $this->time->getCurrentTime()])->keys($key)->execute();
    }
    else {
      $this->db->delete('marketplace_subscription')->condition('kind', $kind)
        ->condition('target', $target)->condition('uid', $uid)->execute();
    }
  }

  public function links(string $kind, array $ids): array {
    if (!$ids || !$this->actor->isAuthenticated()) {
      return [];
    }
    $saved = $this->db->select('marketplace_subscription', 's')->fields('s', ['target'])
      ->condition('kind', $kind)->condition('uid', $this->actor->id())
      ->condition('target', $ids, 'IN')->execute()->fetchCol();
    $links = [];
    foreach ($ids as $target) {
      $remove = in_array($target, $saved);
      if (!$this->visible($kind, (int) $target, $this->actor, !$remove)) {
        continue;
      }
      $label = $kind === 'watch'
        ? ($remove ? t('Remove from watchlist') : t('Watch auction'))
        : ($remove ? t('Unfollow grower') : t('Follow grower'));
      $links[$target] = Link::createFromRoute($label, 'marketplace_notifications.subscription', [
        'kind' => $kind, 'target' => $target, 'operation' => $remove ? 'remove' : 'add',
      ]);
    }
    return $links;
  }

  /**
   * Scan only subscriptions with a currently open, relevant listing.
   * An ending event survives soft-close extensions under a single event key.
   */
  public function collect(NoticeDelivery $delivery): void {
    $now = $this->time->getCurrentTime();
    $losses = $this->db->select('marketplace_subscription', 'b');
    $losses->join('marketplace_auction_settlement', 'r', 'r.auction_id = b.target AND r.winner_id <> b.uid');
    $losses->leftJoin('marketplace_notice', 'n', "n.kind = 'lost' AND n.uid = b.uid AND n.subject_id = b.target");
    $rows = $losses->fields('b', ['target', 'uid'])->condition('b.kind', 'bidder')
      ->condition('r.outcome', 'sold')->isNull('n.uid')->orderBy('b.target')->orderBy('b.uid')->range(0, 100)->execute();
    foreach ($rows as $row) {
      $delivery->record('lost', (int) $row->target, (int) $row->uid);
    }
    foreach (['watch' => 'ending', 'follow' => 'grower_open'] as $kind => $event) {
      $q = $this->db->select('marketplace_subscription', 's');
      $q->join('marketplace_auction', 'a', $kind === 'watch' ? 'a.id = s.target' : 'a.seller_profile_id = s.target');
      $q->join('marketplace_seller', 'g', 'g.id = a.seller_profile_id AND g.user_id = a.seller_id');
      $q->leftJoin('users_data', 'mute', 'mute.uid = s.uid AND mute.module = :module AND mute.name = :setting',
        [':module' => 'marketplace_notifications', ':setting' => 'mute_' . $event]);
      $q->isNull('mute.uid');
      $q->condition('g.status', 'active')->condition('a.status', Auction::STATUS_OPEN)
        ->condition('a.starts_at', $now, '<=')->condition('a.ends_at', $now, '>')->condition('s.kind', $kind === 'watch' ? ['watch', 'bidder'] : ['follow'], 'IN');
      $join = 'n.uid = s.uid AND n.subject_id = s.target AND n.kind = :event';
      if ($kind === 'watch') {
        $q->condition('a.ends_at', $now + 3600, '<=')->fields('a', ['ends_at'])->orderBy('a.ends_at');
      }
      else {
        $q->where('a.starts_at >= s.since')->condition('a.starts_at', $now - 86400, '>');
        $join .= ' AND n.created >= :cutoff';
      }
      $q->leftJoin('marketplace_notice', 'n', $join, [':event' => $event] + ($kind === 'watch' ? [] : [':cutoff' => $now - 86400]));
      $rows = $q->isNull('n.uid')->fields('s', ['target', 'uid'])->distinct()
        ->orderBy('s.target')->orderBy('s.uid')->range(0, 100)->execute();
      foreach ($rows as $row) {
        $delivery->record($event, (int) $row->target, (int) $row->uid, $kind === 'watch' ? 0 : intdiv($now, 86400));
      }
    }
  }

  public function destination(string $event, int $target, AccountInterface $account): ?Url {
    $kind = $event === 'ending' ? 'watch' : 'follow';
    if (!$this->preferences((int) $account->id())[$event] || !$this->visible($kind, $target, $account, TRUE)) {
      return NULL;
    }
    $since = $this->db->select('marketplace_subscription', 's')->fields('s', ['since'])
      ->condition('kind', $kind === 'watch' ? ['watch', 'bidder'] : ['follow'], 'IN')->condition('target', $target)->condition('uid', $account->id())->execute()->fetchField();
    if ($since === FALSE) {
      return NULL;
    }
    $now = $this->time->getCurrentTime();
    if ($kind === 'watch') {
      $auction = $this->entities->getStorage('marketplace_auction')->loadUnchanged($target);
      return $auction && $auction->isOpen($now) && $auction->hasEligibleSeller() && $auction->get('ends_at')->value <= $now + 3600
        ? Url::fromRoute('marketplace_auction.detail', ['marketplace_auction' => $target]) : NULL;
    }
    $active = $this->db->select('marketplace_auction', 'a')->fields('a', ['id'])
      ->condition('seller_profile_id', $target)->condition('status', Auction::STATUS_OPEN)
      ->condition('starts_at', max((int) $since, $now - 86400), '>=')->condition('starts_at', $now, '<=')
      ->condition('ends_at', $now, '>')->range(0, 1)->execute()->fetchField();
    return $active ? Url::fromRoute('marketplace_seller.storefront', ['marketplace_seller' => $target]) : NULL;
  }

}
