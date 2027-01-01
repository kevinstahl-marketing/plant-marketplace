<?php

declare(strict_types=1);

namespace Drupal\marketplace_order\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\marketplace_auction\ValueObject\ShippingSpecification;
use Drupal\marketplace_order\Service\SellerSales;
use Symfony\Component\DependencyInjection\ContainerInterface;

final class SharedDispatchForm extends FormBase {

  public function __construct(private readonly SellerSales $sales) {}

  public static function create(ContainerInterface $container): static {
    return new static($container->get('marketplace_order.sales'));
  }

  public function getFormId(): string {
    return 'marketplace_order_shared_dispatch';
  }

  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form['#cache']['max-age'] = 0;
    $groups = [];
    foreach ($this->sales->orders($this->currentUser(), 'fulfillment') as $order) {
      $key = $this->sales->packingKey($this->currentUser(), $order);
      if ($key) {
        $groups[$key][] = (int) $order->id();
      }
    }
    $form['intro'] = ['#plain_text' => $this->t('Matching paid sales on this page settled in the last @hours hours. Use one group only. Review destinations on the sales pages before packing. Each order keeps its original charges.', ['@hours' => $this->sales->packingHours()])];
    $form['pager'] = ['#type' => 'pager', '#weight' => 100];
    $options = [];
    $number = 0;
    foreach ($groups as $group) {
      if (count($group) > 1) {
        $number++;
        foreach ($group as $id) {
          $options[$id] = $this->t('Group @group · Order @id', ['@group' => $number, '@id' => $id]);
        }
      }
    }
    if (!$options) {
      $form['empty'] = ['#markup' => '<p>' . $this->t('No matching sales on this page. You can still dispatch eligible sales individually.') . '</p>'];
      return $form;
    }
    $form['orders'] = ['#type' => 'checkboxes', '#title' => $this->t('Orders in this package'), '#options' => $options, '#required' => TRUE];
    foreach (['lb' => $this->t('Pounds'), 'oz' => $this->t('Additional ounces'), 'length' => $this->t('Length (in)'), 'width' => $this->t('Width (in)'), 'height' => $this->t('Height (in)')] as $name => $label) {
      $form[$name] = ['#type' => 'number', '#title' => $label, '#required' => TRUE, '#min' => 0, '#step' => 0.01];
    }
    $form['carrier'] = ['#type' => 'select', '#title' => $this->t('Carrier'), '#options' => $this->sales->carriers(), '#required' => TRUE];
    $form['tracking'] = ['#type' => 'textfield', '#title' => $this->t('Shared tracking number'), '#required' => TRUE];
    $form['confirm'] = ['#type' => 'checkbox', '#title' => $this->t('I handed these orders to the carrier in one externally labelled package.'), '#required' => TRUE];
    $form['submit'] = ['#type' => 'submit', '#value' => $this->t('Mark selected orders shipped')];
    return $form;
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    try {
      $box = ShippingSpecification::fromImperial((float) $form_state->getValue('lb'), (float) $form_state->getValue('oz'),
        (float) $form_state->getValue('length'), (float) $form_state->getValue('width'), (float) $form_state->getValue('height'), 1);
      $ids = array_map('intval', array_filter($form_state->getValue('orders', [])));
      $this->sales->dispatchTogether($this->currentUser(), $ids, $form_state->getValue('carrier'), $form_state->getValue('tracking'), $box);
    }
    catch (\Drupal\Core\Entity\EntityStorageException $e) {
      $this->messenger()->addError($this->t('An order was busy or could not be saved. Review the current shipments before continuing.'));
      $form_state->setRedirect('marketplace_order.sales');
      return;
    }
    catch (\DomainException $e) {
      $this->messenger()->addError($this->t('Check package measurements, carrier, tracking and selected group. Select two to ten eligible orders in one group.'));
      $form_state->setRebuild();
      return;
    }
    $this->messenger()->addStatus($this->t('Shared tracking saved for the selected orders.'));
    $form_state->setRedirect('marketplace_order.sales');
  }

}
