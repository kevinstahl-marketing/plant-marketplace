<?php

declare(strict_types=1);

namespace Drupal\marketplace_labels;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\IntegrityConstraintViolationException;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\marketplace_auction\ValueObject\ShippingSpecification;
use Drupal\marketplace_order\Service\SellerSales;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

final class LabelManager {

  public function __construct(
    private readonly Connection $db,
    private readonly EntityTypeManagerInterface $entities,
    private readonly SellerSales $sales,
    private readonly AccountInterface $actor,
    private readonly TimeInterface $clock,
    private readonly UuidInterface $uuid,
    private readonly LabelProvider $provider,
    private readonly PackagePresets $packages,
  ) {}

  private function authorize(int $sale, int $parcel): int {
    if (!$this->sales->owns($this->actor, $sale)
      || !$this->entities->getStorage('user')->load($this->actor->id())?->isActive()) {
      throw new AccessDeniedHttpException();
    }
    $shipment = $this->entities->getStorage('commerce_shipment')->load($parcel);
    if (!$shipment || (int) $shipment->getOrderId() !== $sale) {
      throw new AccessDeniedHttpException();
    }
    return $this->sales->sellerId($this->actor);
  }

  public function record(int $sale, int $parcel): ?array {
    $seller = $this->authorize($sale, $parcel);
    $row = $this->db->select('marketplace_label', 'l')
      ->fields('l', ['state', 'operation', 'quote', 'service', 'tracking', 'tracking_status', 'remote_id', 'cost', 'collected', 'expires'])
      ->condition('seller_id', $seller)->condition('order_id', $sale)->condition('parcel', $parcel)
      ->execute()->fetchAssoc();
    if (!$row) {
      return NULL;
    }
    $row['quote'] = json_decode($row['quote'], TRUE, flags: JSON_THROW_ON_ERROR);
    return $row;
  }

  private function context(int $sale, int $parcel): array {
    $seller = $this->authorize($sale, $parcel);
    $order = $this->entities->getStorage('commerce_order')->load($sale);
    $shipment = $this->entities->getStorage('commerce_shipment')->loadUnchanged($parcel);
    if (!$this->sales->canShip($order) || $order->getTotalPrice()->getCurrencyCode() !== 'USD'
      || !$shipment || (int) $shipment->getOrderId() !== $sale
      || !in_array($parcel, array_column($order->get('shipments')->getValue(), 'target_id'))
      || !in_array($shipment->getState()->getId(), ['draft', 'ready'], TRUE)) {
      throw new \DomainException('Only paid, unshipped USD parcels are eligible.');
    }
    $profile = $shipment->getShippingProfile();
    $destination = $profile?->get('address')->first()?->getValue();
    $query = $this->db->select('marketplace_order_settlement', 'm');
    $query->join('marketplace_auction_settlement', 's', 's.id = m.settlement_id');
    $query->join('marketplace_auction', 'a', 'a.id = s.auction_id');
    $terms = $query->fields('a', ['flat_shipping_cents', 'shipping_destinations', 'excluded_us_regions'])
      ->condition('m.order_id', $sale)->execute()->fetchAssoc();
    $countries = array_column($order->getStore()->get('shipping_countries')->getValue(), 'value');
    if (!$terms || ($destination['country_code'] ?? '') !== 'US' || ($countries && !in_array('US', $countries, TRUE))
      || count($profile->get('address')->validate())
      || !ShippingSpecification::servesRegion($terms['excluded_us_regions'], 'US', $destination['administrative_area'] ?? NULL)
      || ($terms['flat_shipping_cents'] !== NULL && !in_array('US', explode(',', (string) $terms['shipping_destinations']), TRUE))) {
      throw new \DomainException('Check the US shipping address and listing restrictions.');
    }
    $price = $shipment->getAmount();
    $collected = $price?->getCurrencyCode() === 'USD' ? (int) round((float) $price->getNumber() * 100) : NULL;
    $origin = $this->external() ? $this->packages->origin() : [];
    $fingerprint = hash('sha256', json_encode([$seller, $sale, $parcel, $destination, $collected, $origin, $this->external()], JSON_THROW_ON_ERROR));
    return compact('seller', 'destination', 'collected', 'fingerprint', 'origin');
  }

  public function quote(int $sale, int $parcel, ShippingSpecification $package): void {
    $context = $this->context($sale, $parcel);
    $existing = $this->record($sale, $parcel);
    if ($existing && $existing['state'] !== 'quoted') {
      throw new \DomainException('This parcel already has a label request.');
    }
    $operation = $this->uuid->generate();
    $quote = $this->provider->rates($package, $context['destination'], $context['origin'], $operation);
    $now = $this->clock->getCurrentTime();
    $values = [
      'seller_id' => $context['seller'], 'order_id' => $sale, 'parcel' => $parcel,
      'operation' => $operation, 'remote_id' => $quote['shipment'] ?? NULL, 'state' => 'quoted',
      'fingerprint' => $context['fingerprint'], 'collected' => $context['collected'],
      'changed' => $now, 'expires' => $now + 600,
      'quote' => json_encode(['package' => $package->toFieldValues()] + $quote, JSON_THROW_ON_ERROR),
    ];
    if ($this->db->update('marketplace_label')->fields($values)->condition('parcel', $parcel)
      ->condition('order_id', $sale)->condition('seller_id', $context['seller'])->condition('state', 'quoted')->execute()) {
      return;
    }
    try {
      $this->db->insert('marketplace_label')->fields($values)->execute();
    }
    catch (IntegrityConstraintViolationException) {
      throw new \DomainException('This parcel already has a label request. Reload the sale.');
    }
  }

  public function purchase(int $sale, int $parcel, string $operation, string $service): void {
    $orders = $this->entities->getStorage('commerce_order');
    $this->authorize($sale, $parcel);
    $orders->loadForUpdate($sale);
    try {
      $context = $this->context($sale, $parcel);
      $row = $this->record($sale, $parcel);
      $cost = $row['quote']['rates'][$service] ?? NULL;
      $now = $this->clock->getCurrentTime();
      // Claim the exact displayed quote durably before crossing the provider boundary.
      if (!$this->canBuy() || $this->external() !== isset($row['remote_id'])
        || !is_int($cost) || $cost < 0 || $operation !== $row['operation']
        || !$this->db->update('marketplace_label')->fields([
          'state' => 'pending', 'changed' => $now, 'service' => $service, 'cost' => $cost,
        ])->condition('parcel', $parcel)->condition('operation', $operation)
          ->condition('state', 'quoted')->condition('expires', $now, '>')
          ->condition('fingerprint', $context['fingerprint'])->execute()) {
        throw new \DomainException('Rate expired, changed or already claimed. Reload the sale.');
      }
      try {
        $result = $this->provider->purchase($operation, $service, $cost, $row['quote'], $context['destination']);
        $fields = ['state' => 'failed'];
        if ($result !== NULL) {
          if (!str_starts_with($result['pdf'] ?? '', '%PDF-') || !preg_match('/^[A-Z0-9-]{1,64}$/D', $result['tracking'] ?? '')) {
            throw new \UnexpectedValueException();
          }
          $fields = ['state' => 'purchased', 'pdf' => $result['pdf'], 'tracking' => $result['tracking'], 'tracker' => $result['tracker'] ?? NULL];
        }
      }
      catch (\Throwable) {
        $fields = ['state' => 'uncertain'];
      }
      $transaction = $this->db->startTransaction();
      $fields['changed'] = $this->clock->getCurrentTime();
      if (!$this->db->update('marketplace_label')->fields($fields)->condition('operation', $operation)
        ->condition('state', 'pending')->execute()) {
        throw new \DomainException('Label requires review. Do not retry.');
      }
      try {
        $this->log($sale, $context['seller'], $operation, $fields['state'], $fields['state'] === 'purchased' ? $cost : NULL);
        unset($transaction);
      }
      catch (\Throwable $e) {
        $transaction->rollBack();
        throw $e;
      }
    }
    finally {
      $orders->releaseLock($sale);
    }
  }

  public function external(): bool {
    return $this->provider instanceof EasyPostProvider;
  }

  public function canBuy(): bool {
    return !$this->external() || $this->provider->purchasing();
  }

  public function canRefund(): bool {
    return $this->external() && $this->provider->refunds();
  }

  private function log(int $sale, int $seller, string $operation, string $stage, ?int $expense): void {
    $this->db->insert('marketplace_label_entry')->fields([
      'operation' => $operation, 'stage' => $stage, 'provider' => $this->external() ? 'easypost_test' : 'local',
      'order_id' => $sale, 'seller_id' => $seller, 'actor' => $this->actor->id(),
      'expense' => $expense, 'created' => $this->clock->getCurrentTime(),
    ])->execute();
  }

  /** Explicit submission claims the operation once. Later checks use GET only. */
  public function refund(int $sale, int $parcel, string $operation, bool $submit): void {
    $seller = $this->authorize($sale, $parcel);
    if (!$this->external() || ($submit && !$this->canRefund())) {
      throw new \DomainException('Sandbox refund service unavailable.');
    }
    $orders = $this->entities->getStorage('commerce_order');
    $orders->loadForUpdate($sale);
    try {
      $row = $this->record($sale, $parcel);
      if (!$row || !$row['remote_id'] || $row['operation'] !== $operation) {
        throw new \DomainException('Reload this label before continuing.');
      }
      $state = $row['state'];
      if ($submit) {
        $this->context($sale, $parcel);
        if ($state !== 'purchased' || !in_array($row['tracking_status'], ['', 'unknown', 'pre_transit'], TRUE)) {
          throw new \DomainException('Only an unused, undispatched label may be submitted.');
        }
        $this->transition($row, $seller, $sale, 'refund_requested');
        $row['state'] = 'refund_requested';
      }
      elseif (!in_array($state, ['refund_requested', 'refund_pending', 'refund_uncertain'], TRUE)) {
        throw new \DomainException('No open refund request.');
      }
      try {
        $next = $this->provider->refundStatus($row['remote_id'], $operation, $submit);
      }
      catch (\Throwable) {
        if (!$submit) {
          throw new \DomainException('Unable to refresh the provider observation.');
        }
        $next = 'refund_uncertain';
      }
      if ($next !== $row['state'] && !(!$submit && $next === 'refund_uncertain')) {
        $this->transition($row, $seller, $sale, $next);
      }
    }
    finally {
      $orders->releaseLock($sale);
    }
  }

  private function transition(array $row, int $seller, int $sale, string $next): void {
    $transaction = $this->db->startTransaction();
    try {
      $update = $this->db->update('marketplace_label')->fields([
        'state' => $next, 'changed' => $this->clock->getCurrentTime(),
      ])->condition('operation', $row['operation'])->condition('state', $row['state']);
      if ($next === 'refund_requested') {
        $update->condition('tracking_status', ['', 'unknown', 'pre_transit'], 'IN');
      }
      if (!$update->execute()) {
        throw new \DomainException('Label status changed. Review the current record.');
      }
      $this->log($sale, $seller, $row['operation'], $next, $next === 'refunded' ? -(int) $row['cost'] : NULL);
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      throw $e;
    }
  }

  public function document(int $sale, int $parcel): string {
    $seller = $this->authorize($sale, $parcel);
    $pdf = $this->db->select('marketplace_label', 'l')->fields('l', ['pdf'])
      ->condition('order_id', $sale)->condition('parcel', $parcel)->condition('seller_id', $seller)
      ->condition('state', ['purchased', 'refund_rejected'], 'IN')->execute()->fetchField();
    if (!$pdf) {
      throw new AccessDeniedHttpException();
    }
    return $pdf;
  }

}
