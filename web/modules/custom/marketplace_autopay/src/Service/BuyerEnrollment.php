<?php

declare(strict_types=1);

namespace Drupal\marketplace_autopay\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\Url;
use Drupal\commerce_order\AddressBookInterface;
use Drupal\marketplace_connect\Plugin\Commerce\PaymentGateway\MarketplaceStripeGateway;
use Drupal\marketplace_connect\Service\StripeClientProvider;
use Drupal\user\UserInterface;

/**
 * Enrolls only the signed-in buyer, using Stripe-hosted test card collection.
 */
final class BuyerEnrollment {

  public const TERMS = 'I authorize Rare and Rooted to charge this test card once for each auction I win after enrolling. The amount is the final winning price plus shipping and applicable taxes disclosed for my bid. A replacement card requires new consent. Withdrawing consent stops future automatic charges and leaves existing wins available for payment recovery.';

  public function __construct(
    private readonly Connection $db,
    private readonly EntityTypeManagerInterface $entities,
    private readonly ConfigFactoryInterface $config,
    private readonly AddressBookInterface $addresses,
    private readonly StripeClientProvider $clients,
    private readonly TimeInterface $time,
    private readonly UuidInterface $uuid,
    private readonly AccountProxyInterface $actor,
  ) {}

  public function status(string $status): ?array {
    $row = $this->db->select('marketplace_autopay_consent', 'c')->fields('c')
      ->condition('uid', $this->actor->id())->condition('status', $status)
      ->orderBy('id', 'DESC')->range(0, 1)->execute()->fetchAssoc();
    return $row ?: NULL;
  }

  private function buyer(): UserInterface {
    $buyer = $this->entities->getStorage('user')->load($this->actor->id());
    if (!$buyer || !$buyer->isActive() || !$buyer->isAuthenticated() || !$buyer->hasPermission('place marketplace bids')) {
      throw new \DomainException('An active buyer account is required.');
    }
    return $buyer;
  }

  /**
   * Render attributes added by Drupal are not part of the postal address.
   */
  public static function addressValues(array $values): array {
    unset($values['_attributes']);
    ksort($values);
    return $values;
  }

  private function shipping(UserInterface $buyer): array {
    $uuid = $this->config->get('marketplace_order.settings')->get('store_uuid');
    $stores = $uuid ? $this->entities->getStorage('commerce_store')->loadByProperties(['uuid' => $uuid]) : [];
    $store = reset($stores);
    if (!$store || !$store->isPublished() || $store->getDefaultCurrencyCode() !== 'USD') {
      throw new \DomainException('The marketplace shipping store is unavailable.');
    }
    $countries = array_column($store->get('shipping_countries')->getValue(), 'value');
    $profile = $this->addresses->load($buyer, 'customer', $countries);
    if (!$profile || (int) $profile->getOwnerId() !== (int) $buyer->id() || !$profile->isPublished()
      || $profile->get('address')->isEmpty() || count($profile->get('address')->validate())) {
      throw new \DomainException('Save a valid default shipping address in your address book first.');
    }
    $values = self::addressValues($profile->get('address')->first()->getValue());
    return [(int) $profile->id(), hash('sha256', json_encode($values, JSON_THROW_ON_ERROR)), $values];
  }

  /**
   * Reject a different default even if the previous profile still exists.
   */
  public function assertCurrentDestination(UserInterface $buyer, string $storeUuid, array $row, array $quote): void {
    if ($storeUuid !== $this->config->get('marketplace_order.settings')->get('store_uuid')) {
      throw new \DomainException('The marketplace store changed.');
    }
    [$profile, $hash, $address] = $this->shipping($buyer);
    $rule = $this->destinationTaxRule($address);
    if ($profile !== (int) $row['profile_id'] || $profile !== $quote['profile_id']
      || !hash_equals($row['address_hash'], $hash) || $address !== $quote['destination']
      || $rule['tax_type'] !== $quote['tax_type'] || $rule['basis_points'] !== $quote['tax_bps']
      || $rule['tax_shipping'] !== $quote['tax_shipping']) {
      throw new \DomainException('The default shipping address or tax terms changed.');
    }
  }

  private function gatewayId(): string {
    $connect = $this->config->get('marketplace_connect.settings');
    $id = (string) $connect->get('gateway_id');
    $gateway = $id ? $this->entities->getStorage('commerce_payment_gateway')->load($id) : NULL;
    if (!$this->config->get('marketplace_autopay.settings')->get('enrollment_enabled')
      || !$connect->get('enabled') || $connect->get('mode') !== 'test'
      || !$gateway || !$gateway->status() || !$gateway->getPlugin() instanceof MarketplaceStripeGateway
      || $gateway->getPlugin()->getMode() !== 'test') {
      throw new \DomainException('Test card enrollment is unavailable.');
    }
    return $id;
  }

  /**
   * Check address consent for the signed-in buyer without contacting Stripe.
   */
  public function hasCurrentAddresses(): bool {
    try {
      $buyer = $this->buyer();
      $row = $this->status('active');
      if (!$row) {
        return FALSE;
      }
      [$profile, $hash] = $this->shipping($buyer);
      $this->acceptedBilling($buyer, $row);
      return $profile === (int) $row['profile_id'] && hash_equals($row['address_hash'], $hash);
    }
    catch (\DomainException) {
      return FALSE;
    }
  }

  public function billingOptions(): array {
    $options = [];
    foreach ($this->addresses->loadAll($this->buyer(), 'customer') as $profile) {
      $address = $profile->get('address')->first();
      if ($address && !count($profile->get('address')->validate())) {
        $options[$profile->id()] = implode(', ', array_filter([
          $address->address_line1, $address->address_line2, $address->locality,
          $address->administrative_area, $address->postal_code, $address->country_code,
        ]));
      }
    }
    return $options;
  }

  private function billing(UserInterface $buyer, int $profileId): array {
    $profile = $this->entities->getStorage('profile')->loadUnchanged($profileId);
    if (!$profile || $profile->bundle() !== 'customer' || !$profile->isPublished()
      || (int) $profile->getOwnerId() !== (int) $buyer->id()
      || $profile->get('address')->isEmpty() || count($profile->get('address')->validate())) {
      throw new \DomainException('Select a valid billing address from your address book.');
    }
    $values = self::addressValues($profile->get('address')->first()->getValue());
    return $values;
  }

  private function acceptedBilling(UserInterface $buyer, array $row): array {
    $billing = $this->billing($buyer, (int) $row['billing_profile_id']);
    if (!hash_equals($row['billing_hash'], hash('sha256', json_encode($billing, JSON_THROW_ON_ERROR)))) {
      throw new \DomainException('Your billing address requires renewed consent.');
    }
    return $billing;
  }

  public function start(bool $accepted, int $billingProfileId): string {
    if (!$accepted) {
      throw new \DomainException('Consent is required before saving a card.');
    }
    $buyer = $this->buyer();
    [$profile, $addressHash] = $this->shipping($buyer);
    $billing = $this->billing($buyer, $billingProfileId);
    $gateway = $this->gatewayId();
    $client = $this->clients->getSettlementClient($gateway);
    $platform = $client->accounts->retrieve()->id;
    $site = $this->config->get('system.site')->get('uuid');
    if (!$site || !is_string($platform) || !str_starts_with($platform, 'acct_')) {
      throw new \DomainException('The payment platform could not be verified.');
    }
    $uid = (string) $buyer->id();
    // The dedicated customer belongs only to this site's auction enrollment.
    $metadata = ['marketplace_site' => $site, 'marketplace_buyer_id' => $uid];
    $known = $this->db->select('marketplace_autopay_consent', 'c')->fields('c', ['customer_id'])
      ->condition('uid', $uid)->condition('platform_id', $platform)->condition('gateway_id', $gateway)
      ->orderBy('id', 'DESC')->range(0, 1)->execute()->fetchField();
    $customer = $known ? $client->customers->retrieve($known)
      : $client->customers->create(['metadata' => $metadata], ['idempotency_key' => "auction.customer.$site.$platform.$uid"]);
    if ($customer->livemode !== FALSE || !empty($customer->deleted)
      || $customer->metadata['marketplace_site'] !== $site || $customer->metadata['marketplace_buyer_id'] !== $uid) {
      throw new \DomainException('The Stripe customer owner could not be verified.');
    }
    $return = Url::fromRoute('marketplace_autopay.enrollment', [], ['absolute' => TRUE])->toString();
    $session = $client->checkout->sessions->create([
      'mode' => 'setup',
      'currency' => 'usd',
      'customer' => $customer->id,
      'client_reference_id' => $uid,
      'payment_method_types' => ['card'],
      'setup_intent_data' => ['metadata' => $metadata],
      'success_url' => $return,
      'cancel_url' => $return,
    ], ['idempotency_key' => $this->uuid->generate()]);
    if ($session->livemode !== FALSE || $session->customer !== $customer->id
      || parse_url((string) $session->url, PHP_URL_SCHEME) !== 'https'
      || parse_url((string) $session->url, PHP_URL_HOST) !== 'checkout.stripe.com') {
      throw new \DomainException('The hosted setup session is unavailable.');
    }
    $transaction = $this->db->startTransaction();
    try {
      $this->lockBuyer();
      $this->retire(['pending']);
      $this->db->insert('marketplace_autopay_consent')->fields([
        'uid' => $uid, 'profile_id' => $profile, 'address_hash' => $addressHash,
        'billing_profile_id' => $billingProfileId, 'billing_hash' => hash('sha256', json_encode($billing, JSON_THROW_ON_ERROR)),
        'terms' => self::TERMS, 'status' => 'pending', 'gateway_id' => $gateway,
        'platform_id' => $platform, 'customer_id' => $customer->id,
        'session_id' => $session->id, 'accepted' => $this->time->getCurrentTime(),
      ])->execute();
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      throw $e;
    }
    return $session->url;
  }

  public function finish(int $expected): void {
    $buyer = $this->buyer();
    $row = $this->status('pending');
    if (!$row || (int) $row['id'] !== $expected || $row['gateway_id'] !== $this->gatewayId()
      || $row['terms'] !== self::TERMS) {
      throw new \DomainException('Start a new card setup to continue.');
    }
    [$profile, $hash] = $this->shipping($buyer);
    if ($profile !== (int) $row['profile_id'] || !hash_equals($row['address_hash'], $hash)) {
      throw new \DomainException('Your address has changed. Start card setup again.');
    }
    $this->acceptedBilling($buyer, $row);
    $client = $this->clients->getSettlementClient($row['gateway_id']);
    if ($client->accounts->retrieve()->id !== $row['platform_id']) {
      throw new \DomainException('The payment platform has changed.');
    }
    $session = $client->checkout->sessions->retrieve($row['session_id']);
    if (!is_string($session->setup_intent) || $session->status !== 'complete') {
      throw new \DomainException('Complete card setup at Stripe first.');
    }
    $intent = $client->setupIntents->retrieve($session->setup_intent);
    if (!is_string($intent->payment_method)) {
      throw new \DomainException('The card has not been verified.');
    }
    $method = $client->paymentMethods->retrieve($intent->payment_method);
    $row['site'] = $this->config->get('system.site')->get('uuid');
    SetupVerification::verify($row, $session->toArray(), $intent->toArray(), $method->toArray(), $this->time->getCurrentTime());
    $transaction = $this->db->startTransaction();
    try {
      $this->lockBuyer();
      $this->retire(['active']);
      $changed = $this->db->update('marketplace_autopay_consent')->fields([
        'status' => 'active', 'verified' => $this->time->getCurrentTime(),
        'setup_intent_id' => $intent->id, 'method_id' => $method->id,
      ])->condition('id', $expected)->condition('uid', $buyer->id())
        ->condition('status', 'pending')->execute();
      if (!$changed) {
        throw new \DomainException('Card settings changed. Reload the page.');
      }
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      throw $e;
    }
  }

  public function quote(int $auctionId, int $maximum): array {
    $buyer = $this->buyer();
    $row = $this->status('active');
    [$profile, $hash, $destination] = $this->shipping($buyer);
    if (!$row || (int) $row['profile_id'] !== $profile || $row['address_hash'] !== $hash || $row['terms'] !== self::TERMS) {
      throw new \DomainException('Verify the card and default shipping address in Auction payment settings.');
    }
    $auction = $this->entities->getStorage('marketplace_auction')->load($auctionId);
    $countries = $auction ? explode(',', (string) $auction->get('shipping_destinations')->value) : [];
    if (!$auction || $auction->get('flat_shipping_cents')->isEmpty() || !in_array($destination['country_code'], $countries, TRUE)) {
      throw new \DomainException('The seller has no flat shipping rate for this destination.');
    }
    if (!\Drupal\marketplace_auction\ValueObject\ShippingSpecification::servesRegion(
      $auction->get('excluded_us_regions')->value, $destination['country_code'], $destination['administrative_area'] ?? NULL)) {
      throw new \DomainException('The seller does not ship to your US region.');
    }
    $rule = $this->destinationTaxRule($destination);
    $shipping = (int) $auction->get('flat_shipping_cents')->value;
    $rate = $rule['basis_points'];
    $taxShipping = $rule['tax_shipping'];
    $tax = BidEstimate::tax($maximum, $shipping, $rate, $taxShipping);
    $window = $this->config->get('marketplace_autopay.settings')->get('review_minutes');
    if (!is_int($window) || $window < 1 || $window > intdiv(4294967295 - $this->time->getCurrentTime(), 60)) {
      throw new \DomainException('Winner review time is unavailable.');
    }
    return [
      'auction_id' => $auctionId, 'uid' => (int) $buyer->id(), 'consent_id' => (int) $row['id'],
      'profile_id' => $profile, 'address_hash' => $hash, 'destination' => $destination,
      'automatic' => $this->config->get('marketplace_autopay.settings')->get('automatic_charge_enabled') === TRUE,
      'review_minutes' => $window,
      'billing_profile_id' => (int) $row['billing_profile_id'], 'billing' => $this->acceptedBilling($buyer, $row),
      'countries' => $countries, 'handling_days' => (int) $auction->get('handling_days')->value,
      'maximum' => $maximum, 'shipping' => $shipping, 'tax_bps' => $rate,
      'tax_type' => $rule['tax_type'], 'tax_shipping' => $taxShipping, 'tax' => $tax, 'total' => $maximum + $shipping + $tax,
    ];
  }

  /**
   * Finds the single approved beta tax rule for this destination.
   */
  public function destinationTaxRule(array $destination): array {
    $matches = [];
    foreach ($this->config->get('marketplace_autopay.settings')->get('tax_estimates') ?? [] as $rule) {
      if (is_array($rule) && ($rule['country'] ?? NULL) === $destination['country_code'] && ($rule['region'] ?? NULL) === ($destination['administrative_area'] ?? '')
        && ($rule['postal_code'] ?? NULL) === ($destination['postal_code'] ?? '')) {
        $matches[] = $rule;
      }
    }
    if (count($matches) !== 1 || !is_int($matches[0]['basis_points'] ?? NULL) || !is_bool($matches[0]['tax_shipping'] ?? NULL)
      || $matches[0]['basis_points'] < 0 || $matches[0]['basis_points'] > 10000) {
      throw new \DomainException('A tax estimate is unavailable for this destination.');
    }
    $taxTypeId = $matches[0]['tax_type'] ?? '';
    $taxType = $taxTypeId ? $this->entities->getStorage('commerce_tax_type')->load($taxTypeId) : NULL;
    if (!$taxType || !$taxType->status()) {
      throw new \DomainException('The configured destination tax type is unavailable.');
    }
    return $matches[0];
  }

  /**
   * Verifies a saved card outside the auction row lock.
   */
  public function verifyBidder(int $bidderId): int {
    $buyer = $this->buyer();
    $row = $this->status('active');
    if ((int) $buyer->id() !== $bidderId || !$row || $row['terms'] !== self::TERMS
      || $row['gateway_id'] !== $this->gatewayId()) {
      throw new \DomainException('Verified buyer consent is required.');
    }
    [$profile, $hash] = $this->shipping($buyer);
    if ($profile !== (int) $row['profile_id'] || !hash_equals($row['address_hash'], $hash)) {
      throw new \DomainException('The shipping address requires new consent.');
    }
    $this->verifyCard($row);
    return (int) $row['id'];
  }

  public function verifyCard(array $row): void {
    $client = $this->clients->getSettlementClient($row['gateway_id']);
    if ($client->accounts->retrieve()->id !== $row['platform_id']) {
      throw new \DomainException('Payment platform mismatch.');
    }
    try {
      $session = $client->checkout->sessions->retrieve($row['session_id']);
      $intent = $client->setupIntents->retrieve($row['setup_intent_id']);
      $method = $client->paymentMethods->retrieve($row['method_id']);
    }
    catch (\Stripe\Exception\InvalidRequestException $e) {
      if ($e->getStripeCode() === 'resource_missing') {
        throw new \DomainException('The saved card setup no longer exists.');
      }
      throw $e;
    }
    $row['site'] = $this->config->get('system.site')->get('uuid');
    SetupVerification::verify($row, $session->toArray(), $intent->toArray(), $method->toArray(), $this->time->getCurrentTime());
  }

  /**
   * Pins the verified consent in the same transaction as the accepted bid.
   */
  public function bindBid(int $auction, int $bidder, int $consent, int $amount, array $quote): void {
    if (!$this->db->inTransaction() || $bidder !== (int) $this->actor->id()) {
      throw new \DomainException('Invalid bid authorization context.');
    }
    $this->lockBuyer();
    $row = $this->db->select('marketplace_autopay_consent', 'c')->fields('c', ['id'])
      ->condition('id', $consent)->condition('uid', $bidder)->condition('status', 'active')
      ->forUpdate()->execute()->fetchField();
    if (!$row) {
      throw new \DomainException('Buyer consent changed before the bid was accepted.');
    }
    if ($this->quote($auction, $amount) !== $quote || $quote['consent_id'] !== $consent) {
      throw new \DomainException('Bid terms changed before confirmation.');
    }
    $snapshot = $this->db->insert('marketplace_autopay_bid_terms')->fields([
      'auction_id' => $auction, 'uid' => $bidder, 'consent_id' => $consent,
      'accepted' => $this->time->getCurrentTime(), 'quote' => json_encode($quote, JSON_THROW_ON_ERROR),
    ])->execute();
    $this->db->merge('marketplace_autopay_bid')->keys(['auction_id' => $auction, 'uid' => $bidder])
      ->fields(['terms_id' => $snapshot])->execute();
  }

  public function withdraw(): void {
    $transaction = $this->db->startTransaction();
    try {
      $this->lockBuyer();
      $this->retire(['active', 'pending']);
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      throw $e;
    }
  }

  private function lockBuyer(): void {
    if (!$this->actor->isAuthenticated() || !$this->db->select('users', 'u')->fields('u', ['uid'])
      ->condition('uid', $this->actor->id())->forUpdate()->execute()->fetchField()) {
      throw new \DomainException('An authenticated buyer is required.');
    }
  }

  private function retire(array $states): void {
    $this->db->update('marketplace_autopay_consent')->fields([
      'status' => 'revoked', 'revoked' => $this->time->getCurrentTime(),
    ])->condition('uid', $this->actor->id())->condition('status', $states, 'IN')->execute();
  }

}
