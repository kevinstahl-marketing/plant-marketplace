<?php

declare(strict_types=1);

namespace Drupal\marketplace_order\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\PagerSelectExtender;
use Drupal\Core\Database\Query\SelectInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_shipping\ShippingOrderManagerInterface;
use Drupal\marketplace_auction\ValueObject\ShippingSpecification;
use Drupal\commerce_shipping\Entity\ShipmentInterface;
use Drupal\marketplace_auction\Entity\AuctionSettlement;
use Drupal\marketplace_seller\Service\SellerManager;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

final class SellerSales {

  public function __construct(
    private readonly Connection $database,
    private readonly EntityTypeManagerInterface $entities,
    private readonly SellerManager $sellers,
    private readonly ConfigFactoryInterface $config,
    private readonly ShippingOrderManagerInterface $shipping,
  ) {}

  public function sellerId(AccountInterface $actor): ?int {
    if (!$actor->isAuthenticated() || !$actor->hasPermission('manage own marketplace sales')) {
      return NULL;
    }
    $seller = $this->sellers->getActiveSellerForUser((int) $actor->id());
    return $seller ? (int) $seller->id() : NULL;
  }

  private function salesQuery(int $sellerId): SelectInterface {
    $query = $this->database->select('marketplace_order_settlement', 'm');
    $query->join('marketplace_auction_settlement', 's', 'm.settlement_id = s.id');
    $query->join('commerce_order', 'o', 'm.order_id = o.order_id AND o.uid = s.winner_id');
    return $query->fields('m', ['order_id'])
      ->condition('s.outcome', AuctionSettlement::OUTCOME_SOLD)
      ->condition('s.seller_profile_id', $sellerId)
      ->condition('o.type', 'auction_order');
  }

  public function owns(AccountInterface $actor, int $id): bool {
    $sellerId = $this->sellerId($actor);
    return $sellerId && $this->salesQuery($sellerId)->condition('m.order_id', $id)->execute()->fetchField();
  }

  public function orders(AccountInterface $actor, ?string $state = NULL): array {
    $sellerId = $this->sellerId($actor);
    if (!$sellerId) {
      throw new AccessDeniedHttpException();
    }
    $query = $this->salesQuery($sellerId);
    if ($state !== NULL) {
      $query->condition('o.state', $state);
    }
    $ids = $query->extend(PagerSelectExtender::class)
      ->orderBy('m.order_id', 'DESC')->limit(25)->execute()->fetchCol();
    return $this->entities->getStorage('commerce_order')->loadMultiple($ids);
  }

  public function carriers(): array {
    $names = $this->config->get('marketplace_order.fulfillment')->get('carriers') ?? [];
    return array_combine($names, $names);
  }

  public function canShip(OrderInterface $order): bool {
    return $order->hasField('shipments') && $order->getState()->getId() === 'fulfillment'
      && $order->getState()->isTransitionAllowed('fulfill');
  }

  /**
   * Dispatches one parcel, preserving the rated shipment and its charges.
   */
  public function dispatch(AccountInterface $actor, int $id, int $parcel, string $carrier, string $tracking, array $address = []): void {
    if (!$this->owns($actor, $id)) {
      throw new AccessDeniedHttpException();
    }
    $tracking = $this->validateTracking($carrier, $tracking);
    $storage = $this->entities->getStorage('commerce_order');
    $order = $storage->loadForUpdate($id);
    $transaction = $this->database->startTransaction();
    try {
      if (!$order || !$this->owns($actor, $id)) {
        throw new AccessDeniedHttpException();
      }
      if (!$this->canShip($order)) {
        throw new \DomainException('Only paid orders awaiting fulfillment can be shipped.');
      }
      $field = $order->get('shipments');
      $shipmentIds = array_column($field->getValue(), 'target_id');
      if ($shipmentIds) {
        $this->entities->getStorage('commerce_shipment')->resetCache($shipmentIds);
      }
      $shipments = $field->referencedEntities();
      if ($field->isEmpty() && $parcel === 0) {
        // Historical orders can lack a checkout shipment. Require an explicit
        // shipping destination and use the configured order packer.
        $countries = array_column($order->getStore()->get('shipping_countries')->getValue(), 'value');
        if (empty($address['country_code']) || ($countries && !in_array($address['country_code'], $countries, TRUE))) {
          throw new \DomainException('Enter a confirmed shipping address in an available country.');
        }
        $profile = $this->shipping->createProfile($order, ['address' => $address]);
        if (count($profile->get('address')->validate())) {
          throw new \DomainException('Check the confirmed shipping address.');
        }
        $shipments = $this->shipping->pack($order, $profile);
        if (count($shipments) !== 1) {
          throw new \DomainException('The order requires a packing review.');
        }
        // Recheck persisted shipments as well as the order references before
        // creating a parcel for an older order.
        if ($this->entities->getStorage('commerce_shipment')->getQuery()->accessCheck(FALSE)
          ->condition('order_id', $id)->count()->execute()) {
          throw new \DomainException('Existing shipment references require review.');
        }
        $profile->save();
        $shipment = reset($shipments);
        $shipment->setShippingProfile($profile);
        $shipment->save();
        $order->set('shipments', [$shipment]);
      }
      else {
        $shipment = NULL;
        foreach ($shipments as $candidate) {
          if ((int) $candidate->getOrderId() !== $id) {
            throw new \DomainException('Shipment ownership requires review.');
          }
          if ((int) $candidate->id() === $parcel) {
            $shipment = $candidate;
          }
        }
        if (!$shipment || count($shipments) !== $field->count()) {
          throw new \DomainException('The selected shipment is unavailable.');
        }
      }
      $this->ship($order, $shipment, $shipments, $carrier, $tracking);
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      $storage->resetCache([$id]);
      $this->entities->getStorage('commerce_shipment')->resetCache();
      throw $e;
    }
    finally {
      unset($transaction);
      $storage->releaseLock($id);
    }
  }


  public function packingHours(): int {
    $hours = \Drupal\Core\Site\Settings::get('marketplace_shared_packing_hours', 0);
    return is_int($hours) && $hours >= 1 && $hours <= 168 ? $hours : 0;
  }

  /**
   * Returns an opaque match key, never an address or a buyer identity.
   */
  public function packingKey(AccountInterface $actor, OrderInterface $order): ?string {
    $id = (int) $order->id();
    if (!$this->packingHours() || !$this->owns($actor, $id) || !$this->canShip($order)
      || !$order->getCustomerId() || $order->get('shipments')->count() !== 1
      || $order->getTotalPrice()->getCurrencyCode() !== 'USD') {
      return NULL;
    }
    $parcel = (int) $order->get('shipments')->target_id;
    $shipment = $this->entities->getStorage('commerce_shipment')->loadUnchanged($parcel);
    if (!$shipment || (int) $shipment->getOrderId() !== $id || $shipment->getTrackingCode()
      || !in_array($shipment->getState()->getId(), ['draft', 'ready'], TRUE)
      || ($this->database->schema()->tableExists('marketplace_label') &&
        $this->database->select('marketplace_label', 'l')->fields('l', ['parcel'])
          ->condition('parcel', $parcel)->condition('state', 'quoted', '<>')->execute()->fetchField())) {
      return NULL;
    }
    $query = $this->salesQuery($this->sellerId($actor));
    $query->join('marketplace_auction', 'a', 'a.id = s.auction_id');
    $terms = $query->fields('a', ['handling_days', 'shipping_destinations', 'excluded_us_regions', 'flat_shipping_cents'])
      ->condition('s.settled_at', time() - 3600 * $this->packingHours(), '>=')
      ->condition('m.order_id', $id)->execute()->fetchAssoc();
    $profile = $shipment->getShippingProfile();
    $address = $profile?->get('address')->first()?->getValue();
    $countries = array_column($order->getStore()->get('shipping_countries')->getValue(), 'value');
    if (!$terms || !$terms['handling_days'] || ($address['country_code'] ?? '') !== 'US'
      || ($countries && !in_array('US', $countries, TRUE)) || count($profile->get('address')->validate())
      || !ShippingSpecification::servesRegion($terms['excluded_us_regions'], 'US', $address['administrative_area'] ?? NULL)
      || ($terms['flat_shipping_cents'] !== NULL && !in_array('US', explode(',', (string) $terms['shipping_destinations']), TRUE))) {
      return NULL;
    }
    $normalized = [];
    foreach (['given_name', 'additional_name', 'family_name', 'organization', 'address_line1', 'address_line2', 'address_line3', 'dependent_locality', 'locality', 'administrative_area', 'postal_code'] as $part) {
      $normalized[] = mb_strtolower(preg_replace('/\s+/u', ' ', trim((string) ($address[$part] ?? ''))));
    }
    return hash('sha256', serialize([
      $order->getCustomerId(), $order->getStoreId(), $normalized, $terms['handling_days'],
      $terms['shipping_destinations'], $terms['excluded_us_regions'], $shipment->getShippingMethodId(),
      $shipment->getShippingService(),
    ]));
  }

  /**
   * Dispatch a single externally labelled box, retaining each rated shipment.
   */
  public function dispatchTogether(AccountInterface $actor, array $ids, string $carrier, string $tracking, ShippingSpecification $box): void {
    if (!$this->packingHours() || count($ids) < 2 || count($ids) > 10 || count(array_unique($ids)) !== count($ids)) {
      throw new \DomainException('Select two to ten different eligible sales.');
    }
    $tracking = $this->validateTracking($carrier, $tracking);
    foreach ($ids as $id) {
      if (!is_int($id) || !$this->owns($actor, $id)) {
        throw new AccessDeniedHttpException();
      }
    }
    sort($ids, SORT_NUMERIC);
    $storage = $this->entities->getStorage('commerce_order');
    $orders = [];
    try {
      foreach ($ids as $id) {
        $orders[$id] = $storage->loadForUpdate($id);
      }
      $transaction = $this->database->startTransaction();
      // The form may have read payment and address data before the locks.
      $this->entities->getStorage('commerce_payment')->resetCache();
      $this->entities->getStorage('profile')->resetCache();
      $key = NULL;
      foreach ($orders as $order) {
        $match = $order ? $this->packingKey($actor, $order) : NULL;
        if (!$match || ($key !== NULL && $key !== $match)) {
          throw new \DomainException('These sales no longer qualify for the same box. Review each sale.');
        }
        $key = $match;
      }
      $group = [
        'orders' => $ids, 'weight_g' => $box->weightGrams, 'length_mm' => $box->lengthMm,
        'width_mm' => $box->widthMm, 'height_mm' => $box->heightMm,
      ];
      foreach ($orders as $order) {
        $shipment = $order->get('shipments')->entity;
        $shipment->setData('marketplace_shared_box', $group);
        $this->ship($order, $shipment, [$shipment], $carrier, $tracking);
      }
    }
    catch (\Throwable $e) {
      if (isset($transaction)) {
        $transaction->rollBack();
      }
      $storage->resetCache($ids);
      $this->entities->getStorage('commerce_shipment')->resetCache();
      throw $e;
    }
    finally {
      unset($transaction);
      foreach (array_keys($orders) as $id) {
        $storage->releaseLock($id);
      }
    }
  }

  private function validateTracking(string $carrier, string $tracking): string {
    $tracking = trim($tracking);
    if (!isset($this->carriers()[$carrier]) || $tracking === '' || mb_strlen($tracking) > 255 || preg_match('/[[:cntrl:]<>]/u', $tracking)) {
      throw new \DomainException('Select an available carrier and enter a valid tracking number.');
    }
    return $tracking;
  }

  private function ship(OrderInterface $order, ShipmentInterface $shipment, array $shipments, string $carrier, string $tracking): void {
    if ($shipment->getState()->isTransitionAllowed('finalize')) {
      $shipment->getState()->applyTransitionById('finalize');
      $shipment->save();
    }
    if (!$shipment->getState()->isTransitionAllowed('ship')) {
      throw new \DomainException('This shipment cannot be dispatched.');
    }
    $shipment->setTrackingCode($tracking)->setData('marketplace_carrier', $carrier);
    $shipment->getState()->applyTransitionById('ship');
    $shipment->save();
    foreach ($shipments as $candidate) {
      if ($candidate->getState()->getId() !== 'shipped') {
        return;
      }
    }
    $order->getState()->applyTransitionById('fulfill');
    $order->save();
  }

}
