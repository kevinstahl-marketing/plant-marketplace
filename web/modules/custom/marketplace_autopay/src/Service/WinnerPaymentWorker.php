<?php

declare(strict_types=1);

namespace Drupal\marketplace_autopay\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\marketplace_connect\Service\MarketplacePaymentCoordinator;
use Drupal\marketplace_connect\Service\PaymentAttemptManager;
use Drupal\marketplace_connect\Service\PaymentIntentConsistencyChecker;
use Drupal\marketplace_connect\Service\PaymentRoutingResolver;
use Drupal\marketplace_connect\Service\StripeClientProvider;
use Psr\Log\LoggerInterface;

/**
 * Advances committed winner jobs. A confirmation with an unknown outcome is
 * retrieved against its original intent on the next run.
 */
final class WinnerPaymentWorker {

  public function __construct(
    private readonly Connection $db,
    private readonly EntityTypeManagerInterface $entities,
    private readonly TimeInterface $time,
    private readonly ConfigFactoryInterface $config,
    private readonly LockBackendInterface $lock,
    private readonly WinnerReview $review,
    private readonly BuyerEnrollment $buyers,
    private readonly MarketplacePaymentCoordinator $coordinator,
    private readonly PaymentAttemptManager $attempts,
    private readonly StripeClientProvider $clients,
    private readonly PaymentIntentConsistencyChecker $checker,
    private readonly PaymentRoutingResolver $routing,
    private readonly LoggerInterface $logger,
  ) {}

  public function run(): void {
    if ($this->db->inTransaction()) {
      throw new \LogicException('Winner payments require committed state.');
    }
    $jobs = $this->db->select('marketplace_autopay_review', 'r')->fields('r', ['order_id', 'status'])
      ->condition('status', ['prepare', 'review', 'initiating', 'confirming'], 'IN')
      ->condition('due', $this->time->getCurrentTime(), '<=')->orderBy('due')->orderBy('order_id')
      ->range(0, 25)->execute()->fetchAll();
    foreach ($jobs as $job) {
      $id = (int) $job->order_id;
      $name = 'marketplace_autopay.order.' . $id;
      if (!$this->lock->acquire($name, 300)) {
        continue;
      }
      try {
        $current = $this->db->select('marketplace_autopay_review', 'r')->fields('r')
          ->condition('order_id', $id)->condition('status', $job->status)
          ->condition('due', $this->time->getCurrentTime(), '<=')->execute()->fetchAssoc();
        if (!$current) {
          continue;
        }
        if ($job->status === 'confirming') {
          $this->observe($current);
          continue;
        }
        if (!$this->enabled()) {
          $this->transition($id, $job->status, 'manual', ['reason' => 'disabled']);
          continue;
        }
        // Reprice resumed jobs as well. Commerce tax rules can change during
        // a retry delay, even when the configured estimate stays the same.
        $this->prepare($current);
        if ($job->status === 'prepare') {
          continue;
        }
        // Preparation commits separately so a crash can resume initiation.
        $current = $this->db->select('marketplace_autopay_review', 'r')->fields('r')
          ->condition('order_id', $id)->condition('status', 'initiating')->execute()->fetchAssoc();
        if (!$current || (int) $current['due'] > $this->time->getCurrentTime()) {
          continue;
        }
        $job->status = 'initiating';
        if (!$this->initiate($id)) {
          continue;
        }
        // A normal response can be verified immediately. If the process
        // stopped after dispatch, the next cron only observes this intent.
        $job->status = 'confirming';
        $confirmation = $this->db->select('marketplace_autopay_review', 'r')->fields('r')
          ->condition('order_id', $id)->condition('status', 'confirming')->execute()->fetchAssoc();
        if ($confirmation) {
          $this->observe($confirmation);
        }
      }
      catch (\DomainException $e) {
        $uncertain = $job->status === 'confirming';
        $this->transition($id, $job->status, $uncertain ? 'exception' : 'manual', [
          'reason' => $uncertain ? 'verification_mismatch' : 'review_required',
        ]);
        $this->logger->warning('Winner payment requires review for order @id at @stage.', ['@id' => $id, '@stage' => $job->status]);
      }
      catch (\Throwable $e) {
        // A lost response cannot be distinguished from a completed charge.
        // Never move a confirming job back to the submission path.
        $this->defer($id, $job->status, $job->status === 'confirming' ? 'unknown_outcome' : 'transient_error');
        $this->logger->warning('Retry winner payment status for order @id (@type).', ['@id' => $id, '@type' => get_class($e)]);
      }
      finally {
        $this->lock->release($name);
      }
    }
  }

  private function defer(int $id, string $stage, string $reason): void {
    $now = $this->time->getCurrentTime();
    $this->db->update('marketplace_autopay_review')->fields([
      'reason' => $reason, 'changed' => $now, 'due' => $now + 300,
    ])->expression('retries', 'retries + 1')
      ->condition('order_id', $id)->condition('status', $stage)->execute();
  }

  private function enabled(): bool {
    $settings = $this->config->get('marketplace_connect.settings');
    return $this->config->get('marketplace_autopay.settings')->get('automatic_charge_enabled') === TRUE
      && $settings->get('mode') === 'test' && $settings->get('enabled') && $settings->get('payment_routing_enabled');
  }

  private function transition(int $id, string $from, string $to, array $fields = []): bool {
    return (bool) $this->db->update('marketplace_autopay_review')->fields([
      'status' => $to, 'changed' => $this->time->getCurrentTime(),
    ] + $fields + ['reason' => ''])
      ->condition('order_id', $id)->condition('status', $from)->execute();
  }

  private function prepare(array $job): void {
    $id = (int) $job['order_id'];
    $initial = $job['status'] === 'prepare';
    $orders = $this->entities->getStorage('commerce_order');
    $order = $orders->loadForUpdate($id);
    try {
      $tx = $this->db->startTransaction();
      if (!$this->db->select('marketplace_autopay_review', 'r')->fields('r', ['order_id'])
        ->condition('order_id', $id)->condition('status', $job['status'])->forUpdate()->execute()->fetchField()) {
        return;
      }
      $resume = $job['status'] === 'initiating';
      $attempt = $this->attempts->loadOutstanding($id);
      if (!$order || (!$resume && ($attempt || $order->getData('stripe_intent')))
        || ($attempt && !in_array($attempt['status'], ['preparing', 'active'], TRUE))
        || $this->entities->getStorage('commerce_payment')->loadMultipleByOrder($order)) {
        throw new \DomainException('Existing payment requires review.');
      }
      $auth = $this->review->authorization($order);
      if (!$initial && (!$auth['review_until'] || (int) $auth['review_until'] > $this->time->getCurrentTime())) {
        throw new \DomainException('Review period has not elapsed.');
      }
      $this->review->price($order, $auth, $initial, $attempt !== NULL);
      if ($initial) {
        $end = $this->time->getCurrentTime() + 60 * (int) $job['window_minutes'];
        if ($this->transition($id, 'prepare', 'review', ['due' => $end, 'review_until' => $end])) {
          \Drupal::moduleHandler()->invokeAll('marketplace_winner_review_started', [$id, (int) $order->getCustomerId()]);
        }
      }
      else {
        if ($auth['gateway_id'] !== $this->config->get('marketplace_connect.settings')->get('gateway_id')
          || (!$order->get('payment_gateway')->isEmpty() && $order->get('payment_gateway')->target_id !== $auth['gateway_id'])
          || !$order->get('payment_method')->isEmpty()) {
          throw new \DomainException('Payment selection changed.');
        }
        if (!$resume) {
          $order->set('payment_gateway', $auth['gateway_id'])->save();
          $this->transition($id, 'review', 'initiating');
        }
      }
    }
    catch (\Throwable $e) {
      if (isset($tx)) {
        $tx->rollBack();
      }
      $orders->resetCache([$id]);
      throw $e;
    }
    finally {
      unset($tx);
      $orders->releaseLock($id);
    }
  }

  private function initiate(int $id): bool {
    $candidate = $this->entities->getStorage('commerce_order')->loadUnchanged($id);
    if (!$candidate || !$this->enabled()) {
      throw new \DomainException('Automatic payment unavailable.');
    }
    $terms = $this->review->authorization($candidate);
    if (!$terms['review_until'] || (int) $terms['review_until'] > $this->time->getCurrentTime()) {
      throw new \DomainException('Winner review is incomplete.');
    }
    $this->review->assertPriced($candidate, $terms);
    $this->buyers->verifyCard($terms);
    $attempt = $this->coordinator->createPayment($id);
    $name = 'marketplace_connect.payment_order.' . $id;
    if (!$this->lock->acquire($name, 300)) {
      throw new \RuntimeException('Payment order is busy.');
    }
    $orders = $this->entities->getStorage('commerce_order');
    try {
      $order = $orders->loadForUpdate($id);
      $auth = $this->review->authorization($order);
      $this->review->assertPriced($order, $auth);
      if ($auth['gateway_id'] !== $attempt['gateway_id'] || $auth['platform_id'] !== $attempt['platform_account_id']
        || $order->getData('stripe_intent') !== $attempt['payment_intent_id']
        || !$order->get('payment_method')->isEmpty() || !$order->getBalance()?->equals($order->getTotalPrice())
        || $this->entities->getStorage('commerce_payment')->loadMultipleByOrder($order)) {
        throw new \DomainException('Payment context changed.');
      }
      if ($auth['id'] !== $terms['id']) {
        throw new \DomainException('Buyer consent changed.');
      }
      $client = $this->clients->getCheckoutClient($attempt['gateway_id']);
      $intentId = $attempt['payment_intent_id'];
      $intent = $client->paymentIntents->retrieve($intentId);
      $expected = json_decode($attempt['request_json'], TRUE, flags: JSON_THROW_ON_ERROR);
      if ($intent->livemode !== FALSE || $intent->id !== $intentId || $intent->status !== 'requires_payment_method'
        || !empty($intent->last_payment_error) || $intent->latest_charge || $intent->payment_method || $intent->capture_method !== 'automatic'
        || ($intent->customer && $intent->customer !== $auth['customer_id'])
        || $this->checker->discrepancies($expected, $intent->toArray())) {
        throw new \DomainException('The reserved intent cannot be confirmed.');
      }
      $key = $attempt['creation_key'];
      $intent = $client->paymentIntents->update($intentId, ['customer' => $auth['customer_id']], ['idempotency_key' => $key . '-customer']);
      if ($intent->id !== $intentId || $intent->livemode !== FALSE || $intent->customer !== $auth['customer_id']
        || $intent->status !== 'requires_payment_method' || $intent->latest_charge || $intent->payment_method
        || $intent->capture_method !== 'automatic' || $this->checker->discrepancies($expected, $intent->toArray())) {
        throw new \DomainException('The reserved customer could not be verified.');
      }
      // Creation and customer binding may take several network round trips.
      // Refresh eligibility before authorizing the irreversible confirmation.
      $plan = $this->routing->resolve($order, $attempt['gateway_id']);
      if ($plan->platformAccountId !== $attempt['platform_account_id']
        || $plan->destinationAccountId !== $attempt['destination_account_id']
        || $plan->agreementId !== (int) $attempt['agreement_id']) {
        throw new \DomainException('Seller payment routing changed.');
      }
      // Commit the decision before contacting Stripe. Withdrawal and change
      // of card take the same buyer row lock. Only one worker can advance.
      $tx = $this->db->startTransaction();
      try {
        $this->db->select('users', 'u')->fields('u', ['uid'])->condition('uid', $auth['uid'])->forUpdate()->execute()->fetchField();
        $active = $this->db->select('marketplace_autopay_consent', 'c')->fields('c', ['id'])
          ->condition('id', $auth['id'])->condition('status', 'active')->forUpdate()->execute()->fetchField();
        $reserved = $this->db->select('marketplace_connect_payment_attempt', 'a')->fields('a', ['id'])
          ->condition('id', $attempt['id'])->condition('active_order_id', $id)
          ->condition('payment_intent_id', $intentId)->condition('status', 'active')
          ->forUpdate()->execute()->fetchField();
        $this->db->select('commerce_order', 'o')->fields('o', ['order_id'])
          ->condition('order_id', $id)->forUpdate()->execute()->fetchField();
        $version = $orders->loadUnchanged($id);
        if (!$active || !$reserved || !$this->enabled() || !$version || $version->getVersion() !== $order->getVersion()) {
          throw new \DomainException('Order or consent changed.');
        }
        // Recheck consent, account and saved addresses after remote I/O.
        $this->entities->getStorage('user')->resetCache([(int) $auth['uid']]);
        $current = $this->review->authorization($version);
        if ($current['id'] !== $auth['id'] || $current['method_id'] !== $auth['method_id']
          || $current['customer_id'] !== $auth['customer_id']) {
          throw new \DomainException('Payment authorization changed.');
        }
        $this->review->assertPriced($version, $current);
        if (!$this->transition($id, 'initiating', 'confirming', [
          'intent_id' => $intentId, 'reason' => 'unknown_outcome', 'due' => $this->time->getCurrentTime() + 300,
        ])) {
          return FALSE;
        }
      }
      catch (\Throwable $e) {
        $tx->rollBack();
        throw $e;
      }
      finally {
        unset($tx);
      }
      try {
        $client->paymentIntents->confirm($intentId, [
          'payment_method' => $auth['method_id'], 'off_session' => TRUE, 'error_on_requires_action' => TRUE,
        ], ['idempotency_key' => $key . '-winner-confirm']);
      }
      catch (\Stripe\Exception\CardException) {
        // Retrieve the bound intent outside the locks for the definitive state.
      }
      catch (\Throwable $e) {
        // The committed stage is already confirming. An initiating-stage
        // retry would miss this row and underreport ambiguous submissions.
        $this->defer($id, 'confirming', 'unknown_outcome');
        $this->logger->warning('Winner confirmation outcome unknown for order @id (@type).', [
          '@id' => $id, '@type' => get_class($e),
        ]);
        return FALSE;
      }
      return TRUE;
    }
    finally {
      if (isset($order)) {
        $orders->releaseLock($id);
      }
      $this->lock->release($name);
    }
  }

  private function observe(array $job): void {
    $id = (int) $job['order_id'];
    $attempt = $this->attempts->loadOutstanding($id);
    if (!$attempt || $job['intent_id'] !== $attempt['payment_intent_id']) {
      throw new \DomainException('Original payment reservation requires investigation.');
    }
    $client = $this->clients->getSettlementClient($attempt['gateway_id']);
    $intent = $client->paymentIntents->retrieve($job['intent_id']);
    if ($client->accounts->retrieve()->id !== $attempt['platform_account_id'] || $intent->livemode !== FALSE
      || $intent->id !== $job['intent_id'] || $this->checker->discrepancies(json_decode($attempt['request_json'], TRUE, flags: JSON_THROW_ON_ERROR), $intent->toArray())) {
      throw new \DomainException('Payment observation requires investigation.');
    }
    if ($intent->status === 'succeeded') {
      $plugin = $this->entities->getStorage('commerce_payment_gateway')->load($attempt['gateway_id'])->getPlugin();
      if ($plugin->completeOwnedIntent($id, $intent->id) === NULL) {
        throw new \DomainException('Order completion requires investigation.');
      }
      // The placement transaction (including a concurrent webhook) marks it paid.
    }
    elseif ($intent->status === 'requires_payment_method' && !empty($intent->last_payment_error)) {
      $error = $intent->last_payment_error;
      // Never reopen checkout on failure evidence from another customer
      // or card, or if the intent reports funds already collected.
      $query = $this->db->select('marketplace_autopay_bid_terms', 't');
      $query->join('marketplace_autopay_consent', 'c', 'c.id = t.consent_id AND c.uid = t.uid');
      $authorization = $query->fields('c', ['customer_id', 'method_id'])
        ->condition('t.id', $job['terms_id'])->execute()->fetchAssoc();
      $failedMethod = $error->payment_method->id ?? $error->payment_method ?? NULL;
      if (!$authorization || $intent->amount_received !== 0
        || $intent->customer !== $authorization['customer_id']
        || ($failedMethod !== NULL && $failedMethod !== $authorization['method_id'])) {
        throw new \DomainException('Decline does not match the original authorization.');
      }
      $authentication = ($error->code ?? NULL) === 'authentication_required' || ($error->decline_code ?? NULL) === 'authentication_required';
      $this->transition($id, 'confirming', 'manual', [
        'reason' => $authentication ? 'authentication_required' : 'declined',
      ]);
    }
    else {
      // Includes an interruption before submission and an uncertain response.
      // Retain the same reservation. Never replay an ambiguous confirmation.
      $reason = match ($intent->status) {
        'requires_action' => 'authentication_required',
        'canceled' => 'canceled_unreleased',
        'processing' => 'processing',
        default => 'unknown_outcome',
      };
      $this->defer($id, 'confirming', $reason);
      $this->logger->notice('Retained winner payment for order @id in Stripe state @state.', ['@id' => $id, '@state' => $intent->status]);
    }
  }

}
