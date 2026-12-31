<?php

declare(strict_types=1);

namespace Drupal\marketplace_notifications\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Mail\MailManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\State\StateInterface;
use Drupal\Core\Url;
use Drupal\marketplace_auction\Entity\Auction;
use Drupal\marketplace_auction\Entity\AuctionSettlement;
use Drupal\marketplace_order\Service\FulfillmentGuard;
use Drupal\marketplace_order\Service\SellerSales;
use Drupal\marketplace_seller\Entity\Seller;
use Psr\Log\LoggerInterface;

/**
 * Persists account events and hands them to Drupal mail outside sale requests.
 */
final class NoticeDelivery {

  public function __construct(
    private readonly Connection $db,
    private readonly EntityTypeManagerInterface $entities,
    private readonly ConfigFactoryInterface $config,
    private readonly MailManagerInterface $mail,
    private readonly TimeInterface $time,
    private readonly StateInterface $state,
    private readonly SellerSales $sales,
    private readonly LoggerInterface $logger,
  ) {}

  /**
   * Replays of an event preserve its original recipient and delivery state.
   */
  public function record(string $kind, int $subject, int $uid, int $sequence = 0): void {
    $this->db->merge('marketplace_notice')
      ->insertFields([
        'kind' => $kind,
        'subject_id' => $subject,
        'uid' => $uid,
        'status' => 'pending',
        'created' => $this->time->getCurrentTime(),
        'priority' => in_array($kind, ['outbid', 'outbid_at_entry', 'ending', 'review_ready'], TRUE) ? 1 : 0,
        'available' => $this->time->getCurrentTime(),
      ])->key('event_key', implode('.', [$kind, $subject, $uid, $sequence]))->execute();
  }

  /**
   * Discovers durable sale events independently of the payment transaction.
   */
  public function collectSales(): void {
    $first = $this->state->get('marketplace_notifications.first_settlement');
    if ($first === NULL) {
      return;
    }
    $cursor = $this->state->get('marketplace_notifications.cursor', 0);
    $query = $this->db->select('marketplace_order_settlement', 'm');
    $query->join('marketplace_auction_settlement', 's', 's.id = m.settlement_id');
    $query->join('commerce_order', 'o', 'o.order_id = m.order_id AND o.uid = s.winner_id');
    $query->join('marketplace_seller', 'g', 'g.id = s.seller_profile_id');
    $rows = $query->fields('m', ['order_id', 'settlement_id'])
      ->fields('s', ['winner_id'])->fields('g', ['user_id'])
      ->condition('m.settlement_id', $first, '>=')
      ->condition('m.settlement_id', $cursor, '>')
      ->condition('s.outcome', AuctionSettlement::OUTCOME_SOLD)
      ->condition('o.type', 'auction_order')->condition('o.state', 'canceled', '<>')
      ->orderBy('m.settlement_id')->range(0, 25)->execute()->fetchAll();
    foreach ($rows as $row) {
      $cursor = (int) $row->settlement_id;
      $id = (int) $row->order_id;
      try {
        $this->record('won', $id, (int) $row->winner_id);
        $this->record('sold', $id, (int) $row->user_id);
        $order = $this->entities->getStorage('commerce_order')->load($id);
        if (!$order || (int) $order->getCustomerId() !== (int) $row->winner_id) {
          continue;
        }
        $action = $this->paymentAction($id);
        if ($action && $order->getState()->getId() === 'draft' && !$order->isPaid()) {
          $this->record($action, $id, (int) $row->winner_id);
          $this->remind('payment_reminder', $action, $id, (int) $row->winner_id);
        }
        if (in_array($order->getState()->getId(), ['fulfillment', 'completed'], TRUE) && FulfillmentGuard::paid($order)) {
          $this->record('paid', $id, (int) $row->winner_id);
        }
        if ($order->getState()->getId() === 'fulfillment' && FulfillmentGuard::paid($order)) {
          $this->record('fulfill', $id, (int) $row->user_id);
          $this->remind('shipment_reminder', 'fulfill', $id, (int) $row->user_id);
        }
        if ($order && $this->shipped($order)) {
          $this->record('shipped', $id, (int) $row->winner_id);
        }
      }
      catch (\Exception $exception) {
        $this->logger->error('Notice collection failed for order @order (@type).', [
          '@order' => $id, '@type' => get_class($exception),
        ]);
      }
    }
    $this->state->set('marketplace_notifications.cursor', count($rows) === 25 ? $cursor : 0);
  }

  private function reminderDue(string $kind, string $initial, int $id, int $uid): bool {
    $hours = (int) $this->config->get('marketplace_notifications.settings')->get($kind . '_hours');
    if ($hours < 1) {
      return FALSE;
    }
    return (bool) $this->db->select('marketplace_notice', 'n')->fields('n', ['created'])
      ->condition('event_key', implode('.', [$initial, $id, $uid, 0]))
      ->condition('created', 0, '>')->condition('created', $this->time->getCurrentTime() - 3600 * $hours, '<=')
      ->execute()->fetchField();
  }

  private function remind(string $kind, string $initial, int $id, int $uid): void {
    if ($this->reminderDue($kind, $initial, $id, $uid)) {
      $this->record($kind, $id, $uid);
    }
  }

  private function paymentAction(int $id): ?string {
    if (!\Drupal::moduleHandler()->moduleExists('marketplace_autopay')) {
      return NULL;
    }
    $reason = $this->db->select('marketplace_autopay_review', 'r')->fields('r', ['reason'])
      ->condition('order_id', $id)->condition('status', 'manual')->execute()->fetchField();
    return match ($reason) {
      'authentication_required' => 'authenticate',
      'declined', 'review_required', 'disabled', 'canceled' => 'payment_required',
      default => NULL,
    };
  }

  /**
   * Claims each message before delivery, retaining ambiguous sends for review.
   */
  public function dispatch(): void {
    if ($this->db->inTransaction() || $this->config->get('marketplace_notifications.settings')->get('delivery_enabled') !== TRUE) {
      return;
    }
    $now = $this->time->getCurrentTime();
    $query = $this->db->select('marketplace_notice', 'n');
    // Resolve deadlines at dispatch time so extensions change the ordering.
    $query->leftJoin('marketplace_auction', 'a', "a.id = n.subject_id AND n.kind IN ('ending', 'outbid', 'outbid_at_entry')");
    $query->addExpression('CASE WHEN a.ends_at > :now THEN a.ends_at ELSE 2147483647 END', 'deadline', [':now' => $now]);
    $rows = $query->fields('n')->condition('n.status', 'pending')->condition('n.available', $now, '<=')
      ->orderBy('n.priority', 'DESC')->orderBy('deadline')->orderBy('n.available')
      ->orderBy('n.event_key')->range(0, 50)->execute()->fetchAll();
    foreach ($rows as $notice) {
      $claim = $this->db->update('marketplace_notice')->fields(['status' => 'sending', 'available' => $now])
        ->expression('attempts', 'attempts + 1')->condition('event_key', $notice->event_key)
        ->condition('attempts', $notice->attempts)->condition('available', $now, '<=')->condition('status', 'pending')->execute();
      if (!$claim) {
        continue;
      }
      $available = $now;
      try {
        $status = $this->deliver($notice);
        if ($status === 'pending') {
          $status = $notice->attempts >= 4 ? 'failed' : 'pending';
          $available += 300;
        }
      }
      catch (\Throwable $e) {
        // The transport might have accepted the message before throwing.
        $status = 'review';
      }
      if (in_array($status, ['failed', 'review'], TRUE)) {
        $this->logger->error('Inspect notification @event with status @status.', [
          '@event' => $notice->event_key, '@status' => $status,
        ]);
      }
      $this->db->update('marketplace_notice')->fields(['status' => $status, 'available' => $available])
        ->condition('event_key', $notice->event_key)->condition('status', 'sending')->execute();
    }
  }

  /**
   * Resolves the current recipient and authorizes the link before transport.
   */
  private function deliver(object $notice): string {
    $account = $this->entities->getStorage('user')->loadUnchanged($notice->uid);
    if (!$account || !$account->isAuthenticated() || !$account->isActive() || !$account->getEmail()) {
      return 'skipped';
    }
    if (in_array($notice->kind, ['ending', 'grower_open'], TRUE)
      && !\Drupal::service('marketplace_notifications.subscriptions')->preferences((int) $account->id())['email']) {
      return 'skipped';
    }
    if ($notice->kind === 'message') {
      $message = (int) substr(strrchr($notice->event_key, '.'), 1);
      if (!$this->db->select('marketplace_message', 'm')->fields('m', ['id'])
        ->condition('id', $message)->condition('recipient', $notice->uid)
        ->condition('thread', $notice->subject_id)->condition('seen', 0)->execute()->fetchField()) {
        return 'skipped';
      }
    }
    $link = $this->link($notice->kind, (int) $notice->subject_id, $account);
    if (!$link || !$link->access($account)) {
      return 'skipped';
    }
    $template = $this->config->get('marketplace_notifications.settings')->get('templates.' . $notice->kind);
    if (empty($template['subject']) || empty($template['body'])) {
      return 'failed';
    }
    $result = $this->mail->mail('marketplace_notifications', $notice->kind, $account->getEmail(),
      $account->getPreferredLangcode(), [
        'subject' => $template['subject'],
        'body' => $template['body'],
        'link' => $link->setAbsolute()->toString(),
      ]);
    return match ($result['result'] ?? NULL) {
      TRUE => 'sent',
      FALSE => 'pending',
      default => 'review',
    };
  }

  public function unread(): int {
    return (int) $this->db->select('marketplace_notice', 'n')
      ->condition('uid', \Drupal::currentUser()->id())->condition('read_at', 0)
      ->condition('created', 0, '>')->countQuery()->execute()->fetchField();
  }

  public function destination(object $notice): ?Url {
    $account = \Drupal::currentUser();
    if (!$account->isAuthenticated() || (int) $notice->uid !== (int) $account->id()) {
      return NULL;
    }
    $url = $this->link($notice->kind, (int) $notice->subject_id, $account);
    return $url && $url->access($account) ? $url : NULL;
  }

  private function link(string $kind, int $id, AccountInterface $account): ?Url {
    $uid = (int) $account->id();
    if ($kind === 'message') {
      $row = $this->db->select('marketplace_thread', 't')->fields('t')
        ->condition('id', $id)->condition('blocked', 0)->execute()->fetchObject();
      if (!$row || !in_array($uid, [(int) $row->buyer, (int) $row->seller], TRUE)) {
        return NULL;
      }
      $listing = $this->entities->getStorage('marketplace_auction')->loadUnchanged($row->auction);
      return $listing && $listing->hasEligibleSeller() && $listing->getSellerId() === (int) $row->seller
        && (int) $listing->getSellerProfile()->id() === (int) $row->profile
        && $this->entities->getStorage('user')->loadUnchanged($row->buyer)?->isActive()
        ? Url::fromRoute('marketplace_notifications.thread', ['thread' => $id]) : NULL;
    }
    if (in_array($kind, ['ending', 'grower_open'], TRUE)) {
      return \Drupal::service('marketplace_notifications.subscriptions')->destination($kind, $id, $account);
    }
    if (in_array($kind, ['applied', 'approved', 'rejected'], TRUE)) {
      $seller = $this->entities->getStorage('marketplace_seller')->load($id);
      $required = match ($kind) {
        'applied' => Seller::STATUS_PENDING,
        'approved' => Seller::STATUS_ACTIVE,
        'rejected' => Seller::STATUS_REJECTED,
      };
      if (!$seller || $seller->getUserId() !== $uid || $seller->get('status')->value !== $required) {
        return NULL;
      }
      if ($kind === 'applied') {
        return Url::fromRoute('marketplace_seller.apply');
      }
      return $kind === 'approved' ? Url::fromRoute('marketplace_seller.profile')
        : Url::fromRoute('entity.user.canonical', ['user' => $uid]);
    }
    if (in_array($kind, ['lost', 'unsold', 'cancelled'], TRUE)) {
      $auction = $this->entities->getStorage('marketplace_auction')->loadUnchanged($id);
      if (!$auction || !$auction->access('view', $account)) {
        return NULL;
      }
      if ($kind === 'lost') {
        $q = $this->db->select('marketplace_subscription', 'b');
        $q->join('marketplace_auction_settlement', 'r', 'r.auction_id = b.target AND r.winner_id <> b.uid');
        return $q->fields('b', ['target'])->condition('b.target', $id)->condition('b.uid', $uid)
          ->condition('b.kind', 'bidder')->condition('r.outcome', AuctionSettlement::OUTCOME_SOLD)->execute()->fetchField()
          ? Url::fromRoute('marketplace_auction.my_bids') : NULL;
      }
      if ($auction->getSellerId() !== $uid || !$auction->access('manage', $account)) {
        return NULL;
      }
      $valid = $kind === 'cancelled' ? $auction->get('status')->value === Auction::STATUS_CANCELLED
        : $this->db->select('marketplace_auction_settlement', 's')->fields('s', ['id'])
          ->condition('auction_id', $id)->condition('outcome', AuctionSettlement::OUTCOME_UNSOLD)->execute()->fetchField();
      return $valid ? Url::fromRoute('marketplace_auction.detail', ['marketplace_auction' => $id]) : NULL;
    }
    if (in_array($kind, ['scheduled', 'published', 'outbid', 'outbid_at_entry', 'bid_accepted'], TRUE)) {
      $auction = $this->entities->getStorage('marketplace_auction')->load($id);
      if (!$auction) {
        return NULL;
      }
      if (in_array($kind, ['bid_accepted', 'outbid', 'outbid_at_entry'], TRUE)) {
        $bid = $this->db->select('marketplace_bid', 'b')->fields('b', ['id'])
          ->condition('auction_id', $id)->condition('bidder_id', $uid)->range(0, 1)->execute()->fetchField();
        if (!$bid && !\Drupal::service('marketplace_auction.proxy_bid_repository')->getOffer($id, $uid)) {
          return NULL;
        }
        if ($kind === 'bid_accepted') {
          return Url::fromRoute('marketplace_auction.my_bids');
        }
        $leader = $auction->get('leading_bid_id')->entity;
        if (!$leader || (int) $leader->get('bidder_id')->target_id === $uid || !$auction->isOpen($this->time->getCurrentTime())) {
          return NULL;
        }
      }
      else {
        $required = $kind === 'scheduled' ? Auction::STATUS_SCHEDULED : Auction::STATUS_OPEN;
        if ($auction->getSellerId() !== $uid || $auction->get('status')->value !== $required) {
          return NULL;
        }
      }
      return Url::fromRoute('marketplace_auction.detail', ['marketplace_auction' => $id]);
    }
    $order = $this->entities->getStorage('commerce_order')->load($id);
    if (!$order || $order->bundle() !== 'auction_order' || $order->getState()->getId() === 'canceled') {
      return NULL;
    }
    if ($kind === 'shipment_reminder') {
      if (!$this->reminderDue($kind, 'fulfill', $id, $uid)) {
        return NULL;
      }
      $kind = 'fulfill';
    }
    if ($kind === 'payment_reminder') {
      $action = $this->paymentAction($id);
      if (!$action || !$this->reminderDue($kind, $action, $id, $uid)) {
        return NULL;
      }
      $kind = $action;
    }
    if (in_array($kind, ['sold', 'fulfill'], TRUE)) {
      if (!$this->sales->owns($account, $id) || ($kind === 'fulfill' &&
        ($order->getState()->getId() !== 'fulfillment' || !FulfillmentGuard::paid($order)))) {
        return NULL;
      }
      return Url::fromRoute('marketplace_order.sale', ['sale' => $id]);
    }
    if ($kind === 'review_ready') {
      if ($order->getState()->getId() !== 'draft' || $order->isPaid()
        || !\Drupal::moduleHandler()->moduleExists('marketplace_autopay')
        || !$this->db->select('marketplace_autopay_review', 'r')->fields('r', ['order_id'])
          ->condition('order_id', $id)->condition('status', 'review')
          ->condition('review_until', $this->time->getCurrentTime(), '>')->execute()->fetchField()) {
        return NULL;
      }
    }
    if (in_array($kind, ['authenticate', 'payment_required'], TRUE)
      && ($order->getState()->getId() !== 'draft' || $order->isPaid() || $this->paymentAction($id) !== $kind)) {
      return NULL;
    }
    if ($kind === 'paid' && (!in_array($order->getState()->getId(), ['fulfillment', 'completed'], TRUE)
      || !FulfillmentGuard::paid($order))) {
      return NULL;
    }
    if ((int) $order->getCustomerId() !== $uid || ($kind === 'shipped' && !$this->shipped($order))) {
      return NULL;
    }
    return Url::fromRoute('marketplace_order.wins');
  }

  private function shipped(\Drupal\commerce_order\Entity\OrderInterface $order): bool {
    if ($order->getState()->getId() !== 'completed' || !$order->hasField('shipments') || $order->get('shipments')->isEmpty()) {
      return FALSE;
    }
    foreach ($order->get('shipments') as $item) {
      $shipment = $item->entity;
      if (!$shipment || (int) $shipment->getOrderId() !== (int) $order->id() || $shipment->getState()->getId() !== 'shipped') {
        return FALSE;
      }
    }
    return TRUE;
  }

}
