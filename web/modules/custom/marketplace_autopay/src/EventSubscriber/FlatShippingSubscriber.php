<?php

declare(strict_types=1);

namespace Drupal\marketplace_autopay\EventSubscriber;

use Drupal\Core\Database\Connection;
use Drupal\commerce_price\Price;
use Drupal\commerce_shipping\Event\ShippingEvents;
use Drupal\commerce_shipping\Event\ShippingRatesEvent;
use Drupal\commerce_shipping\ShippingRate;
use Drupal\marketplace_autopay\Service\BidEstimate;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Applies seller flat shipping in Commerce checkout and order preparation.
 */
final class FlatShippingSubscriber implements EventSubscriberInterface {

  public function __construct(private readonly Connection $database) {}

  public static function getSubscribedEvents(): array {
    return [ShippingEvents::SHIPPING_RATES => ['rates', -100]];
  }

  public function rates(ShippingRatesEvent $event): void {
    $shipment = $event->getShipment();
    $order = $shipment->getOrder();
    if (!$order || $order->bundle() !== 'auction_order') {
      return;
    }
    $query = $this->database->select('marketplace_order_settlement', 'm');
    $query->join('marketplace_auction_settlement', 's', 's.id = m.settlement_id');
    $query->join('marketplace_auction', 'a', 'a.id = s.auction_id');
    $terms = $query->fields('a', ['flat_shipping_cents', 'shipping_destinations', 'excluded_us_regions'])
      ->condition('m.order_id', $order->id())->execute()->fetchAssoc();
    if (!$terms || $terms['flat_shipping_cents'] === NULL) {
      return;
    }
    $country = $shipment->getShippingProfile()?->get('address')->country_code;
    $countries = array_column($order->getStore()->get('shipping_countries')->getValue(), 'value');
    $method = $event->getShippingMethod();
    $rates = [];
    if ($method->getPlugin()->getPluginId() === 'flat_rate'
      && (!$countries || in_array($country, $countries, TRUE))
      && \Drupal\marketplace_auction\ValueObject\ShippingSpecification::servesRegion(
        $terms['excluded_us_regions'], $country, $shipment->getShippingProfile()?->get('address')->administrative_area)
      && in_array($country, explode(',', (string) $terms['shipping_destinations']), TRUE)) {
      foreach ($event->getRates() as $rate) {
        $rates[] = new ShippingRate([
          'shipping_method_id' => $method->id(), 'service' => $rate->getService(),
          'amount' => new Price(BidEstimate::dollars((int) $terms['flat_shipping_cents']), 'USD'),
        ]);
      }
    }
    $event->setRates($rates);
  }

}
