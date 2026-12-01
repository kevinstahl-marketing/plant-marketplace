<?php

declare(strict_types=1);

namespace Drupal\marketplace_connect\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\marketplace_seller\Service\SellerManager;
use Stripe\Account;

final class ConnectedAccountManager {

  private const TABLE = 'marketplace_connect_account';

  public function __construct(
    private readonly Connection $database,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly StripeClientProvider $provider,
    private readonly SellerManager $sellers,
    private readonly LockBackendInterface $lock,
    private readonly TimeInterface $time,
  ) {}

  /**
   * Resolves the authorized seller for the current account.
   */
  private function resolveSeller(AccountInterface $account): int {
    if (
      !$account->isAuthenticated()
      || !$account->hasPermission(
        'manage own marketplace payment account'
      )
    ) {
      throw new \DomainException(
        'Payment account management is unavailable.'
      );
    }

    $seller = $this->sellers
      ->getActiveSellerForUser((int) $account->id());

    if (!$seller) {
      throw new \DomainException(
        'An active seller profile is required.'
      );
    }

    return (int) $seller->id();
  }

  private function assertEnabled(): void {
    $settings = $this->configFactory
      ->get('marketplace_connect.settings');

    if (
      !$settings->get('enabled')
      || $settings->get('mode') !== 'test'
      || $settings->get('country') !== 'US'
    ) {
      throw new \DomainException(
        'Test payment onboarding is unavailable.'
      );
    }
  }

  private function load(
    int $sellerId,
    string $platformId,
  ): ?array {
    $record = $this->database
      ->select(self::TABLE, 'a')
      ->fields('a')
      ->condition('seller_id', $sellerId)
      ->condition('platform_account_id', $platformId)
      ->condition('mode', 'test')
      ->execute()
      ->fetchAssoc();

    return $record ?: NULL;
  }

  /**
   * Creates or retrieves a seller's connected account.
   */
  public function ensureAccount(
    AccountInterface $account,
  ): array {
    $this->assertEnabled();

    $sellerId = $this->resolveSeller($account);

    $stripe = $this->provider->getClient();

    $platform = $stripe->accounts->retrieve();

    $platformId = (string) $platform->id;

    if (!str_starts_with($platformId, 'acct_')) {
      throw new \RuntimeException(
        'Invalid Stripe platform identity.'
      );
    }

    $lockName = 'marketplace_connect.create.'
      . hash('sha256', $platformId . ':' . $sellerId);

    if (!$this->lock->acquire($lockName, 120.0)) {
      throw new \RuntimeException(
        'Account setup is already running.'
      );
    }

    try {
      $this->resolveSeller($account);

      $record = $this->load($sellerId, $platformId);

      if (!$record) {
        $now = $this->time->getCurrentTime();

        $this->database->insert(self::TABLE)
          ->fields([
            'seller_id' => $sellerId,
            'platform_account_id' => $platformId,
            'mode' => 'test',
            'country' => 'US',
            'creation_key' => bin2hex(random_bytes(32)),
            'created' => $now,
            'changed' => $now,
          ])
          ->execute();

        $record = $this->load($sellerId, $platformId);
      }

      if (!$record) {
        throw new \RuntimeException(
          'Account reservation could not be loaded.'
        );
      }

      if (!empty($record['stripe_account_id'])) {
        $remote = $stripe->accounts->retrieve(
          $record['stripe_account_id'],
          [],
        );
      }
      else {
        // Do not blindly retry old, unresolved creation requests.
        if (
          $this->time->getCurrentTime()
          - (int) $record['created'] >= 23 * 3600
        ) {
          throw new \RuntimeException(
            'Account creation requires manual reconciliation.'
          );
        }

        $remote = $stripe->accounts->create([
          'type' => 'express',
          'country' => 'US',
          'capabilities' => [
            'transfers' => ['requested' => TRUE],
          ],
          'metadata' => [
            'marketplace_seller_id' => (string) $sellerId,
            'marketplace_creation_key' =>
              $record['creation_key'],
            'marketplace_environment' => 'test',
          ],
        ], [
          'idempotency_key' => $record['creation_key'],
        ]);
      }

      return $this->persistObservation($record, $remote);
    }
    finally {
      $this->lock->release($lockName);
    }
  }

  /**
   * Synchronizes an existing connected account without a seller session.
   *
   * Unknown accounts are ignored. This method never creates accounts.
   */
  public function synchronizeExistingAccount(
    string $stripeAccountId,
  ): ?array {
    $this->assertEnabled();

    if (!str_starts_with($stripeAccountId, 'acct_')) {
      throw new \InvalidArgumentException(
        'Invalid connected account identifier.'
      );
    }

    $stripe = $this->provider->getClient();
    $platform = $stripe->accounts->retrieve();
    $platformId = (string) $platform->id;

    if (!str_starts_with($platformId, 'acct_')) {
      throw new \RuntimeException(
        'Invalid Stripe platform identity.'
      );
    }

    $record = $this->database
      ->select(self::TABLE, 'a')
      ->fields('a')
      ->condition('platform_account_id', $platformId)
      ->condition('stripe_account_id', $stripeAccountId)
      ->condition('mode', 'test')
      ->execute()
      ->fetchAssoc();

    if (!$record) {
      return NULL;
    }

    $sellerId = (int) $record['seller_id'];

    // Share the account creation and refresh lock.
    $lockName = 'marketplace_connect.create.'
      . hash('sha256', $platformId . ':' . $sellerId);

    if (!$this->lock->acquire($lockName, 120.0)) {
      throw new \RuntimeException(
        'Connected account synchronization is already running.'
      );
    }

    try {
      $record = $this->load($sellerId, $platformId);

      if (!$record
        || $record['stripe_account_id'] !== $stripeAccountId) {
        return NULL;
      }

      $remote = $stripe->accounts->retrieve(
        $stripeAccountId,
        [],
      );

      return $this->persistObservation($record, $remote);
    }
    finally {
      $this->lock->release($lockName);
    }
  }


  /**
   * Retrieves an existing connected account by seller profile ID.
   *
   * Intended for trusted server-side payment workflows.
   * Does not create an account or depend on the current user.
   */
  public function getAccountForSeller(int $sellerId): ?array {
    $this->assertEnabled();

    if ($sellerId <= 0) {
      throw new \InvalidArgumentException('Invalid seller profile ID.');
    }

    $platformId = $this->provider->getPlatformAccount()->id;

    return $this->load($sellerId, $platformId);
  }

  public function getAccount(
    AccountInterface $account,
  ): ?array {
    $this->assertEnabled();

    $sellerId = $this->resolveSeller($account);
    $platform = $this->provider->getPlatformAccount();

    return $this->load(
      $sellerId,
      (string) $platform->id,
    );
  }

  public function createDashboardLink(
    AccountInterface $account,
  ): string {
    $existing = $this->getAccount($account);

    if (empty($existing['stripe_account_id'])) {
      throw new \DomainException(
        'No connected payment account exists.'
      );
    }

    $record = $this->ensureAccount($account);

    if (empty($record['details_submitted'])) {
      throw new \DomainException(
        'Complete Stripe onboarding first.'
      );
    }

    $stripe = $this->provider->getClient();
    $platform = $stripe->accounts->retrieve();

    if ($platform->id !== $record['platform_account_id']) {
      throw new \RuntimeException(
        'Stripe platform identity mismatch.'
      );
    }

    $link = $stripe->accounts->createLoginLink(
      $record['stripe_account_id'],
      [],
    );

    return (string) $link->url;
  }

  public function createOnboardingLink(
    AccountInterface $account,
  ): string {
    $record = $this->ensureAccount($account);

    $this->assertEnabled();

    if ($this->resolveSeller($account) !== (int) $record['seller_id']) {
      throw new \DomainException(
        'Seller account identity mismatch.'
      );
    }

    $stripe = $this->provider->getClient();

    $platform = $stripe->accounts->retrieve();

    if ($platform->id !== $record['platform_account_id']) {
      throw new \RuntimeException(
        'Stripe platform identity mismatch.'
      );
    }

    $returnUrl = \Drupal\Core\Url::fromRoute(
      'marketplace_connect.payments',
      [],
      ['absolute' => TRUE],
    )->toString();

    $link = $stripe->accountLinks->create([
      'account' => $record['stripe_account_id'],
      'refresh_url' => $returnUrl,
      'return_url' => $returnUrl,
      'type' => 'account_onboarding',
    ]);

    return (string) $link->url;
  }

  /**
   * Persists the current Stripe account observation.
   */
  private function persistObservation(
    array $record,
    Account $remote,
  ): array {
    $remoteId = (string) $remote->id;

    if (
      !str_starts_with($remoteId, 'acct_')
      || $remote->country !== $record['country']
      || (
        !empty($record['stripe_account_id'])
        && $record['stripe_account_id'] !== $remoteId
      )
      || (string) ($remote->metadata->marketplace_creation_key ?? '')
        !== $record['creation_key']
      || (string) ($remote->metadata->marketplace_seller_id ?? '')
        !== (string) $record['seller_id']
    ) {
      throw new \RuntimeException(
        'Connected account identity mismatch.'
      );
    }

    $now = $this->time->getCurrentTime();

    $fields = [
      'stripe_account_id' => $remoteId,
      'details_submitted' =>
        (int) $remote->details_submitted,
      'charges_enabled' =>
        (int) $remote->charges_enabled,
      'payouts_enabled' =>
        (int) $remote->payouts_enabled,
      'transfers_status' =>
        (string) ($remote->capabilities->transfers ?? 'unknown'),
      'disabled_reason' =>
        $remote->requirements->disabled_reason ?? NULL,
      'requirements_due_count' =>
        count($remote->requirements->currently_due ?? []),
      'changed' => $now,
      'last_synced' => $now,
    ];

    $this->database->update(self::TABLE)
      ->fields($fields)
      ->condition('id', $record['id'])
      ->execute();

    return array_replace($record, $fields);
  }

}
