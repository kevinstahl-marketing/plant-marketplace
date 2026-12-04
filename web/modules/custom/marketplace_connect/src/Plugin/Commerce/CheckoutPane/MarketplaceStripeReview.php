<?php

declare(strict_types=1);

namespace Drupal\marketplace_connect\Plugin\Commerce\CheckoutPane;

use Drupal\commerce_stripe\Plugin\Commerce\CheckoutPane\StripeReview;
use Drupal\Core\Form\FormStateInterface;
use Drupal\marketplace_connect\Plugin\Commerce\PaymentGateway\MarketplaceStripeGateway;

/**
 * Protects marketplace payments before rendering Stripe checkout.
 */
final class MarketplaceStripeReview extends StripeReview {

  public function buildPaneForm(
    array $pane_form,
    FormStateInterface $form_state,
    array &$complete_form,
  ): array {
    $settings = \Drupal::config(
      'marketplace_connect.settings'
    );

    $gateway = $this->order
      ->get('payment_gateway')->entity;

    $plugin = $gateway?->getPlugin();

    $managed = $this->order->getData(
      'marketplace_payment_managed'
    ) === TRUE;

    $marketplaceOrder =
      $this->order->bundle() === 'auction_order' &&
      (
        $managed ||
        $settings->get('payment_routing_enabled') ||
        $plugin instanceof MarketplaceStripeGateway
      );

    if ($plugin instanceof MarketplaceStripeGateway && $this->order->bundle() !== 'auction_order') {
      return $this->blockMarketplacePayment($pane_form, $complete_form);
    }

    if (!$marketplaceOrder) {
      return parent::buildPaneForm(
        $pane_form,
        $form_state,
        $complete_form,
      );
    }

    if (
      !$settings->get('enabled') ||
      !$settings->get('payment_routing_enabled') ||
      $settings->get('mode') !== 'test' ||
      !$gateway ||
      !$gateway->status() ||
      !$plugin instanceof MarketplaceStripeGateway ||
      $plugin->getMode() !== 'test' ||
      !str_starts_with($plugin->getPublishableKey(), 'pk_test_') ||
      $gateway->id() !== $settings->get('gateway_id') ||
      !$this->order->get('payment_method')->isEmpty()
    ) {
      return $this->blockMarketplacePayment(
        $pane_form,
        $complete_form,
      );
    }

    // Preserve the native pane's submission behavior.
    if (
      (
        !empty($form_state->getValues()) ||
        !empty($form_state->getUserInput())
      ) &&
      !isset($form_state->getUserInput()['_drupal_ajax'])
    ) {
      return $pane_form;
    }

    try {
      // Always verify or create through the coordinator,
      // including when the buyer refreshes checkout.
      $reference = $this->order->getData('stripe_intent');
      $status = $reference ? \Drupal::service('marketplace_connect.stripe_client')
        ->getClient()->paymentIntents->retrieve($reference)->status : NULL;
      if ($status === 'canceled') {
        \Drupal::service('marketplace_connect.payment_intent_cancellation_service')
          ->cancelAndRelease((int) $this->order->id(), $reference, alreadyCanceledOnly: TRUE);
        throw new \Drupal\commerce\Response\NeedsRedirectException(
          \Drupal\Core\Url::fromRoute('commerce_checkout.form', [
            'commerce_order' => $this->order->id(), 'step' => $this->getStepId(),
          ])->toString()
        );
      }
      if ($status === 'succeeded') {
        $step = $plugin->completeOwnedIntent((int) $this->order->id(), $reference);
        if ($step === NULL) {
          return $this->blockMarketplacePayment($pane_form, $complete_form);
        }
        throw new \Drupal\commerce\Response\NeedsRedirectException(
          \Drupal\Core\Url::fromRoute('commerce_checkout.form', [
            'commerce_order' => $this->order->id(),
            'step' => $step,
          ])->toString()
        );
      }
      $plugin->prepareReview($this->order);
    }
    catch (\Drupal\commerce\Response\NeedsRedirectException $e) {
      throw $e;
    }
    catch (\Exception $e) {
      $this->logger->warning(
        'Marketplace checkout blocked for order @id (@type).',
        [
          '@id' => $this->order->id(),
          '@type' => get_class($e),
        ],
      );

      return $this->blockMarketplacePayment(
        $pane_form,
        $complete_form,
      );
    }

    // The verified client secret belongs only to this checkout.
    $pane_form['#cache']['max-age'] = 0;
    return parent::buildPaneForm(
      $pane_form,
      $form_state,
      $complete_form,
    );
  }

  private function blockMarketplacePayment(
    array $pane_form,
    array &$complete_form,
  ): array {
    $pane_form['#cache']['max-age'] = 0;

    $pane_form['marketplace_payment_notice'] = [
      '#type' => 'container',
      '#attributes' => [
        'class' => ['messages', 'messages--warning'],
      ],
      'message' => [
        '#markup' => $this->t(
          'Payment is temporarily unavailable. If you have already paid, please do not attempt another payment.'
        ),
      ],
    ];

    if (isset($complete_form['actions']['next'])) {
      $complete_form['actions']['next']['#disabled'] = TRUE;
    }

    return $pane_form;
  }

}
