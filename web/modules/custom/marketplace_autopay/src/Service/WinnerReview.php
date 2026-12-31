<?php

declare(strict_types=1);

namespace Drupal\marketplace_autopay\Service;

use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_order\OrderRefreshInterface;
use Drupal\commerce_shipping\ShipmentManagerInterface;
use Drupal\commerce_shipping\ShippingOrderManagerInterface;
use Drupal\marketplace_finance\Service\OrderPaymentAllocationResolver;

/**
 * Revalidates a win against its accepted bid, shipment and Commerce allocation.
 */
final class WinnerReview {

  public function __construct(
    private readonly Connection $db,
    private readonly EntityTypeManagerInterface $entities,
    private readonly ShippingOrderManagerInterface $shipping,
    private readonly ShipmentManagerInterface $rates,
    private readonly OrderRefreshInterface $refresh,
    private readonly OrderPaymentAllocationResolver $allocations,
    private readonly BuyerEnrollment $buyers,
  ) {}

  public function authorization(OrderInterface $order): array {
    $query = $this->db->select('marketplace_autopay_review', 'r');
    $query->join('marketplace_order_settlement', 'm', 'm.settlement_id = r.settlement_id AND m.order_id = r.order_id');
    $query->join('marketplace_auction_settlement', 's', 's.id = m.settlement_id');
    $query->join('marketplace_autopay_bid_terms', 't', 't.id = r.terms_id AND t.auction_id = s.auction_id AND t.uid = s.winner_id');
    $query->join('marketplace_autopay_consent', 'c', 'c.id = t.consent_id AND c.uid = s.winner_id');
    $query->join('marketplace_finance_transaction', 'f', 'f.order_id = m.order_id AND f.settlement_id = s.id AND f.buyer_id = s.winner_id AND f.merchandise_amount = s.final_price AND f.seller_id = s.seller_profile_id AND f.auction_id = s.auction_id AND f.currency = s.currency');
    $row = $query->fields('r', ['window_minutes', 'review_until'])->fields('c')->fields('t', ['quote'])->fields('s', ['auction_id', 'final_price'])
      ->condition('r.order_id', $order->id())->condition('s.winner_id', $order->getCustomerId())
      ->condition('s.outcome', 'sold')->condition('s.currency', 'USD')->condition('c.status', 'active')->execute()->fetchAssoc();
    if (!$row || $order->bundle() !== 'auction_order' || $order->getState()->getId() !== 'draft'
      || !$order->getCustomer()?->isActive() || !$order->getCustomer()->hasPermission('place marketplace bids')
      || !$order->getStore()?->isPublished()
      || $row['terms'] !== BuyerEnrollment::TERMS) {
      throw new \DomainException('Winning payment authorization requires buyer review.');
    }
    $quote = json_decode($row['quote'], TRUE, flags: JSON_THROW_ON_ERROR);
    $this->buyers->assertCurrentDestination($order->getCustomer(), $order->getStore()->uuid(), $row, $quote);
    $profile = $this->entities->getStorage('profile')->loadUnchanged($row['profile_id']);
    $country = $quote['destination']['country_code'];
    $auction = $this->entities->getStorage('marketplace_auction')->loadUnchanged($row['auction_id']);
    $countries = array_column($order->getStore()->get('shipping_countries')->getValue(), 'value');
    if ($quote['automatic'] !== TRUE || $quote['consent_id'] !== (int) $row['id']
      || $quote['uid'] !== (int) $row['uid'] || $quote['auction_id'] !== (int) $row['auction_id']
      || $quote['review_minutes'] !== (int) $row['window_minutes'] || $quote['review_minutes'] < 1
      || !$profile || !$profile->isPublished()
      || (int) $profile->getOwnerId() !== (int) $row['uid'] || $profile->get('address')->isEmpty()
      || count($profile->get('address')->validate()) || !$auction || !$auction->hasEligibleSeller()
      || $auction->get('status')->value !== 'closed'
      || (int) $auction->get('handling_days')->value !== $quote['handling_days']
      || !in_array($country, explode(',', (string) $auction->get('shipping_destinations')->value), TRUE)
      || !\Drupal\marketplace_auction\ValueObject\ShippingSpecification::servesRegion(
        $auction->get('excluded_us_regions')->value, $country, $quote['destination']['administrative_area'] ?? NULL)
      || ($countries && !in_array($country, $countries, TRUE))
      || $auction->get('flat_shipping_cents')->isEmpty() || (int) $auction->get('flat_shipping_cents')->value > $quote['shipping']) {
      throw new \DomainException('Shipping eligibility requires buyer review.');
    }
    $address = BuyerEnrollment::addressValues($profile->get('address')->first()->getValue());
    if ($address !== $quote['destination'] || !hash_equals($row['address_hash'], hash('sha256', json_encode($address, JSON_THROW_ON_ERROR)))) {
      throw new \DomainException('Shipping address requires renewed authorization.');
    }
    $billing = $this->entities->getStorage('profile')->loadUnchanged($row['billing_profile_id']);
    if (!$billing || $billing->bundle() !== 'customer' || !$billing->isPublished()
      || (int) $billing->getOwnerId() !== (int) $row['uid'] || $billing->get('address')->isEmpty()
      || count($billing->get('address')->validate())) {
      throw new \DomainException('Billing profile requires review.');
    }
    $billingAddress = BuyerEnrollment::addressValues($billing->get('address')->first()->getValue());
    if ($billingAddress !== ($quote['billing'] ?? NULL)
      || !hash_equals($row['billing_hash'], hash('sha256', json_encode($billingAddress, JSON_THROW_ON_ERROR)))) {
      throw new \DomainException('Billing address requires renewed authorization.');
    }
    $row['quote'] = $quote;
    return $row;
  }

  /**
   * Prepares one order-owned parcel and refreshes shipping and taxes.
   *
   * Caller holds the Commerce order lock and a database transaction.
   */
  public function price(OrderInterface $order, array $auth, bool $initial, bool $reserved = FALSE): void {
    $before = $reserved ? $this->allocations->resolve($order) : NULL;
    $quote = $auth['quote'];
    if ($initial && !$order->getBillingProfile()) {
      $billing = $this->entities->getStorage('profile')->create([
        'type' => 'customer', 'uid' => 0, 'address' => $quote['billing'],
      ]);
      $billing->save();
      $order->setBillingProfile($billing);
    }
    if ($initial && $order->get('shipments')->isEmpty()) {
      if ($this->entities->getStorage('commerce_shipment')->loadByProperties(['order_id' => $order->id()])) {
        throw new \DomainException('Shipment references require review.');
      }
      $profile = $this->shipping->createProfile($order, ['address' => $quote['destination']]);
      if (count($profile->get('address')->validate())) {
        throw new \DomainException('Shipping profile requires review.');
      }
      $profile->save();
      $parcels = $this->shipping->pack($order, $profile);
      if (count($parcels) !== 1) {
        throw new \DomainException('Only single-parcel auction wins are eligible.');
      }
      $shipment = reset($parcels);
      $rates = $this->rates->calculateRates($shipment);
      if (count($rates) !== 1) {
        throw new \DomainException('One eligible flat shipping rate is required.');
      }
      $this->rates->applyRate($shipment, reset($rates));
      $shipment->save();
      $order->set('shipments', [$shipment]);
    }
    $this->refresh->refresh($order);
    $order->recalculateTotalPrice();
    $this->assertPriced($order, $auth);
    if ($before && $this->allocations->resolve($order) != $before) {
      throw new \DomainException('A reserved payment needs review after repricing.');
    }
    $order->setRefreshState(OrderInterface::REFRESH_SKIP);
    $order->save();
  }

  public function assertPriced(OrderInterface $order, array $auth): void {
    $quote = $auth['quote'];
    $shipment = $order->get('shipments')->entity;
    if ($order->get('shipments')->count() !== 1 || !$shipment || (int) $shipment->getOrderId() !== (int) $order->id()
      || !$shipment->getAmount() || !$shipment->getShippingProfile()) {
      throw new \DomainException('The shipment must be reviewed.');
    }
    $address = BuyerEnrollment::addressValues($shipment->getShippingProfile()->get('address')->first()?->getValue() ?? []);
    if ($address !== $quote['destination']) {
      throw new \DomainException('The reviewed destination changed.');
    }
    $billing = BuyerEnrollment::addressValues($order->getBillingProfile()?->get('address')->first()?->getValue() ?? []);
    if ($billing !== $quote['billing']) {
      throw new \DomainException('The reviewed billing address changed.');
    }
    $this->assertTaxCalculated($order, $quote);
    $allocation = $this->assertShipping($order);
    if ($allocation->merchandise !== (int) $auth['final_price']
      || !BidEstimate::covers($quote, $allocation->merchandise, $allocation->shipping, $allocation->tax)) {
      throw new \DomainException('The final charges exceed the accepted bid terms.');
    }
  }

  /**
   * Verify the single selected rate for automatic and recovery payments alike.
   */
  public function assertShipping(OrderInterface $order): \Drupal\marketplace_finance\ValueObject\PaymentAllocation {
    $shipment = $order->get('shipments')->entity;
    if ($order->get('shipments')->count() !== 1 || !$shipment || (int) $shipment->getOrderId() !== (int) $order->id()
      || !$shipment->getAmount() || !$shipment->getShippingProfile()) {
      throw new \DomainException('The shipment must be reviewed.');
    }
    $rates = $this->rates->calculateRates($shipment);
    $rate = reset($rates);
    $allocation = $this->allocations->resolve($order);
    if (count($rates) !== 1 || !$rate->getAmount()->equals($shipment->getAmount())
      || (int) $rate->getShippingMethodId() !== $shipment->getShippingMethodId()
      || $rate->getService()->getId() !== $shipment->getShippingService()
      || !$shipment->getAmount()->equals(new \Drupal\commerce_price\Price(BidEstimate::dollars($allocation->shipping), 'USD'))) {
      throw new \DomainException('The shipping service changed.');
    }
    return $allocation;
  }

  /**
   * Requires evidence from the configured Commerce destination tax type.
   */
  public function assertTaxCalculated(OrderInterface $order, array $quote): void {
    $id = $quote['tax_type'] ?? '';
    $type = $id ? $this->entities->getStorage('commerce_tax_type')->load($id) : NULL;
    if (!$type || !$type->status() || !$type->applies($order) || !$type->getPlugin()->applies($order)) {
      throw new \DomainException('Destination tax calculation is unavailable.');
    }
    foreach ($order->collectAdjustments(['tax']) as $tax) {
      if (!$tax->isIncluded() && str_starts_with((string) $tax->getSourceId(), $id . '|')) {
        return;
      }
    }
    throw new \DomainException('A destination tax result is required, including for a zero rate.');
  }

}
