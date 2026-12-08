<?php

declare(strict_types=1);

namespace Drupal\marketplace_connect\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Stripe\StripeClient;

final class StripeClientProvider {

  public function __construct(
    private readonly ConfigFactoryInterface $configFactory,
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {}

  public function getClient(): StripeClient {
    return $this->buildClient(NULL);
  }

  /**
   * Reads a previously reserved payment after checkout routing is disabled.
   */
  public function getSettlementClient(string $gatewayId): StripeClient {
    return $this->buildClient($gatewayId);
  }

  private function buildClient(?string $reservedGateway): StripeClient {
    $settings = $this->configFactory
      ->get('marketplace_connect.settings');

    if ($settings->get('mode') !== 'test') {
      throw new \DomainException(
        'Live Stripe Connect is not supported yet.'
      );
    }

    $gatewayId = $reservedGateway ?? $settings->get('gateway_id');

    if (!$gatewayId) {
      throw new \DomainException(
        'Marketplace Stripe gateway is not configured.'
      );
    }

    $gateway = $this->entityTypeManager
      ->getStorage('commerce_payment_gateway')
      ->load($gatewayId);

    if (!$gateway || ($reservedGateway === NULL && !$gateway->status()) ||
      ($reservedGateway !== NULL && $gateway->getPluginId() !== 'marketplace_stripe')) {
      throw new \DomainException(
        'Marketplace payment gateway is unavailable.'
      );
    }

    $plugin = $gateway->getPlugin();

    if (!in_array($plugin->getPluginId(), [
      'stripe',
      'stripe_payment_element',
      'marketplace_stripe',
    ], TRUE)) {
      throw new \DomainException(
        'Unsupported Stripe gateway.'
      );
    }

    if ($plugin->getMode() !== 'test') {
      throw new \DomainException(
        'Stripe gateway must be in test mode.'
      );
    }

    $key = (string) $plugin->getSecretKey();

    if (!str_starts_with($key, 'sk_test_')
      && !str_starts_with($key, 'rk_test_')) {
      throw new \DomainException(
        'A Stripe test API key is required.'
      );
    }

    return new StripeClient([
      'api_key' => $key,
      'stripe_version' => $plugin->getApiVersion(),
    ]);
  }

  public function getCheckoutClient(string $gatewayId): StripeClient {
    $gateway = $this->entityTypeManager->getStorage('commerce_payment_gateway')->load($gatewayId);
    $plugin = $gateway?->getPlugin();
    if (!$plugin instanceof \Drupal\marketplace_connect\Plugin\Commerce\PaymentGateway\MarketplaceStripeGateway ||
      !$plugin->isAvailableForCheckout()) {
      throw new \DomainException('Marketplace payment creation is unavailable.');
    }
    return $this->getSettlementClient($gatewayId);
  }

  public function getPlatformAccount(): \Stripe\Account {
    $account = $this->getClient()->accounts->retrieve();

    if (!str_starts_with((string) $account->id, 'acct_')) {
      throw new \RuntimeException(
        'Stripe platform identity could not be verified.'
      );
    }

    return $account;
  }

}
