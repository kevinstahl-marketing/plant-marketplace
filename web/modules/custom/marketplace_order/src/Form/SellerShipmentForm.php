<?php

declare(strict_types=1);

namespace Drupal\marketplace_order\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\commerce_order\Entity\Order;
use Drupal\marketplace_order\Service\FulfillmentGuard;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

final class SellerShipmentForm extends FormBase {

  public function getFormId(): string {
    return 'marketplace_order_seller_shipment';
  }

  public function buildForm(array $form, FormStateInterface $form_state, ?string $sale = NULL): array {
    $sales = \Drupal::service('marketplace_order.sales');
    if (!$sales->owns($this->currentUser(), (int) $sale)) {
      throw new AccessDeniedHttpException();
    }
    $order = Order::load($sale);
    $form_state->set('sale', (int) $sale);
    $form['#cache']['max-age'] = 0;
    $form['summary'] = ['#theme' => 'item_list', '#items' => [
      $this->t('Order @id', ['@id' => $sale]),
      FulfillmentGuard::paid($order) ? $this->t('Paid') : ($order->isPaid() ? $this->t('Payment verification pending') : $this->t('Unpaid')),
      $order->getState()->getLabel(),
    ]];
    foreach ($order->getItems() as $item) {
      $form['items'][] = ['#plain_text' => $item->getTitle()];
    }
    $options = [];
    $shipments = $order->hasField('shipments') ? $order->get('shipments')->referencedEntities() : [];
    foreach ($shipments as $shipment) {
      if ((int) $shipment->getOrderId() !== (int) $sale) {
        throw new AccessDeniedHttpException();
      }
      $id = $shipment->id();
      $form['parcels'][$id] = ['#type' => 'details', '#open' => TRUE, '#title' => $shipment->label()];
      $form['parcels'][$id]['status'] = ['#theme' => 'item_list', '#items' => array_filter([
        $shipment->getData('marketplace_shared_box') ? $this->t('Shared package') : NULL,
        $shipment->getState()->getLabel(), $shipment->getData('marketplace_carrier'), $shipment->getTrackingCode(),
      ])];
      if ($sales->canShip($order)) {
        $profile = $shipment->getShippingProfile();
        if ($profile && $profile->hasField('address')) {
          $form['parcels'][$id]['destination'] = $profile->get('address')->view(['label' => 'hidden', 'type' => 'address_default']);
        }
        if (in_array($shipment->getState()->getId(), ['ready', 'draft'], TRUE)) {
          $options[$id] = $shipment->label();
        }
      }
    }
    if (!$sales->canShip($order)) {
      return $form;
    }
    if ($order->get('shipments')->isEmpty()) {
      $options[0] = $this->t('New shipment');
      $form['address'] = [
        '#type' => 'address', '#title' => $this->t('Confirmed shipping address'), '#required' => TRUE,
        '#available_countries' => array_column($order->getStore()->get('shipping_countries')->getValue(), 'value'),
      ];
    }
    if ($options) {
      $form['parcel'] = ['#type' => 'select', '#title' => $this->t('Shipment'), '#options' => $options, '#required' => TRUE];
      $form['carrier'] = ['#type' => 'select', '#title' => $this->t('Carrier'), '#options' => $sales->carriers(), '#required' => TRUE];
      $form['tracking'] = ['#type' => 'textfield', '#title' => $this->t('Tracking number'), '#maxlength' => 255, '#required' => TRUE];
      $form['submit'] = ['#type' => 'submit', '#value' => $this->t('Mark as shipped')];
    }
    return $form;
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $id = $form_state->get('sale');
    try {
      \Drupal::service('marketplace_order.sales')->dispatch(
        $this->currentUser(), $id, (int) $form_state->getValue('parcel'),
        (string) $form_state->getValue('carrier'), (string) $form_state->getValue('tracking'),
        $form_state->getValue('address') ?? [],
      );
      $this->messenger()->addStatus($this->t('Shipment recorded.'));
    }
    catch (\DomainException $e) {
      $this->messenger()->addError($this->t('@message', ['@message' => $e->getMessage()]));
    }
    $form_state->setRedirect('marketplace_order.sale', ['sale' => $id]);
  }

}
