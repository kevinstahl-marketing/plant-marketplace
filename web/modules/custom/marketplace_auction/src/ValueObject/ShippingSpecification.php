<?php

declare(strict_types=1);

namespace Drupal\marketplace_auction\ValueObject;

/**
 * Represents validated auction package specifications.
 */
final readonly class ShippingSpecification {

  public function __construct(
    public int $weightGrams,
    public int $lengthMm,
    public int $widthMm,
    public int $heightMm,
    public int $handlingDays,
    public ?int $flatShippingCents = NULL,
    public ?string $destinations = NULL,
    public ?string $excludedUsRegions = NULL,
  ) {
    if ($excludedUsRegions !== NULL && (!in_array('US', explode(',', (string) $destinations), TRUE)
      || !preg_match('/^[A-Z]{2}(?:,[A-Z]{2})*$/D', $excludedUsRegions))) {
      throw new \DomainException('Invalid US shipping exclusions.');
    }
    if (($flatShippingCents === NULL) !== ($destinations === NULL)
      || ($flatShippingCents !== NULL && ($flatShippingCents < 0 || $flatShippingCents > 2147483647
        || !preg_match('/^[A-Z]{2}(?:,[A-Z]{2})*$/D', $destinations)))) {
      throw new \DomainException('Invalid flat shipping terms.');
    }
    if ($weightGrams < 1 || $weightGrams > 50000) {
      throw new \DomainException('Invalid package weight.');
    }

    foreach ([$lengthMm, $widthMm, $heightMm] as $dimension) {
      if ($dimension < 1 || $dimension > 3000) {
        throw new \DomainException('Invalid package dimensions.');
      }
    }

    if ($handlingDays < 1 || $handlingDays > 30) {
      throw new \DomainException('Invalid handling time.');
    }
  }

  public static function servesRegion(?string $excluded, ?string $country, ?string $region): bool {
    if (!$excluded || $country !== 'US') {
      return TRUE;
    }
    $code = strtoupper(trim((string) $region));
    return preg_match('/^[A-Z]{2}$/D', $code) && !in_array($code, explode(',', $excluded), TRUE);
  }

  /**
   * Converts seller-facing imperial measurements to metric units.
   */
  public static function fromImperial(
    float $pounds,
    float $ounces,
    float $length,
    float $width,
    float $height,
    int $handlingDays,
  ): self {
    foreach ([$pounds, $ounces, $length, $width, $height] as $value) {
      if (!is_finite($value)) {
        throw new \DomainException('Invalid package measurement.');
      }
    }

    if ($pounds < 0 || $pounds > 110
      || $ounces < 0 || $ounces >= 16
      || $length <= 0 || $length > 118
      || $width <= 0 || $width > 118
      || $height <= 0 || $height > 118) {
      throw new \DomainException('Package measurements are outside the allowed range.');
    }

    return new self(
      (int) ceil(($pounds * 16 + $ounces) * 28.349523125),
      (int) ceil($length * 25.4),
      (int) ceil($width * 25.4),
      (int) ceil($height * 25.4),
      $handlingDays,
    );
  }

  /**
   * Returns values suitable for auction entity creation.
   */
  public function toFieldValues(): array {
    return [
      'package_weight_g' => $this->weightGrams,
      'package_length_mm' => $this->lengthMm,
      'package_width_mm' => $this->widthMm,
      'package_height_mm' => $this->heightMm,
      'handling_days' => $this->handlingDays,
      ...($this->flatShippingCents === NULL ? [] : [
        'flat_shipping_cents' => $this->flatShippingCents,
        'shipping_destinations' => $this->destinations,
        'excluded_us_regions' => $this->excludedUsRegions,
      ]),
    ];
  }

}
