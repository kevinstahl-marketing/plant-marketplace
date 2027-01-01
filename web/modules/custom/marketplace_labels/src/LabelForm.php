<?php

declare(strict_types=1);

namespace Drupal\marketplace_labels;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\Core\Link;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Response;

final class LabelForm extends FormBase {

  public function __construct(private readonly LabelManager $labels, private readonly PackagePresets $packages) {}

  public static function create(ContainerInterface $container): static {
    return new static($container->get('marketplace_labels.manager'), $container->get('marketplace_labels.packages'));
  }

  public function getFormId(): string {
    return 'marketplace_labels_prepare';
  }

  public function buildForm(array $form, FormStateInterface $form_state, ?string $sale = NULL, ?string $parcel = NULL): array {
    $row = $this->labels->record((int) $sale, (int) $parcel);
    $form_state->set('ids', [(int) $sale, (int) $parcel]);
    $form['#cache']['max-age'] = 0;
    $form['back'] = ['#type' => 'link', '#title' => $this->t('Back to sale and dispatch'), '#url' => Url::fromRoute('marketplace_order.sale', compact('sale'))];
    $form['notice'] = ['#type' => 'item', '#markup' => $this->t('Simulation only. No postage or fees. Use actual carrier tracking when you dispatch the parcel.')];
    if ($row && $row['state'] !== 'quoted') {
      if ($row['remote_id'] && $this->labels->external()) {
        $form['operation'] = ['#type' => 'hidden', '#default_value' => $row['operation']];
        if ($row['state'] === 'purchased' && $this->labels->canRefund()) {
          $form['unused'] = ['#type' => 'checkbox', '#title' => $this->t('I confirm this unused test label should be voided. This does not refund the buyer.')];
          $form['refund'] = ['#type' => 'submit', '#value' => $this->t('Request EasyPost test label refund'), '#action' => 'refund'];
        }
        if (in_array($row['state'], ['refund_requested', 'refund_pending', 'refund_uncertain'], TRUE)) {
          $form['refresh'] = ['#type' => 'submit', '#value' => $this->t('Check label refund status'), '#action' => 'refresh'];
        }
      }
      if ($row['state'] === 'refunded') {
        $form['status'] = ['#plain_text' => $this->t('Sandbox postage refunded. This label can no longer be used.')];
        return $form;
      }
      if (!in_array($row['state'], ['purchased', 'refund_rejected'], TRUE)) {
        $form['review'] = ['#plain_text' => $this->t('Label status is @state. Contact support for review. Do not repeat this request.', ['@state' => $row['state']])];
        return $form;
      }
      $items = [
        $this->t('Sandbox @service · @tracking', ['@service' => $row['service'], '@tracking' => $row['tracking']]),
        $this->t('Simulated label cost USD @amount', ['@amount' => number_format($row['cost'] / 100, 2)]),
      ];
      if ($row['tracking_status']) {
        $items[] = $this->t('Sandbox tracking update · @status', ['@status' => $row['tracking_status']]);
      }
      if ($row['state'] === 'refund_rejected') {
        $items[] = $this->t('The provider rejected this label refund.');
      }
      if ($row['collected'] !== NULL) {
        $items[] = $this->t('Shipment rate USD @rate · difference USD @difference', [
          '@rate' => number_format($row['collected'] / 100, 2),
          '@difference' => number_format(($row['collected'] - $row['cost']) / 100, 2),
        ]);
      }
      $form['summary'] = ['#theme' => 'item_list', '#items' => $items];
      $form['download'] = ['#type' => 'link', '#title' => $this->t('Download or reprint PDF'), '#url' => Url::fromRoute('marketplace_labels.download', compact('sale', 'parcel'))];
      return $form;
    }
    if ($this->labels->external()) {
      $form['notice']['#markup'] = $this->t('EasyPost test mode. Use synthetic orders only. Comparing rates sends the origin and destination to EasyPost. Test labels cannot be mailed.');
      $form['origin'] = ['#type' => 'link', '#title' => $this->t('Manage ship-from address'), '#url' => Url::fromRoute('marketplace_labels.origin')];
    }
    if ($row) {
      $p = $row['quote']['package'];
      $form['dimensions'] = ['#plain_text' => $this->t('@g g · @l × @w × @h mm', [
        '@g' => $p['package_weight_g'], '@l' => $p['package_length_mm'], '@w' => $p['package_width_mm'], '@h' => $p['package_height_mm'],
      ])];
      $form['operation'] = ['#type' => 'hidden', '#default_value' => $row['operation']];
      $options = [];
      foreach ($row['quote']['rates'] as $service => $cost) {
        $options[$service] = $this->t('@service · USD @cost', ['@service' => $service, '@cost' => number_format($cost / 100, 2)]);
      }
      $form['service'] = ['#type' => 'radios', '#title' => $this->t('Select a simulation rate'), '#options' => $options];
      $form['expiry'] = ['#plain_text' => $this->t('Valid until @time UTC', ['@time' => gmdate('Y-m-d H:i:s', (int) $row['expires'])])];
      $form['confirm'] = ['#type' => 'checkbox', '#title' => $this->t('I confirm the package and selected rate for this simulation.')];
      if ($this->labels->canBuy() && $this->labels->external() === isset($row['remote_id'])) {
        $form['buy'] = ['#type' => 'submit', '#value' => $this->labels->external() ? $this->t('Confirm EasyPost test purchase') : $this->t('Confirm simulated label purchase'), '#action' => 'buy'];
      }
      else {
        unset($form['confirm']);
        $form['disabled'] = ['#plain_text' => $this->t('Purchasing is disabled or the provider changed. Review settings and request new rates.')];
      }
    }
    $form['measurements'] = ['#type' => 'fieldset', '#title' => $this->t('Package including packing material')];
    $presets = $this->packages->load();
    $slot = $this->getRequest()->query->getInt('package', 1);
    $links = [Link::createFromRoute($this->t('Manage saved packages'), 'marketplace_labels.packages', [], [
      'query' => ['destination' => Url::fromRoute('marketplace_labels.prepare', compact('sale', 'parcel'))->toString()],
    ])];
    foreach ($presets as $number => $preset) {
      $links[] = Link::createFromRoute($this->t('Use @name', ['@name' => $preset['name']]), 'marketplace_labels.prepare', compact('sale', 'parcel'), [
        'query' => ['package' => $number],
      ]);
    }
    $form['measurements']['presets'] = ['#theme' => 'item_list', '#items' => $links];
    $form['measurements'] += PackageForm::fields($presets[$slot] ?? []);
    if ($row) {
      $form['measurements']['#description'] = $this->t('Compare new rates to apply changes. The selection above applies to the previously quoted package.');
    }
    $form['quote'] = ['#type' => 'submit', '#value' => $this->t('Compare new rates'), '#action' => 'quote'];
    return $form;
  }

  public function validateForm(array &$form, FormStateInterface $form_state): void {
    $action = $form_state->getTriggeringElement()['#action'] ?? '';
    if (in_array($action, ['refund', 'refresh'], TRUE)) {
      if ($action === 'refund' && !$form_state->getValue('unused')) {
        $form_state->setErrorByName('unused', $this->t('Confirm the label is unused.'));
      }
      return;
    }
    if ($action === 'buy') {
      if (!$form_state->getValue('confirm')) {
        $form_state->setErrorByName('confirm', $this->t('Confirm the package and rate before continuing.'));
      }
      if (!$form_state->getValue('service') || !$form_state->getValue('operation')) {
        $form_state->setErrorByName('service', $this->t('Choose a service to confirm.'));
      }
      return;
    }
    try {
      $form_state->set('package', PackagePresets::specification($form_state->getValues()));
    }
    catch (\DomainException) {
      $form_state->setErrorByName('measurements', $this->t('Enter a positive weight up to 110 lb, under 16 extra ounces and three positive dimensions up to 118 inches.'));
    }
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    [$sale, $parcel] = $form_state->get('ids');
    try {
      $action = $form_state->getTriggeringElement()['#action'];
      if (in_array($action, ['refund', 'refresh'], TRUE)) {
        $this->labels->refund($sale, $parcel, (string) $form_state->getValue('operation'), $action === 'refund');
      }
      elseif ($action === 'buy') {
        $this->labels->purchase($sale, $parcel, (string) $form_state->getValue('operation'), (string) $form_state->getValue('service'));
      }
      else {
        $this->labels->quote($sale, $parcel, $form_state->get('package'));
      }
    }
    catch (\DomainException $e) {
      $this->messenger()->addError($this->t('@message', ['@message' => $e->getMessage()]));
    }
    $form_state->setRedirect('marketplace_labels.prepare', compact('sale', 'parcel'));
  }

  public function download(string $sale, string $parcel): Response {
    return new Response($this->labels->document((int) $sale, (int) $parcel), 200, [
      'Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="sandbox-label.pdf"',
      'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
    ]);
  }

}
