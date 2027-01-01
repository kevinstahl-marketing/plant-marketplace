<?php

declare(strict_types=1);

namespace Drupal\marketplace_labels;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\marketplace_auction\ValueObject\ShippingSpecification;
use Drupal\marketplace_order\Service\SellerSales;
use Drupal\user\UserDataInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/** Private packing defaults. A preset never changes auction or shipment terms. */
final class PackagePresets {

  public const SLOTS = [1, 2, 3];
  public const DIMENSIONS = ['pounds', 'ounces', 'length', 'width', 'height'];

  public function __construct(
    private readonly AccountInterface $actor,
    private readonly SellerSales $sales,
    private readonly UserDataInterface $data,
    private readonly EntityTypeManagerInterface $entities,
  ) {}

  private function key(): string {
    $seller = $this->sales->sellerId($this->actor);
    if (!$seller || !$this->entities->getStorage('user')->load($this->actor->id())?->isActive()) {
      throw new AccessDeniedHttpException();
    }
    return 'packages.' . $seller;
  }

  public function origin(): array {
    return $this->data->get('marketplace_labels', $this->actor->id(), 'origin.' . $this->key()) ?? [];
  }

  public function saveOrigin(array $address): void {
    $name = 'origin.' . $this->key();
    if (!$address) {
      $this->data->delete('marketplace_labels', $this->actor->id(), $name);
      return;
    }
    $profile = $this->entities->getStorage('profile')->create(['type' => 'customer', 'address' => $address]);
    if (($address['country_code'] ?? '') !== 'US' || count($profile->get('address')->validate())) {
      throw new \DomainException('Enter a valid US origin address.');
    }
    $this->data->set('marketplace_labels', $this->actor->id(), $name, $profile->get('address')->first()->getValue());
  }

  public function load(): array {
    return $this->data->get('marketplace_labels', $this->actor->id(), $this->key()) ?? [];
  }

  public static function specification(array $values): ShippingSpecification {
    $numbers = [];
    foreach (self::DIMENSIONS as $key) {
      $value = $values[$key] ?? '';
      if ($value === '' && in_array($key, ['pounds', 'ounces'], TRUE)) {
        $value = 0;
      }
      if (!is_numeric($value)) {
        throw new \DomainException('Invalid measurement.');
      }
      $numbers[] = (float) $value;
    }
    return ShippingSpecification::fromImperial(...$numbers, handlingDays: 1);
  }

  public function save(array $input): void {
    $key = $this->key();
    $packages = [];
    foreach (self::SLOTS as $slot) {
      $values = $input[$slot] ?? [];
      if (!$values || !empty($values['remove'])) {
        continue;
      }
      $name = trim((string) ($values['name'] ?? ''));
      if ($name === '' || mb_strlen($name) > 48) {
        throw new \DomainException('Invalid package name.');
      }
      self::specification($values);
      $packages[$slot] = ['name' => $name] + array_intersect_key($values, array_flip(self::DIMENSIONS));
    }
    if ($packages) {
      $this->data->set('marketplace_labels', $this->actor->id(), $key, $packages);
    }
    else {
      $this->data->delete('marketplace_labels', $this->actor->id(), $key);
    }
  }

}
