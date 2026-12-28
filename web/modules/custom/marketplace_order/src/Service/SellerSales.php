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
    $tracking = trim($tracking);
    if (!isset($this->carriers()[$carrier]) || $tracking === '' || mb_strlen($tracking) > 255 || preg_match('/[[:cntrl:]<>]/u', $tracking)) {
      throw new \DomainException('Select an available carrier and enter a valid tracking number.');
    }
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

}
